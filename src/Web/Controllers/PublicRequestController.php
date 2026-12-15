<?php

declare(strict_types=1);

namespace Kneppetelt\Web\Controllers;

use Kneppetelt\Audit\Actor;
use Kneppetelt\Core\App;
use Kneppetelt\Core\HttpException;
use Kneppetelt\Core\RateLimiter;
use Kneppetelt\Core\Request;
use Kneppetelt\Core\Response;
use Kneppetelt\Core\SessionManager;
use Kneppetelt\Core\UserError;
use Kneppetelt\Files\ItemRepository;
use Kneppetelt\Files\UploadOwner;
use Kneppetelt\Files\UploadService;
use Kneppetelt\Receiving\ReceivingService;
use Kneppetelt\Receiving\UploadRequest;
use Kneppetelt\Sharing\LinkService;
use Kneppetelt\Users\UserRepository;

/**
 * The upload page people outside the business use: /r/{token}. They see the
 * request and the files they uploaded in this visit, never the inbox itself.
 */
final class PublicRequestController
{
    private const SESSION_KEY = 'request_uploads';

    public function page(Request $request, App $app): Response
    {
        [$upload, $recipient] = $this->resolve($request, $app);
        $token = (string) $request->param('token');
        $session = $app->session($request);
        $gate = $app->services->get(ReceivingService::class)->gate($upload, $recipient, $request->user, $session);

        if ($gate === 'gone') {
            return $app->errorResponse(404, null, $request)->setHeader('Cache-Control', 'no-store');
        }
        if ($gate === 'login') {
            $session->set('return_to', '/r/' . $token);

            return $app->redirect('/login');
        }
        if ($gate === 'wrong_account') {
            return $app->render($request, 'share/wrong_account', ['title' => $app->translator->get('landing.wrong_account_title')], 403);
        }
        if ($gate === 'verify' && $recipient !== null) {
            return $app->render($request, 'share/verify', [
                'title' => $app->translator->get('landing.verify_title'),
                'action' => '/r/' . $token,
                'email' => LinkService::maskEmail((string) $recipient['email']),
                'sent' => $app->services->get(LinkService::class)->isCodeSent($recipient, $session),
            ])->setHeader('Cache-Control', 'no-store');
        }

        $app->services->get(ReceivingService::class)->recordVisit($recipient);
        $creator = $app->services->get(UserRepository::class)->find($upload->createdBy);
        $items = $app->services->get(ItemRepository::class);
        $mine = [];
        foreach ($this->visitUploads($request, $app, $upload) as $uuid) {
            $item = $items->findByUuid($uuid);
            if ($item !== null && !$item->isDeleted()) {
                $mine[] = $item;
            }
        }

        return $app->render($request, 'requests/upload', [
            'title' => $upload->title,
            'upload' => $upload,
            'token' => $token,
            // The upload script needs the CSRF token, also for visitors without an account.
            'csrfMeta' => true,
            'sender' => $creator?->name() ?? '',
            'mine' => $mine,
            'askEmail' => $recipient === null && $request->user === null,
            'chunkBytes' => (int) $app->settings->get('uploads.chunk_bytes', 8 * 1024 * 1024),
            'maxBytes' => $upload->maxFileBytes ?? (int) $app->settings->get('uploads.max_file_bytes', 10 * 1024 ** 3),
        ])->setHeader('Cache-Control', 'no-store');
    }

    /** Emails the confirmation code (requests that verify the address). */
    public function sendCode(Request $request, App $app): Response
    {
        [$upload, $recipient] = $this->resolve($request, $app);
        $session = $app->session($request);
        if ($recipient !== null && $this->gate($request, $app, $upload, $recipient) === 'verify') {
            if ($app->services->get(RateLimiter::class)->hit('request-code:' . $recipient['id'], 5, 900)) {
                $app->services->get(LinkService::class)->sendVerifyCode($recipient, $session);
                $session->flash('success', 'landing.code_sent');
            } else {
                $session->flash('error', 'mfa.error.too_many_codes');
            }
        }

        return $app->redirect('/r/' . $request->param('token'));
    }

    public function checkCode(Request $request, App $app): Response
    {
        [$upload, $recipient] = $this->resolve($request, $app);
        $session = $app->session($request);
        if (
            $recipient !== null && $this->gate($request, $app, $upload, $recipient) === 'verify'
            && !$app->services->get(LinkService::class)->checkVerifyCode($recipient, $request->input('code'), $session)
        ) {
            $session->flash('error', 'mfa.error.invalid');
        }

        return $app->redirect('/r/' . $request->param('token'));
    }

    /** POST /r/{token}/api/uploads {name, size} */
    public function start(Request $request, App $app): Response
    {
        return $this->api($request, $app, function (UploadRequest $upload, ?array $recipient) use ($request, $app): Response {
            $data = $request->json();
            $size = $data['size'] ?? null;
            if (!is_int($size)) {
                throw new UserError('upload.error.chunk_size');
            }
            $started = $app->services->get(ReceivingService::class)
                ->startUpload($upload, $recipient, $this->owner($request, $app), (string) ($data['name'] ?? ''), $size);

            return Response::json($started, 201);
        });
    }

    public function status(Request $request, App $app): Response
    {
        return $this->api($request, $app, fn (): Response => Response::json(
            $app->services->get(UploadService::class)->status($this->owner($request, $app), (string) $request->param('uuid')),
        ));
    }

    public function chunk(Request $request, App $app): Response
    {
        return $this->api($request, $app, function () use ($request, $app): Response {
            $offset = filter_var($request->queryValue('offset'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
            if ($offset === false) {
                throw new UserError('upload.error.chunk_size');
            }
            $received = $app->services->get(UploadService::class)
                ->append($this->owner($request, $app), (string) $request->param('uuid'), $offset, $request->bodyStream());

            return Response::json(['received' => $received]);
        });
    }

    public function complete(Request $request, App $app): Response
    {
        return $this->api($request, $app, function (UploadRequest $upload, ?array $recipient) use ($request, $app): Response {
            $actor = $request->user !== null ? Actor::user($request->user, $request)
                : Actor::anonymous($request, $recipient === null ? null : (string) $recipient['email']);
            $item = $app->services->get(ReceivingService::class)->completeUpload(
                $upload,
                $recipient,
                $request->user,
                $this->owner($request, $app),
                (string) $request->param('uuid'),
                $actor,
            );
            // Remember it for this visit: the uploader sees only these.
            $session = $app->session($request);
            $all = (array) $session->get(self::SESSION_KEY, []);
            $all[$upload->uuid] = array_values(array_unique([...(array) ($all[$upload->uuid] ?? []), $item->uuid]));
            $session->set(self::SESSION_KEY, $all);

            return Response::json(['item' => $item->uuid, 'name' => $item->name, 'scan' => $item->scanStatus], 201);
        });
    }

    public function abort(Request $request, App $app): Response
    {
        return $this->api($request, $app, function () use ($request, $app): Response {
            $app->services->get(UploadService::class)->abort($this->owner($request, $app), (string) $request->param('uuid'));

            return new Response('', 204);
        });
    }

    /** "I'm done": receipt to the uploader, notice to the requester. */
    public function done(Request $request, App $app): Response
    {
        [$upload, $recipient] = $this->resolve($request, $app);
        if ($this->gate($request, $app, $upload, $recipient) !== null) {
            return $app->redirect('/r/' . $request->param('token'));
        }
        $email = $request->user->email ?? ($recipient === null ? trim($request->input('receipt_email')) : (string) $recipient['email']);
        $count = $app->services->get(ReceivingService::class)->finishVisit(
            $upload,
            $email === '' ? null : $email,
            $this->visitUploads($request, $app, $upload),
        );
        $session = $app->session($request);
        $all = (array) $session->get(self::SESSION_KEY, []);
        unset($all[$upload->uuid]);
        $session->set(self::SESSION_KEY, $all);

        return $app->render($request, 'requests/done', ['title' => $app->translator->get('requests.done_title'), 'count' => $count])
            ->setHeader('Cache-Control', 'no-store');
    }

    /** @param array<string, mixed>|null $recipient */
    private function gate(Request $request, App $app, UploadRequest $upload, ?array $recipient): ?string
    {
        return $app->services->get(ReceivingService::class)->gate($upload, $recipient, $request->user, $app->session($request));
    }

    /** @return array{0: UploadRequest, 1: array<string, mixed>|null} */
    private function resolve(Request $request, App $app): array
    {
        $app->requireModule('feature.receiving');
        if (!$app->services->get(RateLimiter::class)->hit('requests-ip:' . (SessionManager::clientIp($request) ?? 'unknown'), 600, 300)) {
            throw HttpException::status(429);
        }
        $found = $app->services->get(ReceivingService::class)->resolve((string) $request->param('token'));
        if ($found === null) {
            throw HttpException::status(404);
        }

        return [$found['request'], $found['recipient']];
    }

    /** Runs an API call after checking the request may take uploads now; errors become JSON. */
    private function api(Request $request, App $app, callable $work): Response
    {
        try {
            [$upload, $recipient] = $this->resolve($request, $app);
            $gate = $this->gate($request, $app, $upload, $recipient);
            if ($gate !== null) {
                throw new UserError($gate === 'verify' ? 'request.error.verify' : 'request.error.closed');
            }

            return $work($upload, $recipient);
        } catch (UserError $e) {
            $body = ['error' => $app->translator->get($e->key, $e->params), 'code' => $e->key];
            if (isset($e->params['received'])) {
                $body['received'] = $e->params['received'];
            }

            return Response::json($body, $e->key === 'upload.error.offset' ? 409 : 422);
        }
    }

    /** Uploads belong to the signed-in user, or else to this browser session. */
    private function owner(Request $request, App $app): UploadOwner
    {
        if ($request->user !== null) {
            return UploadOwner::user($request->user);
        }
        $session = $app->session($request);
        // Make sure the session is stored, so the same browser can continue the upload.
        $session->csrfToken();

        return UploadOwner::session((string) $app->crypto?->hash($session->token(), 'upload-owner'));
    }

    /** @return list<string> item uuids uploaded to this request in this browser session */
    private function visitUploads(Request $request, App $app, UploadRequest $upload): array
    {
        $all = (array) $app->session($request)->get(self::SESSION_KEY, []);

        return array_values(array_filter((array) ($all[$upload->uuid] ?? []), 'is_string'));
    }
}
