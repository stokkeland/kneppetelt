<?php

declare(strict_types=1);

namespace Kneppetelt\Web\Controllers\Admin;

use Kneppetelt\Admin\SettingsRegistry;
use Kneppetelt\Audit\AuditLog;
use Kneppetelt\Core\App;
use Kneppetelt\Core\Request;
use Kneppetelt\Core\Response;
use Kneppetelt\Core\Version;
use Kneppetelt\Cron\Scheduler;
use Kneppetelt\Mail\Mailer;
use Kneppetelt\Modules\ModuleRegistry;
use Kneppetelt\Users\UserRepository;

/** Admin: overview, settings, modules, audit log, email. */
final class AdminController
{
    private const AUDIT_PAGE_SIZE = 50;

    public function dashboard(Request $request, App $app): Response
    {
        $app->requireAdmin($request);
        $db = $app->db ?? throw new \LogicException('No database.');

        return $app->render($request, 'admin/dashboard', [
            'title' => $app->translator->get('admin.title'),
            'counts' => $app->services->get(UserRepository::class)->countByType(),
            'mailPending' => (int) $db->fetchValue("SELECT COUNT(*) FROM mail_queue WHERE status = 'pending'"),
            'mailFailed' => (int) $db->fetchValue(
                "SELECT COUNT(*) FROM mail_queue WHERE status = 'failed' AND updated_at > UTC_TIMESTAMP() - INTERVAL 7 DAY",
            ),
            'mailDriver' => (string) $app->settings->get('mail.driver', 'log'),
            'cron' => $app->services->get(Scheduler::class)->state(),
            'version' => Version::NUMBER,
        ]);
    }

    // --- Settings -------------------------------------------------------------

    public function settings(Request $request, App $app): Response
    {
        $app->requireAdmin($request);
        $registry = $app->services->get(SettingsRegistry::class);

        $values = [];
        foreach ($registry->groups() as $settings) {
            foreach (array_keys($settings) as $key) {
                $values[$key] = $registry->displayValue($key);
            }
        }

        return $app->render($request, 'admin/settings', [
            'title' => $app->translator->get('admin.settings.title'),
            'groups' => $registry->groups(),
            'values' => $values,
        ]);
    }

    public function saveSettings(Request $request, App $app): Response
    {
        $app->requireAdmin($request);
        $registry = $app->services->get(SettingsRegistry::class);
        $actor = $app->actor($request);
        $group = $request->input('group');
        $groups = $registry->groups();
        $session = $app->session($request);

        if (!isset($groups[$group])) {
            return $app->redirect('/admin/settings');
        }

        $errors = 0;
        foreach ($groups[$group] as $key => $definition) {
            $field = str_replace('.', '__', $key);
            $raw = match ($definition['type']) {
                'bool' => isset($request->post[$field]),
                'multi' => (array) ($request->post[$field] ?? []),
                default => $request->post[$field] ?? '',
            };
            $error = $registry->update($key, $raw, $actor);
            if ($error !== null) {
                $errors++;
                $session->flash('error', $error, ['setting' => $app->translator->get('setting.' . $key)]);
            }
        }
        if ($errors === 0) {
            $session->flash('success', 'admin.settings.saved');
        }

        return $app->redirect('/admin/settings');
    }

    // --- Modules --------------------------------------------------------------

    public function modules(Request $request, App $app): Response
    {
        $app->requireAdmin($request);
        $registry = $app->services->get(ModuleRegistry::class);

        $modules = [];
        foreach (ModuleRegistry::MODULES as $id => $module) {
            $modules[] = $module + [
                'id' => $id,
                'enabled' => $registry->isEnabled($id),
                'hardDisabled' => $registry->isHardDisabled($id),
            ];
        }

        return $app->render($request, 'admin/modules', ['title' => $app->translator->get('admin.modules.title'), 'modules' => $modules]);
    }

    public function toggleModule(Request $request, App $app): Response
    {
        $app->requireAdmin($request);
        $error = $app->services->get(ModuleRegistry::class)->setEnabled(
            (string) $request->param('id'),
            $request->input('enabled') === '1',
            $app->actor($request),
            (string) $app->settings->get('mail.driver', 'log'),
        );
        $app->session($request)->flash($error === null ? 'success' : 'error', $error ?? 'admin.modules.saved');

        return $app->redirect('/admin/modules');
    }

    // --- Audit log ------------------------------------------------------------

    public function audit(Request $request, App $app): Response
    {
        $app->requireAdmin($request);
        $filters = $this->auditFilters($request);
        $page = max(1, (int) $request->queryValue('page'));
        $result = $app->services->get(AuditLog::class)->search($filters, self::AUDIT_PAGE_SIZE, ($page - 1) * self::AUDIT_PAGE_SIZE);

        return $app->render($request, 'admin/audit', [
            'title' => $app->translator->get('admin.audit.title'),
            'rows' => $result['rows'],
            'total' => $result['total'],
            'filters' => $filters,
            'page' => $page,
            'pages' => max(1, (int) ceil($result['total'] / self::AUDIT_PAGE_SIZE)),
            'verify' => $app->session($request)->get('audit_verify'),
        ]);
    }

    public function auditExport(Request $request, App $app): Response
    {
        $app->requireAdmin($request);
        $filters = $this->auditFilters($request);
        $audit = $app->services->get(AuditLog::class);
        $audit->record($app->actor($request), 'audit.export', null, null, ['filters' => array_filter($filters)]);

        $out = fopen('php://temp', 'w+');
        if ($out === false) {
            throw new \RuntimeException('Cannot create export buffer.');
        }
        $first = true;
        foreach ($audit->export($filters) as $row) {
            if ($first) {
                fputcsv($out, array_keys($row), ',', '"', '');
                $first = false;
            }
            fputcsv($out, array_map(static fn ($v): string => self::csvSafe((string) $v), $row), ',', '"', '');
        }
        rewind($out);
        $csv = (string) stream_get_contents($out);
        fclose($out);

        return new Response($csv, 200, [
            'Content-Type' => 'text/csv; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="audit-' . gmdate('Ymd-His') . '.csv"',
        ]);
    }

    public function auditVerify(Request $request, App $app): Response
    {
        $app->requireAdmin($request);
        $audit = $app->services->get(AuditLog::class);
        $result = $audit->verify();
        $audit->record($app->actor($request), 'audit.verify', null, null, $result);
        $app->session($request)->set('audit_verify', $result + ['at' => gmdate('Y-m-d H:i:s')]);

        return $app->redirect('/admin/audit');
    }

    // --- Email ----------------------------------------------------------------

    public function mail(Request $request, App $app): Response
    {
        $app->requireAdmin($request);
        $db = $app->db ?? throw new \LogicException('No database.');

        return $app->render($request, 'admin/mail', [
            'title' => $app->translator->get('admin.mail.title'),
            'rows' => $db->fetchAll(
                'SELECT id, to_email, template, subject, status, attempts, last_error, provider, created_at, sent_at
                 FROM mail_queue ORDER BY id DESC LIMIT 100',
            ),
            'driver' => (string) $app->settings->get('mail.driver', 'log'),
            'from' => (string) $app->settings->get('mail.from_email', ''),
        ]);
    }

    public function mailTest(Request $request, App $app): Response
    {
        $admin = $app->requireAdmin($request);
        $sent = $app->services->get(Mailer::class)->sendNow($admin->email, $admin->displayName, 'test', [
            'driver' => (string) $app->settings->get('mail.driver', 'log'),
        ]);
        $app->services->get(AuditLog::class)->record($app->actor($request), 'mail.test', null, null, ['sent' => $sent]);
        $app->session($request)->flash($sent ? 'success' : 'error', $sent ? 'admin.mail.test_sent' : 'admin.mail.test_failed');

        return $app->redirect('/admin/mail');
    }

    /** @return array{action: string, actor: string, subject: string, from: string, to: string} */
    private function auditFilters(Request $request): array
    {
        $date = static fn (string $v): string => preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) === 1 ? $v : '';

        return [
            'action' => mb_substr($request->queryValue('action'), 0, 100),
            'actor' => mb_substr($request->queryValue('actor'), 0, 254),
            'subject' => mb_substr($request->queryValue('subject'), 0, 64),
            'from' => $date($request->queryValue('from')),
            'to' => $date($request->queryValue('to')),
        ];
    }

    /** Stops spreadsheet apps from running a cell as a formula (CSV injection). */
    private static function csvSafe(string $value): string
    {
        return $value !== '' && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true) ? "'" . $value : $value;
    }
}
