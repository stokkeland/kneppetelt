<?php

declare(strict_types=1);

namespace Kneppetelt\Web\Controllers\Admin;

use Kneppetelt\Auth\Sso\ProviderService;
use Kneppetelt\Auth\Sso\SsoService;
use Kneppetelt\Core\App;
use Kneppetelt\Core\HttpException;
use Kneppetelt\Core\Request;
use Kneppetelt\Core\Response;
use Kneppetelt\Core\UserError;
use Kneppetelt\Groups\GroupRepository;

/**
 * Admin: single sign-on providers (Entra ID) and their provisioning rules.
 *
 * @phpstan-import-type Provider from ProviderService
 */
final class SsoController
{
    public function index(Request $request, App $app): Response
    {
        $app->requireAdmin($request);
        $service = $app->services->get(ProviderService::class);
        $allGroups = $app->services->get(GroupRepository::class)->all();
        $groups = [];
        foreach ($allGroups as $group) {
            $groups[$group['id']] = $group['name'];
        }
        $providers = [];
        foreach ($service->all() as $provider) {
            $providers[] = ['provider' => $provider, 'rules' => $service->rules($provider['id'])];
        }

        return $app->render($request, 'admin/sso/index', [
            'title' => $app->translator->get('admin.sso.title'),
            'providers' => $providers,
            'groupNames' => $groups,
            'groups' => $allGroups,
            'redirectUri' => $app->services->get(SsoService::class)->redirectUri(),
            'allowed' => SsoService::allowedProviders($app->settings->get('auth.corp.allowed_providers')),
        ]);
    }

    public function form(Request $request, App $app): Response
    {
        $app->requireAdmin($request);
        $provider = $this->find($request, $app);

        return $this->renderForm($request, $app, $provider, [
            'name' => $provider['name'] ?? 'Microsoft',
            'tenant_id' => $provider['settings']['tenant_id'] ?? '',
            'client_id' => $provider['settings']['client_id'] ?? '',
            'enabled' => $provider === null || $provider['enabled'],
        ]);
    }

    public function save(Request $request, App $app): Response
    {
        $app->requireAdmin($request);
        $provider = $this->find($request, $app);
        $in = [
            'name' => $request->input('name'),
            'tenant_id' => $request->input('tenant_id'),
            'client_id' => $request->input('client_id'),
            'client_secret' => $request->input('client_secret'),
            'enabled' => $request->input('enabled') === '1',
        ];
        try {
            $app->services->get(ProviderService::class)->save($provider, $in, $app->actor($request));
        } catch (UserError $e) {
            unset($in['client_secret']);

            return $this->renderForm($request, $app, $provider, $in, $e);
        }
        $app->session($request)->flash('success', 'admin.sso.saved');

        return $app->redirect('/admin/sso');
    }

    /** delete, rules (add one), rule-toggle, rule-delete */
    public function action(Request $request, App $app): Response
    {
        $app->requireAdmin($request);
        $service = $app->services->get(ProviderService::class);
        $provider = $this->find($request, $app) ?? throw HttpException::status(404);
        $actor = $app->actor($request);

        try {
            switch ((string) $request->param('action')) {
                case 'delete':
                    $service->delete($provider, $actor);
                    break;
                case 'rules':
                    $groups = [];
                    $posted = $request->post['groups'] ?? [];
                    foreach (is_array($posted) ? $posted : [] as $uuid => $role) {
                        if (is_string($uuid) && is_string($role)) {
                            $groups[$uuid] = $role;
                        }
                    }
                    $service->addRule(
                        $provider,
                        $request->input('domains'),
                        $request->input('group_id'),
                        $groups,
                        (int) ($request->input('priority') === '' ? 100 : $request->input('priority')),
                        $actor,
                    );
                    break;
                case 'rule-toggle':
                case 'rule-delete':
                    $rule = $service->findRule($request->input('rule'));
                    if ($rule === null || $rule['provider_id'] !== $provider['id']) {
                        throw HttpException::status(404);
                    }
                    if ($request->param('action') === 'rule-delete') {
                        $service->deleteRule($rule, $actor);
                    } else {
                        $service->setRuleEnabled($rule, !$rule['enabled'], $actor);
                    }
                    break;
                default:
                    throw HttpException::status(404);
            }
            $app->session($request)->flash('success', 'admin.sso.saved');
        } catch (UserError $e) {
            $app->session($request)->flash('error', $e->key, $e->params);
        }

        return $app->redirect('/admin/sso');
    }

    /**
     * @param Provider|null $provider
     * @param array{name: string, tenant_id: string, client_id: string, enabled: bool} $values
     */
    private function renderForm(Request $request, App $app, ?array $provider, array $values, ?UserError $error = null): Response
    {
        return $app->render($request, 'admin/sso/form', [
            'title' => $provider === null ? $app->translator->get('admin.sso.new') : $provider['name'],
            'provider' => $provider,
            'values' => $values,
            'redirectUri' => $app->services->get(SsoService::class)->redirectUri(),
            'error' => $error?->key,
            'errorParams' => $error === null ? [] : $error->params,
        ], $error === null ? 200 : 422);
    }

    /** @return Provider|null */
    private function find(Request $request, App $app): ?array
    {
        $uuid = (string) $request->param('uuid');
        if ($uuid === '' || $uuid === 'new') {
            return null;
        }

        return $app->services->get(ProviderService::class)->findByUuid($uuid) ?? throw HttpException::status(404);
    }
}
