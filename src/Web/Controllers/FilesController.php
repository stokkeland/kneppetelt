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

/**
 * The file browser for staff: /app/spaces/{slug}/{folder/path}. Readable,
 * bookmarkable URLs are fine here (corp users only, plan 05). A path that
 * names a file downloads it.
 */
final class FilesController
{
    /**
     * Content types sent as-is. Anything else (HTML, SVG, scripts...) goes out
     * as application/octet-stream; every download is an attachment.
     */
    private const SAFE_TYPES = [
        'application/pdf', 'application/zip', 'application/x-7z-compressed', 'application/gzip', 'application/x-tar',
        'application/msword', 'application/vnd.ms-excel', 'application/vnd.ms-powerpoint',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'application/vnd.openxmlformats-officedocument.presentationml.presentation',
        'application/vnd.oasis.opendocument.text', 'application/vnd.oasis.opendocument.spreadsheet',
        'image/png', 'image/jpeg', 'image/gif', 'image/webp', 'image/tiff', 'image/heic',
        'text/plain', 'text/csv', 'audio/mpeg', 'video/mp4', 'video/quicktime',
    ];

    /** Start page: the spaces this user can open. */
    public function home(Request $request, App $app): Response
    {
        $user = $app->requireUser($request);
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

        $folderUrl = '/app/spaces/' . $space->slug . ($item === null ? '' : '/' . $this->encodePath($files->pathOf($item)));
        $rows = [];
        foreach ($children as $child) {
            $rows[] = [
                'item' => $child,
                'url' => $folderUrl . '/' . rawurlencode($child->name),
                'canModify' => $policy->can($user, Policy::MODIFY, $space, $child),
                'canRaise' => $child->classification !== 'sensitive' && !$space->isSensitive() && $policy->can($user, Policy::RAISE, $space, $child),
                'canLower' => $child->classification === 'sensitive' && $policy->can($user, Policy::LOWER, $space, $child),
            ];
        }

        return $app->render($request, 'files/browse', [
            'title' => $item === null ? $space->name : $item->name,
            'space' => $space,
            'folder' => $item,
            'crumbs' => $crumbs,
            'rows' => $rows,
            'canUpload' => $policy->can($user, Policy::UPLOAD, $space, $item),
            'seesAll' => $policy->seesAll($user, $space),
            'roles' => $policy->roles($user, $space),
            'used' => $app->services->get(SpaceRepository::class)->usedBytes($space),
            'targets' => $this->targets($app, $user),
            'chunkBytes' => (int) $app->settings->get('uploads.chunk_bytes', 8 * 1024 * 1024),
            'maxBytes' => (int) $app->settings->get('uploads.max_file_bytes', 10 * 1024 ** 3),
        ]);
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

    /** rename, move, copy, delete, restore, sensitive, standard */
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

        $size = $item->size;
        $offset = 0;
        $length = $size;
        $status = 200;
        $headers = [
            'Content-Type' => in_array($item->mimeType, self::SAFE_TYPES, true) ? (string) $item->mimeType : 'application/octet-stream',
            'Content-Disposition' => self::disposition($item->name),
            'Accept-Ranges' => 'bytes',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
            'Last-Modified' => gmdate('D, d M Y H:i:s', (int) strtotime($item->updatedAt . ' UTC')) . ' GMT',
        ];
        if ($item->sha256 !== null) {
            $headers['ETag'] = '"' . $item->sha256 . '"';
        }

        $range = $request->header('Range');
        $ifRange = $request->header('If-Range');
        if ($range !== null && ($ifRange === null || $ifRange === ($headers['ETag'] ?? null))) {
            if (preg_match('/^bytes=(\d*)-(\d*)$/', trim($range), $m) !== 1 || ($m[1] === '' && $m[2] === '')) {
                return (new Response('', 416, ['Content-Range' => "bytes */{$size}"]));
            }
            if ($m[1] === '') {
                $offset = max(0, $size - (int) $m[2]); // last N bytes
                $end = $size - 1;
            } else {
                $offset = (int) $m[1];
                $end = $m[2] === '' ? $size - 1 : min((int) $m[2], $size - 1);
            }
            if ($offset >= $size || $end < $offset) {
                return (new Response('', 416, ['Content-Range' => "bytes */{$size}"]));
            }
            $length = $end - $offset + 1;
            $status = 206;
            $headers['Content-Range'] = "bytes {$offset}-{$end}/{$size}";
        }
        $headers['Content-Length'] = (string) $length;

        if ($offset === 0 && $request->method !== 'HEAD') {
            // One record per download, not per resumed range.
            $app->services->get(AuditLog::class)->record($app->actor($request), 'item.download', 'item', $item->uuid, [
                'space' => $space->slug, 'name' => $item->name, 'size' => $size, 'partial' => $status === 206,
            ]);
        }

        $files = $app->services->get(FileService::class);

        return Response::stream(static function () use ($files, $item, $offset, $length): void {
            $out = fopen('php://output', 'wb');
            if ($out !== false) {
                $files->readTo($item, $out, $offset, $length);
                fclose($out);
            }
        }, $status, $headers);
    }

    /** RFC 6266 attachment header with an ASCII fallback and the UTF-8 name. */
    public static function disposition(string $name): string
    {
        $ascii = preg_replace('/[^\x20-\x7E]|["\\\\;]/u', '_', $name) ?? 'download';

        return 'attachment; filename="' . $ascii . '"; filename*=UTF-8\'\'' . rawurlencode($name);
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
