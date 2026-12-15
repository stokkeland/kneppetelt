<?php

declare(strict_types=1);

namespace Kneppetelt\Web\Controllers\Admin;

use Kneppetelt\Core\App;
use Kneppetelt\Core\HttpException;
use Kneppetelt\Core\Request;
use Kneppetelt\Core\Response;
use Kneppetelt\Core\UserError;
use Kneppetelt\Files\Policy;
use Kneppetelt\Files\Space;
use Kneppetelt\Files\SpaceRepository;
use Kneppetelt\Files\SpaceService;
use Kneppetelt\Groups\GroupRepository;
use Kneppetelt\Storage\StorageService;

/** Admin: spaces, their settings, group grants, reindex and archive. */
final class SpacesController
{
    public function index(Request $request, App $app): Response
    {
        $app->requireAdmin($request);
        $repo = $app->services->get(SpaceRepository::class);
        $storages = [];
        foreach ($app->services->get(StorageService::class)->all() as $storage) {
            $storages[$storage['id']] = $storage['name'];
        }
        $rows = [];
        foreach ($repo->all(true) as $space) {
            $rows[] = ['space' => $space, 'used' => $repo->usedBytes($space), 'storage' => $storages[$space->storageId] ?? '?',
                'groups' => count($repo->grantedGroups($space))];
        }

        return $app->render($request, 'admin/spaces/index', [
            'title' => $app->translator->get('admin.spaces.title'),
            'rows' => $rows,
            'hasStorage' => $storages !== [],
        ]);
    }

    public function createForm(Request $request, App $app): Response
    {
        $app->requireAdmin($request);

        return $this->renderCreate($request, $app, [
            'name' => '', 'slug' => '', 'description' => '', 'root_path' => '', 'kind' => 'share', 'classification' => 'standard',
            'storage_id' => '',
            'quota_gb' => (string) round((int) $app->settings->get('spaces.default_quota_bytes', 20 * 1024 ** 3) / 1024 ** 3, 2),
        ]);
    }

    public function create(Request $request, App $app): Response
    {
        $app->requireAdmin($request);
        $input = [];
        foreach (['name', 'slug', 'description', 'root_path', 'kind', 'classification', 'storage_id', 'quota_gb'] as $field) {
            $input[$field] = $request->input($field);
        }

        try {
            $space = $app->services->get(SpaceService::class)->create([
                'name' => $input['name'], 'slug' => $input['slug'], 'description' => $input['description'],
                'storage_id' => (int) $input['storage_id'], 'root_path' => $input['root_path'], 'kind' => $input['kind'],
                'classification' => $input['classification'], 'quota_gb' => $input['quota_gb'],
            ], $app->actor($request));
        } catch (UserError $e) {
            return $this->renderCreate($request, $app, $input, $e);
        }

        $app->session($request)->flash('success', 'admin.spaces.created', ['name' => $space->name]);

        return $app->redirect('/admin/spaces/' . $space->uuid);
    }

    public function show(Request $request, App $app): Response
    {
        $app->requireAdmin($request);
        $space = $this->find($request, $app);
        $repo = $app->services->get(SpaceRepository::class);
        $granted = $repo->grantedGroups($space);
        $grantedIds = array_column($granted, 'id');

        return $app->render($request, 'admin/spaces/show', [
            'title' => $space->name,
            'space' => $space,
            'used' => $repo->usedBytes($space),
            'storage' => $app->services->get(StorageService::class)->find($space->storageId),
            'granted' => $granted,
            'roles' => Policy::ROLES,
            'otherGroups' => array_values(array_filter(
                $app->services->get(GroupRepository::class)->all(),
                static fn (array $g): bool => !in_array($g['id'], $grantedIds, true),
            )),
            'reindex' => $this->takeReindexResult($app, $request),
            'siteExpiryDays' => (int) $app->settings->get('items.default_expiry_days', 60),
        ]);
    }

    public function update(Request $request, App $app): Response
    {
        $app->requireAdmin($request);
        $space = $this->find($request, $app);

        try {
            $app->services->get(SpaceService::class)->update($space, [
                'name' => $request->input('name'),
                'description' => $request->input('description'),
                'classification' => $request->input('classification'),
                'quota_gb' => $request->input('quota_gb'),
                'expiry_days' => $request->input('expiry_days'),
                'reason' => $request->input('reason'),
            ], $app->actor($request));
            $app->session($request)->flash('success', 'admin.spaces.saved');
        } catch (UserError $e) {
            $app->session($request)->flash('error', $e->key, $e->params);
        }

        return $app->redirect('/admin/spaces/' . $space->uuid);
    }

    /** @return array<string, mixed>|null the last reindex result, shown once */
    private function takeReindexResult(App $app, Request $request): ?array
    {
        $session = $app->session($request);
        $result = $session->get('reindex_result');
        $session->remove('reindex_result');

        return is_array($result) ? $result : null;
    }

    /** grant, revoke, reindex, external-on, external-off, archive, unarchive */
    public function action(Request $request, App $app): Response
    {
        $app->requireAdmin($request);
        $space = $this->find($request, $app);
        $service = $app->services->get(SpaceService::class);
        $actor = $app->actor($request);
        $session = $app->session($request);

        try {
            switch ((string) $request->param('action')) {
                case 'grant':
                    $service->grant($space, $request->input('group'), $request->input('role'), $actor);
                    break;
                case 'revoke':
                    $service->revoke($space, $request->input('group'), $actor);
                    break;
                case 'reindex':
                    $session->set('reindex_result', $service->reindex($space, $actor));
                    break;
                case 'external-on':
                case 'external-off':
                    $service->setExternalUploads($space, $request->param('action') === 'external-on', $actor);
                    break;
                case 'archive':
                case 'unarchive':
                    $service->setArchived($space, $request->param('action') === 'archive', $actor);
                    break;
                default:
                    throw HttpException::status(404);
            }
            $session->flash('success', 'admin.spaces.saved');
        } catch (UserError $e) {
            $session->flash('error', $e->key, $e->params);
        }

        return $app->redirect('/admin/spaces/' . $space->uuid);
    }

    /** @param array<string, string> $values */
    private function renderCreate(Request $request, App $app, array $values, ?UserError $error = null): Response
    {
        return $app->render($request, 'admin/spaces/create', [
            'title' => $app->translator->get('admin.spaces.new'),
            'values' => $values,
            'storages' => $app->services->get(StorageService::class)->all(),
            'error' => $error?->key,
            'errorParams' => $error === null ? [] : $error->params,
        ], $error === null ? 200 : 422);
    }

    private function find(Request $request, App $app): Space
    {
        return $app->services->get(SpaceRepository::class)->findByUuid((string) $request->param('uuid')) ?? throw HttpException::status(404);
    }
}
