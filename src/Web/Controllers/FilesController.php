<?php

declare(strict_types=1);

namespace Kneppetelt\Web\Controllers;

use Kneppetelt\Audit\AuditLog;
use Kneppetelt\Core\App;
use Kneppetelt\Core\HttpException;
use Kneppetelt\Core\Request;
use Kneppetelt\Core\Response;
use Kneppetelt\Core\UserError;
use Kneppetelt\Files\FileService;
use Kneppetelt\Files\Item;
use Kneppetelt\Files\ItemRepository;
use Kneppetelt\Files\Policy;
use Kneppetelt\Files\Space;
use Kneppetelt\Files\SpaceRepository;
use Kneppetelt\Files\UploadService;
use Kneppetelt\Groups\GroupRepository;
use Kneppetelt\Users\User;
use Kneppetelt\Web\FileResponse;

/**
 * The file browser for staff: /app/spaces/{slug}/{folder/path}. Readable,
 * bookmarkable URLs are fine here (corp users only). A path that
 * names a file downloads it.
 */
final class FilesController
{
    /** Start page: the spaces this user can open. */
    public function home(Request $request, App $app): Response
    {
        $user = $app->requireUser($request);
        if ($user->isGuest()) {
            return $app->redirect('/app/shared');
        }
        $spaces = $app->services->get(SpaceRepository::class);
        $list = [];
        foreach ($spaces->accessibleBy($user) as $entry) {
            $list[] = $entry + ['used' => $spaces->usedBytes($entry['space'])];
        }

        return $app->render($request, 'app/dashboard', [
            'title' => $app->translator->get('dashboard.title'),
            'user' => $user,
            'spaces' => $list,
            'managedGroups' => $app->services->get(GroupRepository::class)->managedBy($user->id),
        ]);
    }

    /** A folder listing, or a file download. */
    public function browse(Request $request, App $app): Response
    {
        $user = $app->requireUser($request);
        $space = $this->space($request, $app, $user);
        $files = $app->services->get(FileService::class);

        try {
            $item = $files->resolve($user, $space, (string) ($request->param('path') ?? ''));
        } catch (UserError) {
            throw HttpException::status(404);
        }

        if ($item !== null && !$item->isFolder) {
            return $this->download($request, $app, $user, $space, $item);
        }

        $policy = $files->policy();
        $children = $files->listFolder($user, $space, $item);
        $crumbs = [];
        if ($item !== null) {
            $path = '';
            foreach (explode('/', $files->pathOf($item)) as $name) {
                $path .= '/' . rawurlencode($name);
                $crumbs[] = ['name' => $name, 'url' => '/app/spaces/' . $space->slug . $path];
            }
        }

        $sharing = $app->services->get(\Kneppetelt\Modules\ModuleRegistry::class)->isEnabled('feature.sharing');
        $folderUrl = '/app/spaces/' . $space->slug . ($item === null ? '' : '/' . $this->encodePath($files->pathOf($item)));
        [$sort, $dir] = self::sortOrder($request);
        $children = self::sorted($children, $sort, $dir);
        $rows = [];
        foreach ($children as $child) {
            $rows[] = [
                'item' => $child,
                'url' => $folderUrl . '/' . rawurlencode($child->name),
                'canModify' => $policy->can($user, Policy::MODIFY, $space, $child),
                'canShare' => $sharing && !$child->isFolder && $child->isReleased() && $policy->can($user, Policy::SHARE, $space, $child),
                'canRaise' => $child->classification !== 'sensitive' && !$space->isSensitive() && $policy->can($user, Policy::RAISE, $space, $child),
                'canLower' => $child->classification === 'sensitive' && $policy->can($user, Policy::LOWER, $space, $child),
                // Taking "never" away from someone else's file is for managers (ExpiryService).
                'canExpiry' => !$child->isFolder && $policy->can($user, Policy::MODIFY, $space, $child)
                    && ($child->expiresAt !== null || $child->uploadedBy === $user->id || $child->receivedFor === $user->id
                        || $policy->can($user, Policy::LOWER, $space, $child)),
            ];
        }

        return $app->render($request, 'files/browse', [
            'title' => $item === null ? $space->name : $item->name,
            'space' => $space,
            'folder' => $item,
            'crumbs' => $crumbs,
            'rows' => $rows,
            'canUpload' => $policy->can($user, Policy::UPLOAD, $space, $item),
            'canTrash' => $policy->can($user, Policy::TRASH, $space, null),
            'sort' => $sort,
            'dir' => $dir,
            'folderUrl' => $folderUrl,
            'warnDays' => max(1, (int) $app->settings->get('items.expiry_warning_days', 7)),
            'canPickUp' => $space->externalUploads && $policy->can($user, Policy::PICK_UP, $space, null),
            'pickUp' => $this->takePickUpResult($app, $request, $space->id),
            'seesAll' => $policy->seesAll($user, $space),
            'roles' => $policy->roles($user, $space),
            'used' => $app->services->get(SpaceRepository::class)->usedBytes($space),
            'targets' => $this->targets($app, $user),
            'chunkBytes' => (int) $app->settings->get('uploads.chunk_bytes', 8 * 1024 * 1024),
            'maxBytes' => (int) $app->settings->get('uploads.max_file_bytes', 10 * 1024 ** 3),
        ]);
    }

    /** @return array{0: string, 1: string} the list order from ?sort=&dir= */
    private static function sortOrder(Request $request): array
    {
        $sort = $request->queryValue('sort');
        $sort = in_array($sort, ['name', 'size', 'changed', 'expires'], true) ? $sort : 'name';
        $dir = $request->queryValue('dir') === 'desc' ? 'desc' : 'asc';

        return [$sort, $dir];
    }

    /**
     * Folders first, then files in the chosen order. "Never expires" sorts after every date.
     *
     * @param list<\Kneppetelt\Files\Item> $items
     * @return list<\Kneppetelt\Files\Item>
     */
    private static function sorted(array $items, string $sort, string $dir): array
    {
        usort($items, static function ($a, $b) use ($sort, $dir): int {
            if ($a->isFolder !== $b->isFolder) {
                return $a->isFolder ? -1 : 1;
            }
            $cmp = match ($sort) {
                'size' => $a->size <=> $b->size,
                'changed' => $a->updatedAt <=> $b->updatedAt,
                'expires' => [$a->expiresAt === null, $a->expiresAt] <=> [$b->expiresAt === null, $b->expiresAt],
                default => 0,
            };
            if ($cmp === 0) {
                $cmp = strnatcasecmp($a->name, $b->name);
            }

            return $dir === 'desc' ? -$cmp : $cmp;
        });

        return $items;
    }

    /** @return array<string, mixed>|null the last pick-up result for this space, once */
    private function takePickUpResult(App $app, Request $request, int $spaceId): ?array
    {
        $session = $app->session($request);
        $result = $session->get('pickup_result');
        if (!is_array($result) || ($result['space'] ?? null) !== $spaceId) {
            return null;
        }
        $session->remove('pickup_result');

        return $result;
    }

    /** POST /app/spaces/{slug}/pick-up: managers pick up files added over SFTP. */
    public function pickUp(Request $request, App $app): Response
    {
        $user = $app->requireUser($request);
        $space = $this->space($request, $app, $user);
        $session = $app->session($request);
        try {
            $result = $app->services->get(\Kneppetelt\Files\SpaceService::class)->pickUp($user, $space, $app->actor($request));
            // Shown once, on the next page.
            $session->set('pickup_result', ['space' => $space->id] + $result);
        } catch (UserError $e) {
            $session->flash('error', $e->key, $e->params);
        }

        return $app->redirect('/app/spaces/' . $space->slug);
    }

    public function createFolder(Request $request, App $app): Response
    {
        $user = $app->requireUser($request);
        $space = $this->space($request, $app, $user);
        $files = $app->services->get(FileService::class);
        $parent = $this->optionalItem($app, $request->input('parent'));

        try {
            $files->createFolder($user, $space, $parent, $request->input('name'), $app->actor($request));
        } catch (UserError $e) {
            $app->session($request)->flash('error', $e->key, $e->params);
        }

        return $this->backToFolder($app, $files, $space, $parent);
    }

    /** rename, move, copy, delete, restore, sensitive, standard, expiry */
    public function action(Request $request, App $app): Response
    {
        $user = $app->requireUser($request);
        $files = $app->services->get(FileService::class);
        $item = $app->services->get(ItemRepository::class)->findByUuid((string) $request->param('uuid')) ?? throw HttpException::status(404);
        $space = $files->spaceOf($item);
        if (!$files->policy()->canOpen($user, $space)) {
            throw HttpException::status(404);
        }
        $parent = $item->parentId === null ? null : $app->services->get(ItemRepository::class)->find($item->parentId);
        $actor = $app->actor($request);
        $session = $app->session($request);

        try {
            switch ((string) $request->param('action')) {
                case 'rename':
                    $files->rename($user, $item, $request->input('name'), $actor);
                    $session->flash('success', 'files.renamed');
                    break;
                case 'move':
                case 'copy':
                    [$target, $folder] = $this->target($app, $request->input('target'));
                    $request->param('action') === 'move'
                        ? $files->move($user, $item, $target, $folder, $actor)
                        : $files->copy($user, $item, $target, $folder, $actor);
                    $session->flash('success', $request->param('action') === 'move' ? 'files.moved' : 'files.copied');
                    break;
                case 'delete':
                    $files->delete($user, $item, $actor);
                    $session->flash('success', 'files.deleted');
                    break;
                case 'restore':
                    $files->restore($user, $item, $actor);
                    $session->flash('success', 'files.restored');

                    return $app->redirect('/app/trash/' . $space->slug);
                case 'sensitive':
                    $files->setClassification($user, $item, true, '', $actor);
                    $session->flash('success', 'files.marked_sensitive');
                    break;
                case 'standard':
                    $files->setClassification($user, $item, false, $request->input('reason'), $actor);
                    $session->flash('success', 'files.marked_standard');
                    break;
                case 'expiry':
                    $never = $request->input('never') === '1';
                    $app->services->get(\Kneppetelt\Files\ExpiryService::class)
                        ->setExpiry($user, $item, $never ? null : $request->input('date'), $actor);
                    $session->flash('success', $never ? 'files.expiry_never_saved' : 'files.expiry_saved');
                    break;
                default:
                    throw HttpException::status(404);
            }
        } catch (UserError $e) {
            $session->flash('error', $e->key, $e->params);
            if ($request->param('action') === 'restore') {
                return $app->redirect('/app/trash/' . $space->slug);
            }
        }

        return $this->backToFolder($app, $files, $space, $parent);
    }

    public function trash(Request $request, App $app): Response
    {
        $user = $app->requireUser($request);
        $space = $this->space($request, $app, $user);
        $files = $app->services->get(FileService::class);

        try {
            $items = $files->trash($user, $space);
        } catch (UserError) {
            throw HttpException::status(403);
        }

        return $app->render($request, 'files/trash', [
            'title' => $app->translator->get('files.trash'),
            'space' => $space,
            'items' => $items,
            'days' => (int) $app->settings->get('items.trash_days', 30),
        ]);
    }

    private function download(Request $request, App $app, User $user, Space $space, Item $item): Response
    {
        if (!$item->isReleased()) {
            return $app->errorResponse(409, null, $request);
        }

        // One audit record per download, not per resumed range.
        $audit = static fn () => $app->services->get(AuditLog::class)->record($app->actor($request), 'item.download', 'item', $item->uuid, [
            'space' => $space->slug, 'name' => $item->name, 'size' => $item->size,
        ]);

        return FileResponse::build($request, $app->services->get(FileService::class), $item, $audit);
    }

    private function space(Request $request, App $app, User $user): Space
    {
        $space = $app->services->get(SpaceRepository::class)->findBySlug((string) $request->param('slug'));
        if ($space === null || !$app->services->get(FileService::class)->policy()->canOpen($user, $space)) {
            throw HttpException::status(404);
        }

        return $space;
    }

    private function optionalItem(App $app, string $uuid): ?Item
    {
        if ($uuid === '') {
            return null;
        }

        return $app->services->get(ItemRepository::class)->findByUuid($uuid) ?? throw new UserError('files.error.not_found');
    }

    /**
     * Places the user can move or copy to: each space root and folder where they may upload.
     *
     * @return list<array{value: string, label: string}>
     */
    private function targets(App $app, User $user): array
    {
        $spaces = $app->services->get(SpaceRepository::class)->accessibleBy($user);
        $files = $app->services->get(FileService::class);
        $policy = $files->policy();
        $byId = [];
        $targets = [];
        foreach ($spaces as $entry) {
            $space = $entry['space'];
            $byId[$space->id] = $space;
            if ($policy->can($user, Policy::UPLOAD, $space, null)) {
                $targets[] = ['value' => $space->uuid, 'label' => $space->name . ' /'];
            }
        }
        foreach ($app->services->get(ItemRepository::class)->folders(array_keys($byId)) as $folder) {
            $space = $byId[$folder->spaceId];
            if ($policy->can($user, Policy::UPLOAD, $space, $folder)) {
                $relative = substr($folder->storageKey, strlen($space->rootPath) + 1);
                $targets[] = ['value' => $space->uuid . ':' . $folder->uuid, 'label' => $space->name . ' / ' . $relative];
            }
        }

        return $targets;
    }

    /** @return array{0: Space, 1: ?Item} */
    private function target(App $app, string $value): array
    {
        [$spaceUuid, $folderUuid] = array_pad(explode(':', $value, 2), 2, '');
        $space = $app->services->get(SpaceRepository::class)->findByUuid($spaceUuid) ?? throw new UserError('files.error.not_found');

        return [$space, $folderUuid === '' ? null : $this->optionalItem($app, $folderUuid)];
    }

    private function backToFolder(App $app, FileService $files, Space $space, ?Item $folder): Response
    {
        $path = $folder === null || $folder->isDeleted() ? '' : '/' . $this->encodePath($files->pathOf($folder));

        return Response::redirect($app->url->to('/app/spaces/' . $space->slug . $path));
    }

    private function encodePath(string $path): string
    {
        return implode('/', array_map('rawurlencode', explode('/', $path)));
    }
}
