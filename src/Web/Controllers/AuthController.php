<?php

declare(strict_types=1);

namespace Kneppetelt\Web\Controllers;

use Kneppetelt\Audit\Actor;
use Kneppetelt\Auth\Authenticator;
use Kneppetelt\Auth\MfaService;
use Kneppetelt\Auth\PasswordTokens;
use Kneppetelt\Auth\Sso\ProviderService;
use Kneppetelt\Auth\Sso\SsoException;
use Kneppetelt\Auth\Sso\SsoService;
use Kneppetelt\Core\App;
use Kneppetelt\Core\HttpException;
use Kneppetelt\Core\RateLimiter;
use Kneppetelt\Core\Request;
use Kneppetelt\Core\Response;
use Kneppetelt\Core\SessionManager;
use Kneppetelt\Core\UserError;
use Kneppetelt\Users\UserService;

/** Login, second factor, logout, forgotten password, invitation links. */
final class AuthController
{
    public function home(Request $request, App $app): Response
    {
        return $app->redirect($request->user !== null ? '/app' : '/login');
    }

    public function loginForm(Request $request, App $app): Response
    {
        if ($request->user !== null) {
            return $app->redirect('/app');
        }

        $providers = $this->providers($app);
        $offer = $app->services->get(Authenticator::class)->passwordOffer($request, $providers !== []);
        if ($offer === Authenticator::PASSWORD_LINK && $request->queryValue('password') === '1') {
            $offer = Authenticator::PASSWORD_FORM;
        }

        return $app->render($request, 'auth/login', [
            'title' => $app->translator->get('login.title'),
            'email' => '',
            'providers' => $providers,
            'passwordOffer' => $offer,
        ]);
    }

    /** GET /login/sso/{uuid}: off to the identity provider. */
    public function ssoStart(Request $request, App $app): Response
    {
        if (!$app->services->get(RateLimiter::class)->hit('sso-ip:' . (SessionManager::clientIp($request) ?? 'unknown'), 30, 900)) {
            throw HttpException::status(429);
        }
        $provider = $app->services->get(ProviderService::class)->findByUuid((string) $request->param('uuid'));
        $sso = $app->services->get(SsoService::class);
        if ($provider === null || !$provider['enabled'] || !$sso->corpMayUse($provider['type'])) {
            throw HttpException::status(404);
        }

        return Response::redirect($sso->begin($provider, $app->session($request)))->setHeader('Cache-Control', 'no-store');
    }

    /** GET /login/sso/callback: the provider sends the browser back here. */
    public function ssoCallback(Request $request, App $app): Response
    {
        $query = [];
        foreach (['code', 'state', 'error'] as $key) {
            $value = $request->queryValue($key);
            if ($value !== '') {
                $query[$key] = $value;
            }
        }
        $session = $app->session($request);
        try {
            $request->user = $app->services->get(SsoService::class)->finish($query, $session, $request);
        } catch (SsoException $e) {
            $session->flash('error', match ($e->reason) {
                'no_account', 'not_corp', 'not_in_group', 'no_groups_claim', 'groups_overage' => 'login.error.sso_no_account',
                'disabled', 'locked' => 'login.error.sso_disabled',
                default => 'login.error.sso_failed',
            });

            return $app->redirect('/login');
        }

        return $this->afterLogin($request, $app);
    }

    /** Sets the "remembered device" cookie, so this browser skips the second step for a while. */
    private function rememberDevice(Request $request, App $app, \Kneppetelt\Users\User $user, Response $response): void
    {
        $mfa = $app->services->get(MfaService::class);
        $token = $mfa->rememberDevice(
            $user,
            $request->header('User-Agent'),
            SessionManager::clientIp($request),
            \Kneppetelt\Audit\Actor::user($user, $request),
        );
        if ($token !== null) {
            $sessions = $app->services->get(SessionManager::class);
            $expires = time() + $mfa->rememberDays($user) * 86400;
            $response->setCookie($sessions->deviceCookieName(), $token, $sessions->deviceCookieOptions($expires));
        }
    }

    /** @return list<array{uuid: string, name: string}> providers offered on the sign-in page */
    private function providers(App $app): array
    {
        if ($app->db === null || !$app->services->get(SsoService::class)->corpMayUse('entra')) {
            return [];
        }

        return array_map(
            static fn (array $p): array => ['uuid' => $p['uuid'], 'name' => $p['name']],
            $app->services->get(ProviderService::class)->enabled(),
        );
    }

    public function login(Request $request, App $app): Response
    {
        $session = $app->session($request);
        $email = trim($request->input('email'));
        $auth = $app->services->get(Authenticator::class);
        $providers = $this->providers($app);
        if ($auth->passwordOffer($request, $providers !== []) === Authenticator::PASSWORD_HIDDEN) {
            // Nobody can use a password from here, so do not let strangers lock accounts by guessing.
            $session->flash('error', 'login.error.use_sso');

            return $app->redirect('/login');
        }
        $sessions = $app->services->get(SessionManager::class);
        $result = $auth->attemptPassword(
            $email,
            $request->input('password'),
            $request,
            $session,
            $request->cookies[$sessions->deviceCookieName()] ?? null,
        );

        if ($result === Authenticator::RESULT_OK) {
            return $this->afterLogin($request, $app);
        }
        if ($result === Authenticator::RESULT_MFA) {
            $user = $auth->pendingUser($session);
            $mfa = $app->services->get(MfaService::class);
            if ($user !== null && $mfa->methods($user)[0] === 'email') {
                try {
                    $mfa->sendEmailCode($user, Actor::user($user, $request));
                } catch (UserError $e) {
                    $session->flash('error', $e->key, $e->params);
                }
            }

            return $app->redirect('/login/mfa');
        }

        $message = match ($result) {
            Authenticator::RESULT_LOCKED => 'login.error.locked',
            Authenticator::RESULT_RATE_LIMITED => 'login.error.rate_limited',
            Authenticator::RESULT_SSO_REQUIRED => 'login.error.use_sso',
            default => 'login.error.invalid',
        };

        return $app->render($request, 'auth/login', [
            'title' => $app->translator->get('login.title'),
            'email' => $email,
            'providers' => $providers,
            'passwordOffer' => Authenticator::PASSWORD_FORM,
            'error' => $message,
        ], 422);
    }

    public function mfaForm(Request $request, App $app): Response
    {
        $user = $app->services->get(Authenticator::class)->pendingUser($app->session($request));
        if ($user === null) {
            return $app->redirect('/login');
        }

        $methods = $app->services->get(MfaService::class)->methods($user);
        $method = $request->queryValue('method');

        return $app->render($request, 'auth/mfa', [
            'title' => $app->translator->get('mfa.title'),
            'rememberDays' => $app->services->get(MfaService::class)->rememberDays($user),
            'methods' => $methods,
            'method' => in_array($method, $methods, true) ? $method : ($methods[0] ?? 'email'),
            'email' => $user->email,
        ]);
    }

    public function mfa(Request $request, App $app): Response
    {
        $session = $app->session($request);
        $auth = $app->services->get(Authenticator::class);
        $user = $auth->pendingUser($session);
        if ($user === null) {
            $session->flash('error', 'mfa.error.expired');

            return $app->redirect('/login');
        }

        $method = $request->input('method');
        $result = $auth->attemptSecondFactor($user, $method, $request->input('code'), $request, $session);
        if ($result === Authenticator::RESULT_OK) {
            if ($method === 'recovery') {
                $session->flash('warning', 'mfa.recovery_used', [
                    'count' => $app->services->get(MfaService::class)->recoveryCodesLeft($user),
                ]);
            }
            $request->user = $user;
            $response = $this->afterLogin($request, $app);
            if ($request->input('remember') === '1') {
                $this->rememberDevice($request, $app, $user, $response);
            }

            return $response;
        }
        if ($result === Authenticator::RESULT_LOCKED) {
            $session->logout();
            $session->flash('error', 'login.error.locked');

            return $app->redirect('/login');
        }

        $session->flash('error', $result === Authenticator::RESULT_RATE_LIMITED ? 'login.error.rate_limited' : 'mfa.error.invalid');

        return $app->redirect('/login/mfa', ['method' => $method]);
    }

    public function mfaSendEmail(Request $request, App $app): Response
    {
        $session = $app->session($request);
        $user = $app->services->get(Authenticator::class)->pendingUser($session);
        if ($user === null) {
            return $app->redirect('/login');
        }

        try {
            $app->services->get(MfaService::class)->sendEmailCode($user, Actor::user($user, $request));
            $session->flash('success', 'mfa.email_sent');
        } catch (UserError $e) {
            $session->flash('error', $e->key, $e->params);
        }

        return $app->redirect('/login/mfa', ['method' => 'email']);
    }

    public function logout(Request $request, App $app): Response
    {
        $app->services->get(Authenticator::class)->logout($request->user, $app->session($request), $request);

        return $app->redirect('/login');
    }

    public function forgotForm(Request $request, App $app): Response
    {
        return $app->render($request, 'auth/forgot', ['title' => $app->translator->get('forgot.title')]);
    }

    public function forgot(Request $request, App $app): Response
    {
        $email = trim($request->input('email'));
        if ($email !== '') {
            $app->services->get(UserService::class)->requestPasswordReset(
                $email,
                Actor::anonymous($request, mb_substr($email, 0, 254)),
                SessionManager::clientIp($request) ?? 'unknown',
            );
        }
        // Same answer whether or not the address has an account.
        $app->session($request)->flash('success', 'forgot.sent');

        return $app->redirect('/login');
    }

    public function setPasswordForm(Request $request, App $app): Response
    {
        $found = $app->services->get(PasswordTokens::class)->peek((string) $request->param('token'));
        if ($found === null) {
            return $app->render($request, 'auth/link_invalid', ['title' => $app->translator->get('set_password.invalid_title')], 404);
        }

        return $app->render($request, 'auth/set_password', [
            'title' => $app->translator->get('set_password.title'),
            'purpose' => $found['purpose'],
            'email' => $found['user']->email,
            'breakGlass' => $found['user']->breakGlass,
        ]);
    }

    public function setPassword(Request $request, App $app): Response
    {
        $token = (string) $request->param('token');
        $tokens = $app->services->get(PasswordTokens::class);
        $found = $tokens->peek($token);
        if ($found === null) {
            return $app->render($request, 'auth/link_invalid', ['title' => $app->translator->get('set_password.invalid_title')], 404);
        }

        $user = $found['user'];
        $password = $request->input('password');
        $error = null;
        if (!hash_equals($password, $request->input('password_confirm'))) {
            $error = ['key' => 'password.mismatch', 'params' => []];
        } else {
            try {
                $users = $app->services->get(UserService::class);
                // Check the policy first, so a rejected password does not use up the link.
                $users->checkPassword($password, $user->email, $user->breakGlass);
                if (!$tokens->consume($token)) {
                    throw new UserError('set_password.used');
                }
                $users->setPassword($user, $password, Actor::anonymous($request, $user->email));
            } catch (UserError $e) {
                $error = ['key' => $e->key, 'params' => $e->params];
            }
        }

        if ($error !== null) {
            return $app->render($request, 'auth/set_password', [
                'title' => $app->translator->get('set_password.title'),
                'purpose' => $found['purpose'],
                'email' => $user->email,
                'breakGlass' => $user->breakGlass,
                'error' => $error['key'],
                'errorParams' => $error['params'],
            ], 422);
        }

        $app->session($request)->flash('success', 'set_password.done');

        return $app->redirect('/login');
    }

    private function afterLogin(Request $request, App $app): Response
    {
        $session = $app->session($request);
        $returnTo = $session->get('return_to');
        $session->remove('return_to');

        // Only same-site paths: never redirect to another host after login.
        if (is_string($returnTo) && preg_match('#^/[A-Za-z0-9/_.-]*$#', $returnTo) === 1 && !str_starts_with($returnTo, '//')) {
            return $app->redirect($returnTo);
        }

        return $app->redirect('/app');
    }
}
