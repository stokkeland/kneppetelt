<?php

declare(strict_types=1);

namespace Kneppetelt\Web\Controllers;

use Kneppetelt\Audit\Actor;
use Kneppetelt\Audit\AuditLog;
use Kneppetelt\Core\App;
use Kneppetelt\Core\HttpException;
use Kneppetelt\Core\RateLimiter;
use Kneppetelt\Core\Request;
use Kneppetelt\Core\Response;
use Kneppetelt\Core\SessionManager;
use Kneppetelt\Core\UserError;
use Kneppetelt\Files\FileService;
use Kneppetelt\Sharing\LinkService;
use Kneppetelt\Sharing\ShareLink;
use Kneppetelt\Users\UserRepository;
use Kneppetelt\Web\FileResponse;

/**
 * What recipients see: /s/{token}. The URL never names a file, folder or
 * space (plan 05); unknown, expired and revoked links all get the same answer.
 */
final class PublicLinkController
{
    public function landing(Request $request, App $app): Response
    {
        [$link, $recipient] = $this->resolve($request, $app);
        $token = (string) $request->param('token');
        $links = $app->services->get(LinkService::class);
        $session = $app->session($request);

        $gate = $links->gate($link, $recipient, $request->user, $session);
        if ($gate === 'gone') {
            return $this->gone($request, $app);
        }
        if ($gate === 'login') {
            $session->set('return_to', '/s/' . $token);

            return $app->redirect('/login');
        }
        if ($gate === 'wrong_account') {
            return $this->page($request, $app, 'share/wrong_account', ['title' => $app->translator->get('landing.wrong_account_title')], 403);
        }
        if ($gate === 'verify' && $recipient !== null) {
            $sent = is_array($session->get('link_verify')) && isset($session->get('link_verify')[(string) $recipient['uuid']]);

            return $this->page($request, $app, 'share/verify', [
                'title' => $app->translator->get('landing.verify_title'),
                'token' => $token,
                'email' => self::maskEmail((string) $recipient['email']),
                'sent' => $sent,
            ]);
        }
        if ($gate === 'passphrase') {
            return $this->page($request, $app, 'share/passphrase', ['title' => $app->translator->get('landing.passphrase_title'), 'token' => $token]);
        }

        $links->recordView($link, $recipient, $request);
        $items = $links->items($link);
        $creator = $app->services->get(UserRepository::class)->find($link->createdBy);
        $used = $recipient === null ? null : (int) $app->db?->fetchValue(
            "SELECT COUNT(*) FROM access_events WHERE recipient_id = ? AND kind = 'download' AND status = 'completed'",
            [$recipient['id']],
        );

        return $this->page($request, $app, 'share/landing', [
            'title' => $link->title,
            'link' => $link,
            'token' => $token,
            'items' => $items,
            'sender' => $creator?->name() ?? '',
            'remaining' => $link->maxPerRecipient === null || $used === null ? null : max(0, $link->maxPerRecipient - $used),
        ]);
    }

    public function download(Request $request, App $app): Response
    {
        [$link, $recipient] = $this->resolve($request, $app);
        $links = $app->services->get(LinkService::class);
        if ($links->gate($link, $recipient, $request->user, $app->session($request)) !== null) {
            return $app->redirect('/s/' . $request->param('token'));
        }

        $item = null;
        foreach ($links->items($link) as $candidate) {
            if ($candidate->uuid === $request->param('item')) {
                $item = $candidate;
            }
        }
        if ($item === null) {
            return $this->gone($request, $app);
        }
        if (!$item->isReleased()) {
            return $app->errorResponse(409, null, $request);
        }

        $eventId = null;
        $onStart = function () use (&$eventId, $links, $link, $recipient, $item, $request, $app): void {
            $eventId = $links->startDownload($link, $recipient, $item, $request);
            $actor = $request->user !== null ? Actor::user($request->user, $request)
                : Actor::anonymous($request, $recipient === null ? null : (string) $recipient['email']);
            $app->services->get(AuditLog::class)->record($actor, 'share_link.download', 'share_link', $link->uuid, [
                'file' => $item->name, 'size' => $item->size, 'mode' => $link->mode,
            ]);
        };
        $onFinish = static function (bool $completed, int $bytes) use (&$eventId, $links, $link, $recipient, $item): void {
            if ($eventId !== null) {
                $links->finishDownload($eventId, $completed, $bytes, $link, $recipient, $item);
            }
        };

        try {
            $response = FileResponse::build($request, $app->services->get(FileService::class), $item, $onStart, $onFinish);
        } catch (UserError $e) {
            return $this->page($request, $app, 'share/limit', [
                'title' => $app->translator->get('landing.limit_title'),
                'messageKey' => $e->key,
            ], 429);
        }

        return $response->setHeader('Cache-Control', 'no-store');
    }

    /** Sends the confirmation code (token links that verify the address). */
    public function sendCode(Request $request, App $app): Response
    {
        [$link, $recipient] = $this->resolve($request, $app);
        $session = $app->session($request);
        if ($recipient !== null && $link->verifyEmail && $link->isLive()) {
            $limiter = $app->services->get(RateLimiter::class);
            if ($limiter->hit('link-code:' . $recipient['id'], 5, 900)) {
                $app->services->get(LinkService::class)->sendVerifyCode($link, $recipient, $session);
                $session->flash('success', 'landing.code_sent');
            } else {
                $session->flash('error', 'mfa.error.too_many_codes');
            }
        }

        return $app->redirect('/s/' . $request->param('token'));
    }

    public function checkCode(Request $request, App $app): Response
    {
        [$link, $recipient] = $this->resolve($request, $app);
        $links = $app->services->get(LinkService::class);
        if ($recipient !== null && !$links->checkVerifyCode($recipient, $request->input('code'), $app->session($request))) {
            $app->session($request)->flash('error', 'mfa.error.invalid');
        }

        return $app->redirect('/s/' . $request->param('token'));
    }

    public function unlock(Request $request, App $app): Response
    {
        [$link] = $this->resolve($request, $app);
        $limiter = $app->services->get(RateLimiter::class);
        $ip = SessionManager::clientIp($request) ?? 'unknown';
        if (
            !$limiter->hit('link-pass:' . $link->id . ':' . $ip, 10, 900)
            || !$app->services->get(LinkService::class)->checkPassphrase($link, $request->input('passphrase'), $app->session($request))
        ) {
            $app->session($request)->flash('error', 'landing.passphrase_wrong');
        }

        return $app->redirect('/s/' . $request->param('token'));
    }

    /** @return array{0: ShareLink, 1: array<string, mixed>|null} */
    private function resolve(Request $request, App $app): array
    {
        $app->requireModule('feature.sharing');
        // Tokens are 256-bit, but slow down anyone trying anyway.
        if (!$app->services->get(RateLimiter::class)->hit('links-ip:' . (SessionManager::clientIp($request) ?? 'unknown'), 300, 300)) {
            throw HttpException::status(429);
        }
        $found = $app->services->get(LinkService::class)->resolve((string) $request->param('token'));
        if ($found === null) {
            throw HttpException::status(404);
        }

        return [$found['link'], $found['recipient']];
    }

    private function gone(Request $request, App $app): Response
    {
        // Same answer as an unknown token: do not reveal that a link once existed.
        return $app->errorResponse(404, null, $request)->setHeader('Cache-Control', 'no-store');
    }

    /** @param array<string, mixed> $data */
    private function page(Request $request, App $app, string $template, array $data, int $status = 200): Response
    {
        return $app->render($request, $template, $data, $status)->setHeader('Cache-Control', 'no-store');
    }

    /** "k***@example.com": enough to recognise, not enough to harvest. */
    private static function maskEmail(string $email): string
    {
        [$local, $domain] = array_pad(explode('@', $email, 2), 2, '');

        return mb_substr($local, 0, 1) . '***@' . $domain;
    }
}
