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
 * @phpstan-import-type Rule from ProviderService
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
            'credential' => $provider['settings']['credential'] ?? 'certificate',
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
            'credential' => $request->input('credential') === 'secret' ? 'secret' : 'certificate',
            'enabled' => $request->input('enabled') === '1',
        ];
        try {
            $saved = $app->services->get(ProviderService::class)->save($provider, $in, $app->actor($request));
        } catch (UserError $e) {
            unset($in['client_secret']);

            return $this->renderForm($request, $app, $provider, $in, $e);
        }
        $app->session($request)->flash('success', 'admin.sso.saved');

        // With a certificate, the next step is to download it for Entra: stay on the provider's page.
        return $app->redirect($saved['settings']['credential'] === 'certificate' ? '/admin/sso/' . $saved['uuid'] : '/admin/sso');
    }

    /** GET /admin/sso/{uuid}/certificate/{which}: the public certificate (current or next), to upload to Entra. */
    public function certificate(Request $request, App $app): Response
    {
        $app->requireAdmin($request);
        $provider = $this->find($request, $app) ?? throw HttpException::status(404);
        $cert = $request->param('which') === 'next' ? $provider['settings']['next_cert'] : $provider['settings']['cert'];
        if ($cert === null) {
            throw HttpException::status(404);
        }
        $name = 'kneppetelt-' . preg_replace('/[^a-z0-9]+/', '-', strtolower($provider['name'])) . '-' . substr($cert['expires'], 0, 10) . '.cer';

        // Only the public certificate: the private key never leaves the server.
        return new Response($cert['pem'], 200, [
            'Content-Type' => 'application/pkix-cert',
            'Content-Disposition' => 'attachment; filename="' . $name . '"',
            'Cache-Control' => 'no-store',
        ]);
    }

    /** GET /admin/sso/{uuid}/rules/{rule}: edit an automatic-account rule. */
    public function ruleForm(Request $request, App $app): Response
    {
        $app->requireAdmin($request);
        [$provider, $rule] = $this->findRule($request, $app);
        $roles = array_column($rule['default_groups'], 'role', 'group_id');
        $groups = [];
        foreach ($app->services->get(GroupRepository::class)->all() as $group) {
            $groups[$group['uuid']] = $roles[$group['id']] ?? '';
        }

        return $this->renderRule($request, $app, $provider, $rule, [
            'domains' => implode(', ', $rule['domains']),
            'group_id' => $rule['group_id'] ?? '',
            'priority' => (string) $rule['priority'],
            'groups' => $groups,
        ]);
    }

    public function saveRule(Request $request, App $app): Response
    {
        $app->requireAdmin($request);
        [$provider, $rule] = $this->findRule($request, $app);
        $in = $this->ruleInput($request);
        try {
            $app->services->get(ProviderService::class)
                ->updateRule($rule, $in['domains'], $in['group_id'], $in['groups'], (int) $in['priority'], $app->actor($request));
        } catch (UserError $e) {
            return $this->renderRule($request, $app, $provider, $rule, $in, $e);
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
                case 'certificate-new':
                    $service->newCertificate($provider, 'Kneppetelt ' . $provider['name'], $actor);
                    $app->session($request)->flash('success', 'admin.sso.certificate_created');

                    return $app->redirect('/admin/sso/' . $provider['uuid']);
                case 'certificate-activate':
                    $service->activateNextCertificate($provider, $actor);
                    $app->session($request)->flash('success', 'admin.sso.certificate_activated');

                    return $app->redirect('/admin/sso/' . $provider['uuid']);
                case 'certificate-discard':
                    $service->discardNextCertificate($provider, $actor);

                    return $app->redirect('/admin/sso/' . $provider['uuid']);
                case 'rules':
                    $in = $this->ruleInput($request);
                    $service->addRule($provider, $in['domains'], $in['group_id'], $in['groups'], (int) $in['priority'], $actor);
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

    /** @return array{domains: string, group_id: string, priority: string, groups: array<string, string>} */
    private function ruleInput(Request $request): array
    {
        $groups = [];
        $posted = $request->post['groups'] ?? [];
        foreach (is_array($posted) ? $posted : [] as $uuid => $role) {
            if (is_string($uuid) && is_string($role)) {
                $groups[$uuid] = $role;
            }
        }

        return [
            'domains' => $request->input('domains'),
            'group_id' => $request->input('group_id'),
            'priority' => $request->input('priority') === '' ? '100' : $request->input('priority'),
            'groups' => $groups,
        ];
    }

    /** @return array{0: Provider, 1: Rule} */
    private function findRule(Request $request, App $app): array
    {
        $provider = $this->find($request, $app) ?? throw HttpException::status(404);
        $rule = $app->services->get(ProviderService::class)->findRule((string) $request->param('rule'));
        if ($rule === null || $rule['provider_id'] !== $provider['id']) {
            throw HttpException::status(404);
        }

        return [$provider, $rule];
    }

    /**
     * @param Provider $provider
     * @param Rule $rule
     * @param array{domains: string, group_id: string, priority: string, groups: array<string, string>} $values
     */
    private function renderRule(Request $request, App $app, array $provider, array $rule, array $values, ?UserError $error = null): Response
    {
        return $app->render($request, 'admin/sso/rule', [
            'title' => $app->translator->get('admin.sso.edit_rule'),
            'provider' => $provider,
            'rule' => $rule,
            'values' => $values,
            'groups' => $app->services->get(GroupRepository::class)->all(),
            'error' => $error?->key,
            'errorParams' => $error === null ? [] : $error->params,
        ], $error === null ? 200 : 422);
    }

    /**
     * @param Provider|null $provider
     * @param array{name: string, tenant_id: string, client_id: string, enabled: bool, credential: string} $values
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
