# 07: Operations

## Install (target experience)

```bash
sudo apt install apache2 php-fpm php-mysql php-curl php-mbstring php-intl php-xml \
                 php-gd mariadb-server        # (+ clamav-daemon optional)
sudo a2enmod rewrite headers ssl proxy_fcgi setenvif && sudo a2enconf php*-fpm
cd /var/www && sudo git clone https://github.com/stokkeland/kneppetelt.git
# point the vhost DocumentRoot at /var/www/kneppetelt, AllowOverride All
sudo -u www-data php kneppetelt/bin/kneppetelt install
```

`install` is interactive, and can also run non-interactively with flags. It:
1. checks the PHP version and extensions, that the storage path is writable and outside the
   web root, and that `.htaccess` is enforced;
2. writes `config/local.php` with the DB settings, base URL and a generated app key and pepper;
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
2. installs PHP dependencies if needed (see open questions);
3. runs pending migrations in order, each in a transaction where MariaDB allows it, and
   checks the checksum of each migration already applied;
4. clears caches and runs `check`;
5. switches maintenance mode off and writes an entry to the audit log and `CHANGELOG`.

Migrations only move forward. The docs ask admins to run `mysqldump` before upgrading, and
`upgrade --backup` does that automatically.

## CLI

A single entry point, `bin/kneppetelt <command>`, with two kinds of commands:

| Kind | Examples | How it authenticates |
|------|----------|----------------------|
| **Local system commands**: need shell access as the web user | `install`, `upgrade`, `migrate`, `check`, `cron`, `audit:verify`, `space:reindex`, `user:create-breakglass`, `key:rotate` | Being on the server as `www-data` is the credential. Logged as actor `cli`. |
| **Admin and staff actions**: the same as the UI | `user:list/create/disable`, `group:add-member`, `space:create`, `share:create`, `upload-request:create`, `link:revoke`, `settings:set`, `module:enable` | **Personal API token** (`--token` or `KNEPPETELT_TOKEN`). These call the same service layer, or `/api` remotely with `--url`, so every action is authorized and audited as the real user. |

Every command supports `--json` output for scripting.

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
| Purge expired sessions, MFA codes, abandoned upload chunks | hourly |
| Purge soft-deleted items past retention | daily |
| Purge access events and audit rows past retention (default: audit 2 years, access 1 year) | daily |
| Daily digest of uploads received (per user preference) | daily 07:00 |
| Health check (storage reachable, mail provider OK, disk space) | hourly, emails admins on failure |

Tasks can also be run one at a time: `kneppetelt cron:run purge-sessions`.

## Logging

- `audit_log` in the DB records business events.
- The application log (errors and warnings) goes to `var/log/app.log` or syslog, as
  configured. It never contains tokens, passwords or file contents.
- Apache access logs should drop query strings. The tokens are in the path, so the docs show
  a `LogFormat` that masks `/s/*` and `/r/*` path segments.

## Backups (documented, not built)

- MariaDB: `mysqldump --single-transaction`.
- Local storage: any file-level backup of the storage root.
- Azure: blob soft-delete and versioning on the container.
- `config/local.php` holds the encryption key. **Without it, encrypted secrets cannot be
  recovered.** The docs will stress backing it up separately.

## Documentation to produce (in `docs/`)

- `install.md`: Ubuntu 26.04 from scratch, with Apache vhost, TLS and the post-quantum settings
- `upgrade.md`
- `configuration.md`: every setting, its default and its layer
- `entra-id-setup.md`: app registration, redirect URI, client secret or certificate,
  token claims (`email`, `upn`), app roles and group filtering, with screenshots or
  step lists
- `email-setup.md`: Resend and SendGrid domain verification, SPF, DKIM and DMARC
- `azure-blob-setup.md`: storage account, container, access keys or service principal
- `admin-guide.md`, `staff-guide.md`, `cli.md`
- `architecture.md`, with the diagrams from this plan
- `security.md`
