<?php

declare(strict_types=1);

namespace Kneppetelt\Core;

use Kneppetelt\Audit\Actor;
use Kneppetelt\Users\User;
use Kneppetelt\Users\UserRepository;

/**
 * The application kernel: builds the services, then turns each request
 * into a response.
 *
 * Request flow: maintenance check -> installed check -> route -> session and
 * current user -> CSRF check -> handler -> save session -> security headers.
 * See docs/plan/02-architecture.md ("Request flow").
 */
final class App
{
    public readonly Router $router;
    public readonly View $view;
    public readonly ViewHelpers $helpers;
    public readonly Container $services;

    private function __construct(
        public readonly string $root,
        public readonly Config $config,
        public readonly Logger $logger,
        public readonly ?Database $db,
        public readonly ?Crypto $crypto,
        public readonly Settings $settings,
        public readonly Url $url,
        public readonly Translator $translator,
        public readonly Maintenance $maintenance,
        public readonly Themes $themes,
    ) {
        $this->helpers = new ViewHelpers($url, $translator);
        $this->view = new View($root . '/templates', $this->helpers);
        $this->router = new Router();
        $this->services = new Container();
    }

    /**
     * @param string $fallbackBasePath used only when app.base_url is not set yet,
     *        so a fresh install in a subdirectory can still link its stylesheets
     */
    public static function create(string $root, string $fallbackBasePath = ''): self
    {
        $config = Config::load($root);
        // Always UTC: stored times, the database session and PHP all agree. Users see
        // times in their own zone (ViewHelpers::datetime()).
        date_default_timezone_set('UTC');
        $logger = Logger::fromConfig($config, $root);

        $db = $config->isInstalled() ? Database::fromConfig($config) : null;
        $crypto = null;
        if ($config->isInstalled()) {
            try {
                $crypto = Crypto::fromConfig($config);
            } catch (\RuntimeException $e) {
                // Reported by `bin/kneppetelt check`; pages needing it will fail with 500.
                $logger->error('Crypto keys unusable', ['error' => $e->getMessage()]);
            }
        }
        $baseUrl = (string) $config->get('app.base_url', '');

        $app = new self(
            $root,
            $config,
            $logger,
            $db,
            $crypto,
            new Settings($config, $db, $crypto),
            new Url($baseUrl !== '' ? $baseUrl : $fallbackBasePath, $root),
            Translator::load($root . '/lang', (string) $config->get('app.locale', 'en')),
            Maintenance::forRoot($root),
            new Themes($root . '/themes'),
        );

        (require $root . '/src/services.php')($app->services, $app);
        (require $root . '/src/Web/routes.php')($app->router, $app);

        return $app;
    }

    public function handle(Request $request): Response
    {
        try {
            $response = $this->dispatch($request);
        } catch (\Throwable $e) {
            $this->logger->error('Unhandled exception', [
                'exception' => $e::class,
                'message' => $e->getMessage(),
                'file' => $e->getFile() . ':' . $e->getLine(),
            ]);
            $response = $this->errorResponse(500, $this->config->get('app.debug') === true ? $e : null);
        }

        return SecurityHeaders::apply($response, $request->isSecure());
    }

    public function run(): void
    {
        $this->handle(Request::fromGlobals())->send();
    }

    /** Renders the error page for $status, falling back to plain text if that fails. */
    public function errorResponse(int $status, ?\Throwable $debug = null, ?Request $request = null): Response
    {
        $key = in_array($status, [403, 404, 405, 409, 419, 429, 500, 503], true) ? (string) $status : '500';
        try {
            $this->shareLayoutData($request);
            $body = $this->view->render('errors/error', [
                'status' => $status,
                'titleKey' => "error.{$key}.title",
                'messageKey' => "error.{$key}.message",
                'debug' => $debug === null ? null : $debug::class . ': ' . $debug->getMessage()
                    . "\n" . $debug->getFile() . ':' . $debug->getLine() . "\n\n" . $debug->getTraceAsString(),
            ]);
        } catch (\Throwable) {
            $body = '<!DOCTYPE html><title>Error</title><p>Error ' . $status . '</p>';
        }

        return Response::html($body, $status === 419 ? 403 : $status);
    }

    /**
     * Renders a page with the standard layout.
     *
     * @param array<string, mixed> $data
     */
    public function render(Request $request, string $template, array $data = [], int $status = 200): Response
    {
        $this->shareLayoutData($request);

        return Response::html($this->view->render($template, $data), $status);
    }

    /**
     * A redirect to an app path, e.g. redirect('/app').
     *
     * @param array<string, scalar> $query
     */
    public function redirect(string $path, array $query = []): Response
    {
        return Response::redirect($this->url->to($path, $query));
    }

    // --- Current user and guards --------------------------------------------

    /** The logged-in user (password and MFA done), or null. */
    public function currentUser(Request $request): ?User
    {
        return $request->user;
    }

    /** The logged-in user, or a redirect to the login page. */
    public function requireUser(Request $request): User
    {
        if ($request->user === null) {
            if ($request->method === 'GET' && $request->session !== null) {
                $request->session->set('return_to', $this->url->routePath($request->path) ?? '/');
            }
            throw HttpException::redirect($this->url->to('/login'));
        }

        return $request->user;
    }

    public function requireAdmin(Request $request): User
    {
        $user = $this->requireUser($request);
        if (!$user->isAdmin()) {
            throw HttpException::status(403);
        }

        return $user;
    }

    /** Answers 404 when a feature module is switched off (its pages do not exist then). */
    public function requireModule(string $id): void
    {
        if (!$this->services->get(\Kneppetelt\Modules\ModuleRegistry::class)->isEnabled($id)) {
            throw HttpException::status(404);
        }
    }

    /** The actor for audit records: the current user, or an anonymous visitor. */
    public function actor(Request $request): Actor
    {
        return $request->user !== null ? Actor::user($request->user, $request) : Actor::anonymous($request);
    }

    public function session(Request $request): Session
    {
        return $request->session ?? throw new \LogicException('No session: the app is not installed.');
    }

    // --- Request pipeline -------------------------------------------------------

    private function dispatch(Request $request): Response
    {
        if ($this->maintenance->isOn()) {
            return $this->errorResponse(503)->setHeader('Retry-After', '300');
        }
        if (!$this->config->isInstalled()) {
            // Deliberately vague: do not tell visitors how the server is set up.
            return $this->errorResponse(503)->setHeader('Retry-After', '3600');
        }

        $path = $this->url->routePath($request->path);
        if ($path === null) {
            return $this->errorResponse(404);
        }

        $match = $this->router->match($request->method, $path);
        if ($match->status === RouteMatch::NOT_FOUND) {
            return $this->errorResponse(404);
        }
        if ($match->status === RouteMatch::METHOD_NOT_ALLOWED) {
            return $this->errorResponse(405)->setHeader('Allow', implode(', ', $match->allowedMethods));
        }
        $handler = $match->handler;
        if (!is_callable($handler)) {
            throw new \LogicException('Matched route has no handler.');
        }
        $request->params = $match->params;

        $sessions = $this->services->get(SessionManager::class);
        $request->session = $sessions->load($request);
        $request->user = $this->loadUser($request->session);
        $this->helpers->useSession($request->session);

        // Scripts and the CLI may call /api with a personal token instead of a session.
        $bearer = self::bearerToken($request);
        $viaToken = false;
        if ($bearer !== null) {
            if (!str_starts_with($path, '/api/')) {
                return Response::json(['error' => 'Tokens are accepted only under /api/.'], 401);
            }
            $found = $this->services->get(\Kneppetelt\Auth\ApiTokenService::class)->authenticate($bearer, SessionManager::clientIp($request));
            if ($found === null) {
                return Response::json(['error' => 'Invalid or expired token.'], 401)->setHeader('WWW-Authenticate', 'Bearer');
            }
            if ($found['scope'] === 'read' && !in_array($request->method, ['GET', 'HEAD'], true)) {
                return Response::json(['error' => 'This token may only read.'], 403);
            }
            $request->user = $found['user'];
            $viaToken = true;
        }

        try {
            if (!$viaToken && !in_array($request->method, ['GET', 'HEAD'], true) && !$this->validCsrf($request)) {
                $response = $this->errorResponse(419, null, $request);
            } else {
                $response = $handler($request, $this);
                if (!$response instanceof Response) {
                    throw new \UnexpectedValueException('Route handlers must return a Response.');
                }
            }
        } catch (HttpException $e) {
            $response = $e->location !== null ? Response::redirect($e->location) : $this->errorResponse($e->status, null, $request);
        } catch (UserError $e) {
            // A rule refused the action and the handler did not catch it: show
            // the message on the previous page.
            $request->session->flash('error', $e->key, $e->params);
            $response = $this->redirect('/');
        }

        // Pages for logged-in users must never be cached (shared computers, back button).
        if ($request->session->userId() !== null) {
            $response->setHeader('Cache-Control', 'no-store');
        }

        $sessions->save($request->session, $response, $request, $request->user?->type);

        return $response;
    }

    /** The token from "Authorization: Bearer knp_...", if one was sent. */
    private static function bearerToken(Request $request): ?string
    {
        // Apache with PHP-FPM passes the header only with CGIPassAuth On (see INSTALL.md).
        $header = $request->header('Authorization') ?? (is_string($request->server['REDIRECT_HTTP_AUTHORIZATION'] ?? null)
            ? $request->server['REDIRECT_HTTP_AUTHORIZATION'] : null);
        if ($header === null || preg_match('/^Bearer\s+(\S+)$/i', trim($header), $m) !== 1) {
            return null;
        }

        return $m[1];
    }

    private function loadUser(Session $session): ?User
    {
        $id = $session->authenticatedUserId();
        if ($id === null) {
            return null;
        }

        $user = $this->services->get(UserRepository::class)->find($id);
        if ($user === null || !$user->isActive()) {
            // Disabled or deleted while logged in: end the session.
            $session->logout();

            return null;
        }

        return $user;
    }

    /**
     * State-changing requests need the session's CSRF token (form field
     * `_csrf` or header `X-CSRF-Token`) and, when the browser sends one, an
     * Origin header matching this site.
     */
    private function validCsrf(Request $request): bool
    {
        $origin = $request->header('Origin');
        if ($origin !== null && $origin !== 'null') {
            $base = parse_url((string) $this->config->get('app.base_url', ''));
            $expected = isset($base['scheme'], $base['host'])
                ? $base['scheme'] . '://' . $base['host'] . (isset($base['port']) ? ':' . $base['port'] : '')
                : null;
            if ($expected !== null && !hash_equals($expected, rtrim($origin, '/'))) {
                return false;
            }
        }

        $token = $request->post['_csrf'] ?? $request->header('X-CSRF-Token');

        return $request->session !== null && $request->session->validCsrf(is_string($token) ? $token : null);
    }

    private function shareLayoutData(?Request $request): void
    {
        /** @var array<mixed> $enabled */
        $enabled = (array) $this->settings->get('themes.available', ['light', 'dark']);
        $themes = $this->themes->available($enabled);
        $default = (string) $this->settings->get('themes.default', 'auto');
        $user = $request?->user;
        $userTheme = $user?->theme !== null && isset($themes[$user->theme]) ? $user->theme : null;

        $this->view->share('productName', (string) $this->settings->get('branding.product_name', 'Kneppetelt'));
        $this->view->share('themes', $themes);
        $this->view->share('defaultTheme', $userTheme ?? (isset($themes[$default]) ? $default : 'auto'));
        $this->view->share('userTheme', $userTheme);
        $this->view->share('customCss', $this->themes->customCss());
        $this->view->share('sourceUrl', (string) $this->config->get('source.repository_url', ''));
        $this->view->share('year', gmdate('Y'));
        $this->view->share('currentUser', $user);
        $this->view->share('showFooter', (bool) $this->settings->get('layout.show_footer', true));
        $sharing = $user !== null && $this->db !== null
            && $this->services->get(\Kneppetelt\Modules\ModuleRegistry::class)->isEnabled('feature.sharing');
        $this->view->share('navSharing', $sharing);
        $this->view->share('navRequests', $user !== null && $this->db !== null && $user->isCorp()
            && $this->services->get(\Kneppetelt\Modules\ModuleRegistry::class)->isEnabled('feature.receiving'));
        $this->view->share('navGuests', $sharing && $user->isCorp()
            && ($user->isAdmin() || $this->services->get(\Kneppetelt\Groups\GroupRepository::class)->managedBy($user->id) !== []));
        $this->helpers->useTimezone($user?->timezone);
        $this->view->share('flash', $request?->session?->takeFlash() ?? []);
    }
}
