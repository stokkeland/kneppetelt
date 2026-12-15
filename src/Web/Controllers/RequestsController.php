<?php

declare(strict_types=1);

namespace Kneppetelt\Web\Controllers;

use Kneppetelt\Core\App;
use Kneppetelt\Core\HttpException;
use Kneppetelt\Core\Request;
use Kneppetelt\Core\Response;
use Kneppetelt\Core\UserError;
use Kneppetelt\Files\ItemRepository;
use Kneppetelt\Files\SpaceRepository;
use Kneppetelt\Receiving\ReceivingService;
use Kneppetelt\Receiving\UploadRequest;
use Kneppetelt\Sharing\LinkService;
use Kneppetelt\Users\User;

/** Staff pages for upload requests: create, list, manage. */
final class RequestsController
{
    public function index(Request $request, App $app): Response
    {
        $user = $this->staff($request, $app);
        $all = $request->queryValue('scope') === 'all';

        return $app->render($request, 'requests/index', [
            'title' => $app->translator->get('requests.title'),
            'requests' => $app->services->get(ReceivingService::class)->listFor($user, $all),
            'all' => $all,
            'canCreate' => $app->services->get(ReceivingService::class)->inboxesFor($user) !== [],
        ]);
    }

    public function form(Request $request, App $app): Response
    {
        $user = $this->staff($request, $app);

        return $this->renderForm($request, $app, $user, ['mode' => 'token', 'verify_email' => '1']);
    }

    public function create(Request $request, App $app): Response
    {
        $user = $this->staff($request, $app);
        $input = [];
        $fields = ['space', 'mode', 'title', 'message', 'expires_days', 'max_files', 'max_total_mb', 'max_file_mb', 'extensions', 'emails', 'users'];
        foreach ($fields as $field) {
            $input[$field] = $request->input($field);
        }
        $input['verify_email'] = $request->input('verify_email');

        try {
            $result = $app->services->get(ReceivingService::class)
                ->create($user, ['verify_email' => $request->input('verify_email') === '1'] + $input, $app->actor($request));
        } catch (UserError $e) {
            return $this->renderForm($request, $app, $user, $input, $e);
        }
        $app->session($request)->flash('success', 'requests.created');

        return $app->redirect('/app/requests/' . $result['request']->uuid);
    }

    public function show(Request $request, App $app): Response
    {
        $user = $this->staff($request, $app);
        $service = $app->services->get(ReceivingService::class);
        $upload = $this->find($request, $app, $user);
        $space = $app->services->get(SpaceRepository::class)->find($upload->spaceId);
        $folder = $upload->folderId === null ? null : $app->services->get(ItemRepository::class)->find($upload->folderId);
        $recipients = [];
        foreach ($service->recipients($upload) as $recipient) {
            $recipients[] = $recipient + ['url' => $service->urlFor($upload, $recipient)];
        }

        return $app->render($request, 'requests/show', [
            'title' => $upload->title,
            'upload' => $upload,
            'publicUrl' => $upload->mode === 'public' ? $service->urlFor($upload) : null,
            'recipients' => $recipients,
            'files' => $service->received($upload),
            'canExtend' => $upload->endedReason !== 'closed' && in_array($upload->mode, $service->modes(), true),
            'space' => $space,
            'folderUrl' => $space !== null && $folder !== null && !$folder->isDeleted()
                ? '/app/spaces/' . $space->slug . '/' . rawurlencode($folder->name) : null,
            'rules' => $app->services->get(LinkService::class)->rules($upload->isSensitive()),
        ]);
    }

    /** close, extend */
    public function action(Request $request, App $app): Response
    {
        $user = $this->staff($request, $app);
        $service = $app->services->get(ReceivingService::class);
        $upload = $this->find($request, $app, $user);

        try {
            match ((string) $request->param('action')) {
                'close' => $service->close($user, $upload, $app->actor($request)),
                'extend' => $service->extend($user, $upload, (int) $request->input('days'), $app->actor($request)),
                default => throw HttpException::status(404),
            };
            $app->session($request)->flash('success', 'links.saved');
        } catch (UserError $e) {
            $app->session($request)->flash('error', $e->key, $e->params);
        }

        return $app->redirect('/app/requests/' . $upload->uuid);
    }

    /** @param array<string, string> $input */
    private function renderForm(Request $request, App $app, User $user, array $input, ?UserError $error = null): Response
    {
        $inboxes = $app->services->get(ReceivingService::class)->inboxesFor($user);

        return $app->render($request, 'requests/form', [
            'title' => $app->translator->get('requests.new'),
            'inboxes' => $inboxes,
            'modes' => $app->services->get(ReceivingService::class)->modes(),
            'input' => $input,
            'standardRules' => $app->services->get(LinkService::class)->rules(false),
            'sensitiveRules' => $app->services->get(LinkService::class)->rules(true),
            'error' => $error?->key,
            'errorParams' => $error === null ? [] : $error->params,
        ], $error === null ? 200 : 422);
    }

    private function find(Request $request, App $app, User $user): UploadRequest
    {
        $service = $app->services->get(ReceivingService::class);
        $upload = $service->findByUuid((string) $request->param('uuid'));
        if ($upload === null || !$service->canManage($user, $upload)) {
            throw HttpException::status(404);
        }

        return $upload;
    }

    private function staff(Request $request, App $app): User
    {
        $user = $app->requireUser($request);
        $app->requireModule('feature.receiving');
        if (!$user->isCorp()) {
            throw HttpException::status(403);
        }

        return $user;
    }
}
