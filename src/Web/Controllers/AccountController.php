<?php

declare(strict_types=1);

namespace Kneppetelt\Web\Controllers;

use chillerlan\QRCode\Common\EccLevel;
use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;
use Kneppetelt\Auth\ApiTokenService;
use Kneppetelt\Auth\MfaService;
use Kneppetelt\Auth\Passwords;
use Kneppetelt\Auth\Totp;
use Kneppetelt\Core\App;
use Kneppetelt\Core\Request;
use Kneppetelt\Core\Response;
use Kneppetelt\Core\UserError;
use Kneppetelt\Users\UserRepository;
use Kneppetelt\Users\UserService;

/** The signed-in user's own account: profile, password, theme, MFA. */
final class AccountController
{
    private const PENDING_TOTP = 'totp_pending';

    public function show(Request $request, App $app): Response
    {
        return $this->page($request, $app, null);
    }

    private function page(Request $request, App $app, ?string $newToken): Response
    {
        $user = $app->requireUser($request);
        $mfa = $app->services->get(MfaService::class);

        return $app->render($request, 'account/index', [
            'title' => $app->translator->get('account.title'),
            'user' => $user,
            'hasTotp' => $mfa->hasTotp($user),
            'recoveryLeft' => $mfa->recoveryCodesLeft($user),
            'mfaRequired' => $mfa->isRequired($user),
            'rememberedDevices' => $mfa->rememberedDeviceCount($user),
            'rememberDays' => $mfa->rememberDays($user),
            'tokens' => $user->isCorp() ? $app->services->get(ApiTokenService::class)->liveFor($user->id) : [],
            // A new token is shown once, in the response that made it, and never stored.
            'newToken' => $newToken,
        ])->setHeader('Cache-Control', 'no-store');
    }

    /** POST /account/devices/forget: every remembered device asks for a code again. */
    public function forgetDevices(Request $request, App $app): Response
    {
        $user = $app->requireUser($request);
        $app->services->get(MfaService::class)->forgetDevices($user, $app->actor($request));
        $sessions = $app->services->get(\Kneppetelt\Core\SessionManager::class);
        $app->session($request)->flash('success', 'account.devices_forgotten');

        return $app->redirect('/account')->setCookie($sessions->deviceCookieName(), '', $sessions->deviceCookieOptions(time() - 3600));
    }

    /** POST /account/tokens: a new personal API token. */
    public function createToken(Request $request, App $app): Response
    {
        $user = $app->requireUser($request);
        try {
            $created = $app->services->get(ApiTokenService::class)->create(
                $user,
                $request->input('name'),
                $request->input('scope') === 'read' ? 'read' : 'write',
                (int) $request->input('days'),
                $app->actor($request),
            );
        } catch (UserError $e) {
            $app->session($request)->flash('error', $e->key, $e->params);

            return $app->redirect('/account');
        }

        return $this->page($request, $app, $created['token']);
    }

    /** POST /account/tokens/revoke */
    public function revokeToken(Request $request, App $app): Response
    {
        $user = $app->requireUser($request);
        try {
            $app->services->get(ApiTokenService::class)->revoke($user, $request->input('token'), $app->actor($request));
            $app->session($request)->flash('success', 'token.revoked');
        } catch (UserError $e) {
            $app->session($request)->flash('error', $e->key, $e->params);
        }

        return $app->redirect('/account');
    }

    public function updateProfile(Request $request, App $app): Response
    {
        $user = $app->requireUser($request);
        $theme = $request->input('theme');
        $themes = $app->themes->available((array) $app->settings->get('themes.available', ['light', 'dark']));

        try {
            $app->services->get(UserService::class)->updateProfile(
                $user,
                $request->input('display_name'),
                isset($themes[$theme]) ? $theme : null,
                $request->input('timezone') === '' ? null : $request->input('timezone'),
                $app->actor($request),
            );
            $app->session($request)->flash('success', 'account.saved');
        } catch (UserError $e) {
            $app->session($request)->flash('error', $e->key, $e->params);
        }

        return $app->redirect('/account');
    }

    /** Saves the footer theme picker choice for signed-in users. Answers 204. */
    public function saveTheme(Request $request, App $app): Response
    {
        $user = $app->requireUser($request);
        $theme = $request->input('theme');
        $themes = $app->themes->available((array) $app->settings->get('themes.available', ['light', 'dark']));
        $app->services->get(UserRepository::class)->update($user->id, ['theme' => isset($themes[$theme]) ? $theme : null]);

        return new Response('', 204);
    }

    public function changePassword(Request $request, App $app): Response
    {
        $user = $app->requireUser($request);
        $session = $app->session($request);
        $new = $request->input('new_password');

        try {
            if (!hash_equals($new, $request->input('new_password_confirm'))) {
                throw new UserError('password.mismatch');
            }
            $app->services->get(UserService::class)
                ->changeOwnPassword($user, $request->input('current_password'), $new, $app->actor($request), $session);
            $session->flash('success', 'account.password_changed');
        } catch (UserError $e) {
            $session->flash('error', $e->key, $e->params);
        }

        return $app->redirect('/account');
    }

    public function totpForm(Request $request, App $app): Response
    {
        $user = $app->requireUser($request);
        $mfa = $app->services->get(MfaService::class);
        $session = $app->session($request);

        $sealed = $session->get(self::PENDING_TOTP);
        $secret = is_string($sealed) ? $mfa->openPendingSecret($user, $sealed) : null;
        if ($secret === null) {
            $secret = Totp::generateSecret();
            $session->set(self::PENDING_TOTP, $mfa->sealPendingSecret($user, $secret));
        }

        $issuer = (string) $app->settings->get('branding.product_name', 'Kneppetelt');
        $uri = Totp::uri($issuer, $user->email, $secret);
        $qr = (new QRCode(new QROptions(['outputType' => 'svg', 'outputBase64' => true, 'eccLevel' => EccLevel::M])))->render($uri);

        return $app->render($request, 'account/totp', [
            'title' => $app->translator->get('totp.title'),
            'qr' => $qr,
            'secret' => trim(chunk_split($secret, 4, ' ')),
            'replacing' => $mfa->hasTotp($user),
        ]);
    }

    public function totpConfirm(Request $request, App $app): Response
    {
        $user = $app->requireUser($request);
        $mfa = $app->services->get(MfaService::class);
        $session = $app->session($request);

        $sealed = $session->get(self::PENDING_TOTP);
        $secret = is_string($sealed) ? $mfa->openPendingSecret($user, $sealed) : null;
        if ($secret === null) {
            return $app->redirect('/account/totp');
        }

        $codes = $mfa->confirmTotp($user, $secret, $request->input('code'), $app->actor($request));
        if ($codes === null) {
            $session->flash('error', 'totp.error.invalid');

            return $app->redirect('/account/totp');
        }

        $session->remove(self::PENDING_TOTP);
        $session->flash('success', 'totp.enrolled');

        return $app->render($request, 'account/recovery_codes', ['title' => $app->translator->get('recovery.title'), 'codes' => $codes]);
    }

    public function totpRemove(Request $request, App $app): Response
    {
        $user = $app->requireUser($request);
        $session = $app->session($request);

        if (!$app->services->get(Passwords::class)->verify($request->input('current_password'), $user->passwordHash)) {
            $session->flash('error', 'account.error.current_password');

            return $app->redirect('/account');
        }

        try {
            $app->services->get(MfaService::class)->removeTotp($user, $app->actor($request));
            $session->flash('success', 'totp.removed');
        } catch (UserError $e) {
            $session->flash('error', $e->key, $e->params);
        }

        return $app->redirect('/account');
    }

    public function recoveryRegenerate(Request $request, App $app): Response
    {
        $user = $app->requireUser($request);
        $mfa = $app->services->get(MfaService::class);

        if (!$app->services->get(Passwords::class)->verify($request->input('current_password'), $user->passwordHash)) {
            $app->session($request)->flash('error', 'account.error.current_password');

            return $app->redirect('/account');
        }
        if (!$mfa->hasTotp($user)) {
            return $app->redirect('/account');
        }

        return $app->render($request, 'account/recovery_codes', [
            'title' => $app->translator->get('recovery.title'),
            'codes' => $mfa->generateRecoveryCodes($user, $app->actor($request)),
        ]);
    }
}
