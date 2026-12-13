<?php

declare(strict_types=1);

namespace Kneppetelt\Web\Controllers\Admin;

use Kneppetelt\Auth\MfaService;
use Kneppetelt\Auth\Sso\ProviderService;
use Kneppetelt\Core\App;
use Kneppetelt\Core\HttpException;
use Kneppetelt\Core\Request;
use Kneppetelt\Core\Response;
use Kneppetelt\Core\UserError;
use Kneppetelt\Users\User;
use Kneppetelt\Users\UserRepository;
use Kneppetelt\Users\UserService;

/** Admin: list, create, edit, disable, unlock users; resend invites; reset MFA. */
final class UsersController
{
    private const PAGE_SIZE = 50;

    public function index(Request $request, App $app): Response
    {
        $app->requireAdmin($request);
        $filters = [
            'q' => $request->queryValue('q'),
            'type' => $request->queryValue('type'),
            'status' => $request->queryValue('status'),
        ];
        $page = max(1, (int) $request->queryValue('page'));
        $result = $app->services->get(UserRepository::class)->search($filters, self::PAGE_SIZE, ($page - 1) * self::PAGE_SIZE);

        return $app->render($request, 'admin/users/index', [
            'title' => $app->translator->get('admin.users.title'),
            'users' => $result['users'],
            'total' => $result['total'],
            'filters' => $filters,
            'page' => $page,
            'pages' => max(1, (int) ceil($result['total'] / self::PAGE_SIZE)),
        ]);
    }

    public function createForm(Request $request, App $app): Response
    {
        $app->requireAdmin($request);

        return $app->render($request, 'admin/users/create', [
            'title' => $app->translator->get('admin.users.new'),
            'values' => ['email' => '', 'display_name' => '', 'type' => 'staff'],
        ]);
    }

    public function create(Request $request, App $app): Response
    {
        $app->requireAdmin($request);
        $values = [
            'email' => trim($request->input('email')),
            'display_name' => trim($request->input('display_name')),
            'type' => $request->input('type'),
        ];

        try {
            $user = $app->services->get(UserService::class)
                ->create($values['email'], $values['display_name'], $values['type'], $app->actor($request));
        } catch (UserError $e) {
            return $app->render($request, 'admin/users/create', [
                'title' => $app->translator->get('admin.users.new'),
                'values' => $values,
                'error' => $e->key,
            ], 422);
        }

        $app->session($request)->flash('success', 'admin.users.created', ['email' => $user->email]);

        return $app->redirect('/admin/users/' . $user->uuid);
    }

    public function show(Request $request, App $app): Response
    {
        $app->requireAdmin($request);
        $user = $this->find($request, $app);
        $mfa = $app->services->get(MfaService::class);

        return $app->render($request, 'admin/users/show', [
            'title' => $user->name(),
            'user' => $user,
            'hasTotp' => $mfa->hasTotp($user),
            'recoveryLeft' => $mfa->recoveryCodesLeft($user),
            'identities' => $app->services->get(ProviderService::class)->identitiesOf($user->id),
        ]);
    }

    public function update(Request $request, App $app): Response
    {
        $app->requireAdmin($request);
        $user = $this->find($request, $app);

        try {
            $app->services->get(UserService::class)->update($user, $request->input('display_name'), $request->input('type'), $app->actor($request));
            $app->session($request)->flash('success', 'admin.users.saved');
        } catch (UserError $e) {
            $app->session($request)->flash('error', $e->key, $e->params);
        }

        return $app->redirect('/admin/users/' . $user->uuid);
    }

    /** Actions from the buttons on the user page. */
    public function action(Request $request, App $app): Response
    {
        $app->requireAdmin($request);
        $user = $this->find($request, $app);
        $service = $app->services->get(UserService::class);
        $actor = $app->actor($request);
        $session = $app->session($request);

        try {
            switch ((string) $request->param('action')) {
                case 'disable':
                    $service->setDisabled($user, true, $actor);
                    $session->flash('success', 'admin.users.disabled');
                    break;
                case 'enable':
                    $service->setDisabled($user, false, $actor);
                    $session->flash('success', 'admin.users.enabled');
                    break;
                case 'unlock':
                    $service->unlock($user, $actor);
                    $session->flash('success', 'admin.users.unlocked');
                    break;
                case 'resend-invite':
                    $service->sendInvite($user, $actor);
                    $session->flash('success', 'admin.users.invite_sent');
                    break;
                case 'reset-mfa':
                    $app->services->get(MfaService::class)->reset($user, $actor);
                    $session->flash('success', 'admin.users.mfa_reset');
                    break;
                case 'unlink':
                    $app->services->get(ProviderService::class)->unlink($user->id, (int) $request->input('identity'), $user->uuid, $actor);
                    $session->flash('success', 'admin.users.unlinked');
                    break;
                default:
                    throw HttpException::status(404);
            }
        } catch (UserError $e) {
            $session->flash('error', $e->key, $e->params);
        }

        return $app->redirect('/admin/users/' . $user->uuid);
    }

    private function find(Request $request, App $app): User
    {
        return $app->services->get(UserRepository::class)->findByUuid((string) $request->param('uuid'))
            ?? throw HttpException::status(404);
    }
}
