<?php

declare(strict_types=1);

namespace Kneppetelt\Web\Controllers\Admin;

use Kneppetelt\Core\App;
use Kneppetelt\Core\HttpException;
use Kneppetelt\Core\Request;
use Kneppetelt\Core\Response;
use Kneppetelt\Core\UserError;
use Kneppetelt\Groups\GroupRepository;
use Kneppetelt\Groups\GroupService;
use Kneppetelt\Users\User;

/**
 * Groups. Admins use /admin/groups for everything; a group's managers use
 * /app/groups/{uuid} to manage its members.
 */
final class GroupsController
{
    public function index(Request $request, App $app): Response
    {
        $app->requireAdmin($request);

        return $app->render($request, 'admin/groups/index', [
            'title' => $app->translator->get('admin.groups.title'),
            'groups' => $app->services->get(GroupRepository::class)->all(),
        ]);
    }

    public function create(Request $request, App $app): Response
    {
        $app->requireAdmin($request);
        try {
            $group = $app->services->get(GroupService::class)->create($request->input('name'), $request->input('description'), $app->actor($request));
        } catch (UserError $e) {
            $app->session($request)->flash('error', $e->key, $e->params);

            return $app->redirect('/admin/groups');
        }

        return $app->redirect('/admin/groups/' . $group['uuid']);
    }

    /** The group page: admin view under /admin, manager view under /app. */
    public function show(Request $request, App $app): Response
    {
        $user = $app->requireUser($request);
        [$group, $asAdmin] = $this->find($request, $app, $user);
        $repo = $app->services->get(GroupRepository::class);

        return $app->render($request, 'admin/groups/show', [
            'title' => $group['name'],
            'group' => $group,
            'members' => $repo->members($group['id']),
            'spaces' => $repo->spaces($group['id']),
            'asAdmin' => $asAdmin,
            'base' => ($asAdmin ? '/admin/groups/' : '/app/groups/') . $group['uuid'],
            'roles' => GroupRepository::ROLES,
        ]);
    }

    /** update, delete (admins); member, remove (admins and the group's managers) */
    public function action(Request $request, App $app): Response
    {
        $user = $app->requireUser($request);
        [$group, $asAdmin] = $this->find($request, $app, $user);
        $service = $app->services->get(GroupService::class);
        $actor = $app->actor($request);
        $session = $app->session($request);
        $base = ($asAdmin ? '/admin/groups/' : '/app/groups/') . $group['uuid'];
        $action = (string) $request->param('action');

        if (in_array($action, ['update', 'delete'], true) && !$asAdmin) {
            throw HttpException::status(403);
        }

        try {
            switch ($action) {
                case 'update':
                    $service->update($group, $request->input('name'), $request->input('description'), $actor);
                    break;
                case 'delete':
                    $rules = $service->delete($group, $actor);
                    $session->flash('success', $rules === 0 ? 'admin.groups.deleted' : 'admin.groups.deleted_rules', ['count' => $rules]);

                    return $app->redirect('/admin/groups');
                case 'member':
                    $service->setMember($user, $group, $request->input('email'), $request->input('role'), $actor);
                    break;
                case 'remove':
                    $service->removeMember($user, $group, $request->input('user'), $actor);
                    break;
                default:
                    throw HttpException::status(404);
            }
            $session->flash('success', 'admin.groups.saved');
        } catch (UserError $e) {
            $session->flash('error', $e->key, $e->params);
        }

        return $app->redirect($base);
    }

    /** @return array{0: array{id: int, uuid: string, name: string, description: ?string}, 1: bool} */
    private function find(Request $request, App $app, User $user): array
    {
        $group = $app->services->get(GroupRepository::class)->findByUuid((string) $request->param('uuid')) ?? throw HttpException::status(404);
        $adminPath = str_starts_with((string) $app->url->routePath($request->path), '/admin/');
        if ($adminPath) {
            if (!$user->isAdmin()) {
                throw HttpException::status(403);
            }

            return [$group, true];
        }
        if (!$app->services->get(GroupService::class)->canManage($user, $group)) {
            throw HttpException::status(404);
        }

        return [$group, false];
    }
}
