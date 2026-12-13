# 07: Operations

## Install (target experience)

```bash
# Web server, PHP and database
sudo apt install apache2 php-fpm php-mysql php-curl php-mbstring php-intl php-xml \
                 mariadb-server git
# Virus scanning (v1, on by default)
sudo apt install clamav-daemon clamav-freshclam
sudo systemctl enable --now clamav-freshclam clamav-daemon

sudo a2enmod rewrite headers ssl proxy_fcgi setenvif && sudo a2enconf php*-fpm
cd /var/www && sudo git clone https://github.com/stokkeland/kneppetelt.git
# DocumentRoot /var/www/kneppetelt (or an Alias /files for a subdirectory install),
# AllowOverride All
sudo -u www-data php kneppetelt/bin/kneppetelt install
```

There is no Composer and no Node on the server, because `vendor/` comes with the repository.
`php-sodium` is built into Ubuntu's PHP. The QR codes are SVG, so `php-gd` is not needed.

The install docs will describe the ClamAV setup:
- `clamav-daemon` provides `clamd`, listening on `/var/run/clamav/clamd.ctl`.
  `clamav-freshclam` keeps the virus signatures up to date.
- `www-data` must be able to open the socket. The default socket mode allows this; the docs
  show how to check.
- Set `StreamMaxLength` in `/etc/clamav/clamd.conf` (for example `4000M`, the maximum) to
  match the scan size limit. Use `MaxFileSize` and `MaxScanSize` to match.
- clamd uses about 1–1.5 GB of RAM for signatures. Size the server with that in mind.
- `kneppetelt check` sends the EICAR test string to clamd to confirm scanning works.

`install` is interactive, and can also run non-interactively with flags. It:
1. checks the PHP version and extensions, PHP upload and post limits (about 16 MB is
   enough), that the storage path is writable and outside the web root, that `.htaccess`
   is enforced, and that clamd is reachable;
2. writes `config/local.php` with the DB settings, `base_url` (domain root or subdirectory)
   and a generated app key and pepper;
3. creates the DB schema by running all migrations;
4. creates the first admin account (local, with mandatory MFA enrollment at first login);
5. prints the cron line and the `.htaccess` self-test result.

## Upgrade

```bash
cd /var/www/kneppetelt
sudo -u www-data git pull
sudo -u www-data php bin/kneppetelt upgrade
```

`upgrade` does the following:
1. switches on maintenance mode (the web UI shows a maintenance page; links answer 503 with `Retry-After`);
2. checks that the committed `vendor/` matches `composer.lock` (no Composer needed; the
   check is a hash comparison);
3. runs pending migrations in order, each in a transaction where MariaDB allows it, and
   checks the checksum of each migration already applied;
4. clears caches and runs `check`;
5. switches maintenance mode off and writes an entry to the audit log and `CHANGELOG`.

Migrations only move forward. The docs ask admins to dump the database (`mariadb-dump`) before upgrading, and
`upgrade --backup` does that automatically.

## CLI

A single entry point, `bin/kneppetelt <command>`, with two kinds of commands:

| Kind | Examples | How it authenticates |
|------|----------|----------------------|
| **Local system commands**: need shell access as the web user | `install`, `upgrade`, `migrate`, `check`, `cron`, `audit:verify`, `space:reindex`, `user:create-breakglass`, `key:rotate` | Being on the server as `www-data` is the credential. Logged as actor `cli`. |
| **Admin and staff actions**: the same as the UI | `user:list/create/disable`, `group:add-member`, `space:create`, `share:create`, `upload-request:create`, `link:revoke`, `settings:set`, `module:enable` | **Personal API token** (`--token` or `KNEPPETELT_TOKEN`). These call the same service layer, or `/api` remotely with `--url`, so every action is authorized and audited as the real user. |

Every command supports `--json` output for scripting.

*As built (phase 6):* tokens are given with `--token` or `KNEPPETELT_TOKEN` and the
commands run on the server. The remote `--url` mode is not built yet. See
[docs/cli/](../cli/README.md).

## Cron / maintenance

One crontab line that is safe to run every minute. A lock file prevents two runs at once:

```cron
* * * * * www-data php /var/www/kneppetelt/bin/kneppetelt cron
```

`cron` runs registered tasks, each on its own schedule:

| Task | Default schedule |
|------|------------------|
| Send queued email | every minute |
| Expire links and requests, send "expiring soon" reminders | every 15 minutes |
| Purge expired sessions, MFA codes, abandoned upload chunks; erase encrypted tokens of ended links | hourly |
| Re-queue pending virus scans; check quotas and send 80% / 95% warnings | every 15 minutes / hourly |
| Purge soft-deleted items past retention | daily |
| Purge access events and audit rows past retention (default: audit 2 years, access 1 year) | daily |
| Daily digest of uploads received (per user preference) | daily 07:00 |
| Health check (storage reachable, mail provider OK, clamd up with fresh signatures, disk space) | hourly, emails admins on failure |

Tasks can also be run one at a time: `kneppetelt cron:run purge-sessions`.

## Logging

- `audit_log` in the DB records business events.
- The application log (errors and warnings) goes to `var/log/app.log` or syslog, as
  configured. It never contains tokens, passwords or file contents.
- Apache access logs should drop query strings. The tokens are in the path, so the docs show
  a `LogFormat` that masks `/s/*` and `/r/*` path segments.

## Backups (documented, not built)

- MariaDB: `mariadb-dump --single-transaction` (see [INSTALL.md](../../INSTALL.md), section 15).
- Local storage: any file-level backup of the storage root.
- Azure: blob soft-delete and versioning on the container.
- `config/local.php` holds the encryption key. **Without it, encrypted secrets cannot be
  recovered.** The docs will stress backing it up separately.

## Documentation to produce (in `docs/`)

- `install.md` (written: [INSTALL.md](../../INSTALL.md) at the repository root): Ubuntu 26.04 from scratch: full package list (including ClamAV), Apache
  vhost for a domain root or a subdirectory, TLS with the post-quantum settings, PHP limits
- `classification.md`: what standard and sensitive mean, and the rules they enforce
- `upgrade.md`
- `configuration.md`: every setting, its default and its layer
- `entra-id-setup.md`: app registration, redirect URI, client secret or certificate,
  token claims (`email`, `upn`, `groups`), group filtering,
  and how to set up domain provisioning rules, with screenshots or step lists
- `email-setup.md`: Resend and SendGrid domain verification, SPF, DKIM and DMARC
- `azure-blob-setup.md`: storage account, container, access keys or service principal
- `admin-guide.md`, `staff-guide.md`, `cli.md`. *As built:* the user guide is `docs/help/`
  (one page per topic, shown on the site under Help, by user level), and the command-line
  guide is `docs/cli/`.
- `architecture.md`, with the diagrams from this plan
- `security.md`
