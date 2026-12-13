<?php

declare(strict_types=1);

namespace Kneppetelt\Web\Controllers;

use Kneppetelt\Core\App;
use Kneppetelt\Core\Request;
use Kneppetelt\Core\Response;
use Kneppetelt\Core\UserError;
use Kneppetelt\Files\ItemRepository;
use Kneppetelt\Files\SpaceRepository;
use Kneppetelt\Files\UploadService;
use Kneppetelt\Users\User;

/**
 * Internal JSON API for chunked uploads, used by assets/js/upload.js.
 * Session cookie plus X-CSRF-Token header; not a public API.
 *
 *   POST   /api/uploads                 {space, parent, name, size} -> {upload, chunkBytes, received}
 *   GET    /api/uploads/{id}            -> {received, total}
 *   PUT    /api/uploads/{id}?offset=N   raw chunk bytes -> {received}
 *   POST   /api/uploads/{id}/complete   -> {item, name}
 *   DELETE /api/uploads/{id}
 */
final class UploadApiController
{
    public function start(Request $request, App $app): Response
    {
        return $this->guard($request, $app, function (User $user) use ($request, $app): Response {
            $data = $request->json();
            $space = $app->services->get(SpaceRepository::class)->findByUuid((string) ($data['space'] ?? ''))
                ?? throw new UserError('files.error.not_found');
            $parentUuid = (string) ($data['parent'] ?? '');
            $parent = $parentUuid === '' ? null
                : ($app->services->get(ItemRepository::class)->findByUuid($parentUuid) ?? throw new UserError('files.error.not_found'));
            $size = $data['size'] ?? null;
            if (!is_int($size)) {
                throw new UserError('upload.error.chunk_size');
            }

            $started = $app->services->get(UploadService::class)->start($user, $space, $parent, (string) ($data['name'] ?? ''), $size);

            return Response::json($started, 201);
        });
    }

    public function status(Request $request, App $app): Response
    {
        return $this->guard($request, $app, fn (User $user): Response => Response::json(
            $app->services->get(UploadService::class)->status($user, (string) $request->param('uuid')),
        ));
    }

    public function chunk(Request $request, App $app): Response
    {
        return $this->guard($request, $app, function (User $user) use ($request, $app): Response {
            $offset = filter_var($request->queryValue('offset'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
            if ($offset === false) {
                throw new UserError('upload.error.chunk_size');
            }
            $received = $app->services->get(UploadService::class)->append($user, (string) $request->param('uuid'), $offset, $request->bodyStream());

            return Response::json(['received' => $received]);
        });
    }

    public function complete(Request $request, App $app): Response
    {
        return $this->guard($request, $app, function (User $user) use ($request, $app): Response {
            $item = $app->services->get(UploadService::class)->complete($user, (string) $request->param('uuid'), $app->actor($request));

            return Response::json(['item' => $item->uuid, 'name' => $item->name, 'scan' => $item->scanStatus], 201);
        });
    }

    public function abort(Request $request, App $app): Response
    {
        return $this->guard($request, $app, function (User $user) use ($request, $app): Response {
            $app->services->get(UploadService::class)->abort($user, (string) $request->param('uuid'));

            return new Response('', 204);
        });
    }

    /** Runs $work for a signed-in user, turning problems into JSON errors. */
    private function guard(Request $request, App $app, callable $work): Response
    {
        $user = $request->user;
        if ($user === null) {
            return Response::json(['error' => $app->translator->get('upload.error.signed_out')], 401);
        }

        try {
            return $work($user);
        } catch (UserError $e) {
            $body = ['error' => $app->translator->get($e->key, $e->params), 'code' => $e->key];
            if (isset($e->params['received'])) {
                $body['received'] = $e->params['received'];
            }

            return Response::json($body, $e->key === 'upload.error.offset' ? 409 : 422);
        }
    }
}
