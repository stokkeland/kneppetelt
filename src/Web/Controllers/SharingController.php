<?php

declare(strict_types=1);

namespace Kneppetelt\Web\Controllers;

use Kneppetelt\Core\App;
use Kneppetelt\Core\HttpException;
use Kneppetelt\Core\Request;
use Kneppetelt\Core\Response;
use Kneppetelt\Core\UserError;
use Kneppetelt\Files\FileService;
use Kneppetelt\Files\Item;
use Kneppetelt\Files\ItemRepository;
use Kneppetelt\Files\SpaceRepository;
use Kneppetelt\Sharing\GuestService;
use Kneppetelt\Sharing\LinkService;
use Kneppetelt\Sharing\RecipientListService;
use Kneppetelt\Sharing\ShareLink;
use Kneppetelt\Users\User;

/** Staff pages for share links: create, list, manage. And "Shared with me". */
final class SharingController
{
    /** The share form for the files picked in the browser (?items[]=uuid...). */
    public function form(Request $request, App $app): Response
    {
        $user = $this->staff($request, $app);
        $items = $this->items($request, $app, $user, (array) ($request->query['items'] ?? []));

        return $this->renderForm($request, $app, $user, $items, []);
    }

    public function create(Request $request, App $app): Response
    {
        $user = $this->staff($request, $app);
        $items = $this->items($request, $app, $user, (array) ($request->post['items'] ?? []));
        $input = [
            'mode' => $request->input('mode'),
            'title' => $request->input('title'),
            'message' => $request->input('message'),
            'expires_days' => $request->input('expires_days'),
            'max_total' => $request->input('max_total'),
            'max_per_window' => $request->input('max_per_window'),
            'window_hours' => $request->input('window_hours'),
            'max_per_recipient' => $request->input('max_per_recipient'),
            'verify_email' => $request->input('verify_email') === '1',
            'passphrase' => $request->input('passphrase'),
            'notify' => $request->input('notify') === '1',
            'emails' => $request->input('emails'),
            'recipient_list' => $request->input('recipient_list'),
            'users' => $request->input('users'),
            'guest_lists' => array_values(array_filter((array) ($request->post['guest_lists'] ?? []), 'is_string')),
        ];

        try {
            $result = $app->services->get(LinkService::class)->create($user, $items, $input, $app->actor($request));
        } catch (UserError $e) {
            return $this->renderForm($request, $app, $user, $items, $input, $e);
        }

        $app->session($request)->flash('success', 'share.created');

        return $app->redirect('/app/links/' . $result['link']->uuid);
    }

    public function index(Request $request, App $app): Response
    {
        $user = $this->staff($request, $app);
        $all = $request->queryValue('scope') === 'all';

        return $app->render($request, 'links/index', [
            'title' => $app->translator->get('links.title'),
            'links' => $app->services->get(LinkService::class)->listFor($user, $all),
            'all' => $all,
        ]);
    }

    public function show(Request $request, App $app): Response
    {
        $user = $this->staff($request, $app);
        $links = $app->services->get(LinkService::class);
        $link = $this->link($request, $app, $user);
        $recipients = [];
        foreach ($links->recipients($link) as $recipient) {
            $recipients[] = $recipient + ['url' => $links->urlFor($link, $recipient)];
        }

        return $app->render($request, 'links/show', [
            'title' => $link->title,
            'link' => $link,
            'publicUrl' => $link->mode === 'public' ? $links->urlFor($link) : null,
            'items' => $links->items($link),
            'recipients' => $recipients,
            'log' => $links->accessLog($link),
            'space' => $app->services->get(SpaceRepository::class)->find($link->spaceId),
            'rules' => $links->rules($link->isSensitive()),
        ]);
    }

    /** revoke, extend, resend, revoke-recipient */
    public function action(Request $request, App $app): Response
    {
        $user = $this->staff($request, $app);
        $links = $app->services->get(LinkService::class);
        $link = $this->link($request, $app, $user);
        $actor = $app->actor($request);
        $session = $app->session($request);

        try {
            match ((string) $request->param('action')) {
                'revoke' => $links->revoke($user, $link, $actor),
                'extend' => $links->extend($user, $link, (int) $request->input('days'), $actor),
                'resend' => $links->resend($user, $link, $request->input('recipient'), $actor),
                'revoke-recipient' => $links->revokeRecipient($user, $link, $request->input('recipient'), $actor),
                default => throw HttpException::status(404),
            };
            $session->flash('success', 'links.saved');
        } catch (UserError $e) {
            $session->flash('error', $e->key, $e->params);
        }

        return $app->redirect('/app/links/' . $link->uuid);
    }

    /** Links shared with the signed-in user (guests, and staff who received guest links). */
    public function sharedWithMe(Request $request, App $app): Response
    {
        $user = $app->requireUser($request);
        $app->requireModule('feature.sharing');

        return $app->render($request, 'share/shared', [
            'title' => $app->translator->get('shared.title'),
            'entries' => $app->services->get(LinkService::class)->sharedWith($user),
        ]);
    }

    /**
     * @param list<Item> $items
     * @param array<string, mixed> $input
     */
    private function renderForm(Request $request, App $app, User $user, array $items, array $input, ?UserError $error = null): Response
    {
        $files = $app->services->get(FileService::class);
        $space = $app->services->get(SpaceRepository::class)->find($items[0]->spaceId);
        $sensitive = false;
        foreach ($items as $item) {
            $sensitive = $sensitive || $files->isSensitive($item, $space);
        }
        $links = $app->services->get(LinkService::class);

        return $app->render($request, 'share/form', [
            'title' => $app->translator->get('share.title'),
            'items' => $items,
            'space' => $space,
            'sensitive' => $sensitive,
            'rules' => $links->rules($sensitive),
            'pickable' => $app->services->get(GuestService::class)->pickable($user),
            'recipientLists' => $app->services->get(RecipientListService::class)->all(),
            'input' => $input + [
                'mode' => $sensitive ? 'guest' : 'token',
                'title' => count($items) === 1 ? $items[0]->name : '',
                'verify_email' => true,
            ],
            'error' => $error?->key,
            'errorParams' => $error === null ? [] : $error->params,
        ], $error === null ? 200 : 422);
    }

    /**
     * @param array<mixed> $uuids
     * @return list<Item>
     */
    private function items(Request $request, App $app, User $user, array $uuids): array
    {
        $repo = $app->services->get(ItemRepository::class);
        $items = [];
        foreach (array_slice($uuids, 0, 500) as $uuid) {
            $item = is_string($uuid) ? $repo->findByUuid($uuid) : null;
            if ($item === null || $item->isDeleted() || $item->isFolder) {
                continue;
            }
            $space = $app->services->get(SpaceRepository::class)->find($item->spaceId);
            if ($space !== null && $app->services->get(FileService::class)->policy()->canOpen($user, $space)) {
                $items[$item->id] = $item;
            }
        }
        if ($items === []) {
            $app->session($request)->flash('error', 'share.error.no_items');
            throw HttpException::redirect($app->url->to('/app'));
        }

        return array_values($items);
    }

    private function staff(Request $request, App $app): User
    {
        $user = $app->requireUser($request);
        $app->requireModule('feature.sharing');
        if (!$user->isCorp()) {
            throw HttpException::status(403);
        }

        return $user;
    }

    private function link(Request $request, App $app, User $user): ShareLink
    {
        $links = $app->services->get(LinkService::class);
        $link = $links->findByUuid((string) $request->param('uuid'));
        if ($link === null || !$links->canManage($user, $link)) {
            throw HttpException::status(404);
        }

        return $link;
    }
}
