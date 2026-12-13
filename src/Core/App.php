<?php

declare(strict_types=1);

namespace Kneppetelt\Core;

/**
 * The web application kernel: builds the services, then turns each request
 * into a response.
 *
 * Request flow: maintenance check -> installed check -> route -> handler ->
 * security headers. See docs/plan/02-architecture.md ("Request flow").
 */
final class App
{
    public readonly Router $router;
    public readonly View $view;

    private function __construct(
        public readonly string $root,
        public readonly Config $config,
        public readonly Logger $logger,
        public readonly ?Database $db,
        public readonly Settings $settings,
        public readonly Url $url,
        public readonly Translator $translator,
        public readonly Maintenance $maintenance,
        public readonly Themes $themes,
    ) {
        $this->view = new View($root . '/templates', new ViewHelpers($url, $translator));
        $this->router = new Router();
    }

    /**
     * @param string $fallbackBasePath used only when app.base_url is not set yet,
     *        so a fresh install in a subdirectory can still link its stylesheets
     */
    public static function create(string $root, string $fallbackBasePath = ''): self
    {
        $config = Config::load($root);
        date_default_timezone_set((string) $config->get('app.timezone', 'UTC'));

        $db = $config->isInstalled() ? Database::fromConfig($config) : null;
        $baseUrl = (string) $config->get('app.base_url', '');

        $app = new self(
            $root,
            $config,
            Logger::fromConfig($config, $root),
            $db,
            new Settings($config, $db),
            new Url($baseUrl !== '' ? $baseUrl : $fallbackBasePath, $root),
            Translator::load($root . '/lang', (string) $config->get('app.locale', 'en')),
            Maintenance::forRoot($root),
            new Themes($root . '/themes'),
        );

        $routes = require $root . '/src/Web/routes.php';
        $routes($app->router, $app);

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
    public function errorResponse(int $status, ?\Throwable $debug = null): Response
    {
        $key = in_array($status, [403, 404, 405, 500, 503], true) ? (string) $status : '500';
        try {
            $this->shareLayoutData();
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

        return Response::html($body, $status);
    }

    /**
     * Renders a page with the standard layout.
     *
     * @param array<string, mixed> $data
     */
    public function render(string $template, array $data = [], int $status = 200): Response
    {
        $this->shareLayoutData();

        return Response::html($this->view->render($template, $data), $status);
    }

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
        $response = $handler($request, $this);
        if (!$response instanceof Response) {
            throw new \UnexpectedValueException('Route handlers must return a Response.');
        }

        return $response;
    }

    private function shareLayoutData(): void
    {
        /** @var list<string> $enabled */
        $enabled = (array) $this->settings->get('themes.available', ['light', 'dark']);
        $themes = $this->themes->available($enabled);
        $default = (string) $this->settings->get('themes.default', 'auto');

        $this->view->share('productName', (string) $this->settings->get('branding.product_name', 'Kneppetelt'));
        $this->view->share('themes', $themes);
        $this->view->share('defaultTheme', isset($themes[$default]) ? $default : 'auto');
        $this->view->share('customCss', $this->themes->customCss());
        $this->view->share('sourceUrl', (string) $this->config->get('source.repository_url', ''));
        $this->view->share('year', gmdate('Y'));
    }
}
