<?php

declare(strict_types=1);

namespace Kneppetelt\Cli;

/**
 * Explanations of the file-only configuration keys (config/defaults.php,
 * overridden in config/local.php), for `config:list` and `config:doc`.
 *
 * Runtime settings (changed in the admin UI or with settings:set) are
 * explained by their lang texts instead; see SettingsRegistry.
 */
final class ConfigReference
{
    /** Keys whose values are never printed, only whether they are set. */
    public const SECRETS = ['app.key', 'app.pepper', 'db.password', 'mail.resend_api_key', 'mail.sendgrid_api_key'];

    /** @var array<string, array{0: string, 1?: string}> key => [explanation, where to read more] */
    public const KEYS = [
        'app.base_url' => [
            'The full public address of the site, including any subdirectory, without a trailing slash. '
            . 'Used for links in emails, the sign-in redirect for Microsoft, cookies and the web exposure test.',
            'INSTALL.md section 10 (installer) and 19 (subdirectory)',
        ],
        'app.debug' => [
            'Shows error details in the browser. Never turn this on for a public server: errors can reveal paths and settings.',
        ],
        'app.key' => [
            'Encryption key for secrets stored in the database (API keys, storage keys, authenticator secrets, link copies). '
            . 'Written by the installer. Back it up away from the server: without it those secrets cannot be read. '
            . 'Never change it on a running system.',
            'INSTALL.md section 10 and 15 (backups)',
        ],
        'app.pepper' => [
            'Key for the keyed hashes used to look up tokens, sessions and codes. Written by the installer. '
            . 'Changing it signs everyone out and breaks every link and API token.',
            'INSTALL.md section 10',
        ],
        'app.locale' => ['Language of the interface. Only "en" exists for now.'],
        'db.host' => ['MariaDB server name or address.', 'INSTALL.md section 5'],
        'db.port' => ['MariaDB port.', 'INSTALL.md section 5'],
        'db.socket' => [
            'Path of the MariaDB socket, for example /run/mysqld/mysqld.sock. When set, it is used instead of host and port.',
            'INSTALL.md section 5',
        ],
        'db.name' => ['Database name.', 'INSTALL.md section 5'],
        'db.user' => ['Database user.', 'INSTALL.md section 5'],
        'db.password' => ['Database password.', 'INSTALL.md section 5'],
        'log.driver' => [
            '"file" writes JSON lines to var/log/app.log; "syslog" sends them to the system log (journald or rsyslog). '
            . 'This is the application log of errors and warnings, not the audit log.',
            'INSTALL.md section 14',
        ],
        'log.level' => ['Least serious messages written: debug, info, warning or error.', 'INSTALL.md section 14'],
        'modules.disabled' => [
            'Modules switched off for good, such as ["mail.resend", "feature.receiving"]. Administrators cannot turn them on. '
            . 'See `bin/kneppetelt module:list` for the module names.',
        ],
        'spaces.default_quota_bytes' => ['Quota suggested for a new space, in bytes.'],
        'spaces.quota_warning_percents' => ['How full a space is when its managers and the admins are warned by email.'],
        'spaces.pickup_settle_seconds' => [
            'Re-reading a space (and "Pick up new files") leaves alone files changed within this many seconds, because an upload '
            . 'in progress, for example over SFTP, keeps touching its file. Raise it if your transfers pause for longer.',
            'docs/sftp-setup.md',
        ],
        'scan.socket' => [
            'How to reach ClamAV (clamd): "unix:///var/run/clamav/clamd.ctl" on Ubuntu, or "tcp://127.0.0.1:3310".',
            'INSTALL.md section 6',
        ],
        'scan.max_bytes' => [
            'Largest file sent to the virus scanner. clamd cannot scan more than about 4 GB. '
            . 'Larger files are marked "not scanned" in standard spaces and refused in sensitive ones. '
            . 'clamd\'s StreamMaxLength must be at least this big.',
            'INSTALL.md section 6',
        ],
        'scan.sync_max_bytes' => [
            'Uploads up to this size are scanned before the upload finishes. Larger ones are scanned by cron, '
            . 'and cannot be downloaded until then.',
        ],
        'scan.timeout_seconds' => ['How long to wait for clamd to scan one file.'],
        'uploads.max_file_bytes' => [
            'Largest file anyone may upload, in bytes. Upload requests can set a smaller limit.',
            'INSTALL.md section 4 (PHP limits)',
        ],
        'uploads.chunk_bytes' => [
            'Size of each upload part sent by the browser. Apache\'s LimitRequestBody and PHP\'s post_max_size '
            . 'and upload_max_filesize must allow it.',
            'INSTALL.md sections 4 and 8',
        ],
        'source.repository_url' => [
            'Link to the source code in the footer. The AGPL-3.0 licence asks that users can get the source; '
            . 'point it at your own fork if you changed the code.',
        ],
    ];
}
