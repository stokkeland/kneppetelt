<?php

declare(strict_types=1);

namespace Kneppetelt\Web\Controllers\Admin;

use Kneppetelt\Core\App;
use Kneppetelt\Core\HttpException;
use Kneppetelt\Core\Request;
use Kneppetelt\Core\Response;
use Kneppetelt\Core\UserError;
use Kneppetelt\Files\SpaceRepository;
use Kneppetelt\Storage\StorageService;

/** Admin: storage backends (local folders, Azure containers). */
final class StoragesController
{
    public function index(Request $request, App $app): Response
    {
        $app->requireAdmin($request);
        $storages = $app->services->get(StorageService::class)->all();
        $spaces = $app->services->get(SpaceRepository::class);
        foreach ($storages as $i => $storage) {
            $storages[$i]['spaces'] = count($spaces->onStorage($storage['id']));
        }

        return $app->render($request, 'admin/storages/index', ['title' => $app->translator->get('admin.storages.title'), 'storages' => $storages]);
    }

    public function form(Request $request, App $app): Response
    {
        $app->requireAdmin($request);
        $storage = $this->find($request, $app);

        return $app->render($request, 'admin/storages/form', [
            'title' => $storage === null ? $app->translator->get('admin.storages.new') : $storage['name'],
            'storage' => $storage,
            'driver' => $storage['driver'] ?? ($request->queryValue('driver') === 'azure_blob' ? 'azure_blob' : 'local'),
            'values' => ['name' => $storage['name'] ?? ''] + ($storage['settings'] ?? []),
        ]);
    }

    public function save(Request $request, App $app): Response
    {
        $app->requireAdmin($request);
        $service = $app->services->get(StorageService::class);
        $storage = $this->find($request, $app);
        $driver = $storage['driver'] ?? ($request->input('driver') === 'azure_blob' ? 'azure_blob' : 'local');
        $settings = $driver === 'local'
            ? ['root' => $request->input('root')]
            : ['account' => $request->input('account'), 'container' => $request->input('container'),
                'key' => $request->input('key'), 'endpoint' => $request->input('endpoint')];

        try {
            if ($storage === null) {
                $service->create($request->input('name'), $driver, $settings, $app->actor($request));
            } else {
                $service->update($storage, $request->input('name'), $settings, $app->actor($request));
            }
        } catch (UserError $e) {
            unset($settings['key']);

            return $app->render($request, 'admin/storages/form', [
                'title' => $app->translator->get('admin.storages.new'),
                'storage' => $storage,
                'driver' => $driver,
                'values' => ['name' => $request->input('name')] + $settings,
                'error' => $e->key,
                'errorParams' => $e->params,
            ], 422);
        }

        $app->session($request)->flash('success', 'admin.storages.saved');

        return $app->redirect('/admin/storages');
    }

    public function test(Request $request, App $app): Response
    {
        $app->requireAdmin($request);
        $storage = $this->find($request, $app) ?? throw HttpException::status(404);
        $problem = $app->services->get(StorageService::class)->test($storage['id']);
        $app->session($request)->flash(
            $problem === null ? 'success' : 'error',
            $problem === null ? 'admin.storages.test_ok' : 'storage.error.check_failed',
            ['name' => $storage['name'], 'error' => (string) $problem],
        );

        return $app->redirect('/admin/storages');
    }

    /** @return array{id: int, uuid: string, name: string, driver: string, settings: array<string, string>}|null */
    private function find(Request $request, App $app): ?array
    {
        $uuid = (string) $request->param('uuid');
        if ($uuid === '' || $uuid === 'new') {
            return null;
        }

        return $app->services->get(StorageService::class)->findByUuid($uuid) ?? throw HttpException::status(404);
    }
}
