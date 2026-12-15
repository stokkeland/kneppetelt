# System commands

These commands are for whoever runs the server. Shell access as the web server user is
the credential, and they never take a token. Installation is described step by step in
[INSTALL.md](../../INSTALL.md).

## install

First-time setup:
1. checks PHP requirements
2. asks for the site address and database
3. writes `config/local.php` with new encryption keys
4. creates the tables and the first administrator
5. runs `check`

```bash
php bin/kneppetelt install
php bin/kneppetelt install --base-url=https://files.example.com --db-name=kneppetelt --db-user=kneppetelt \
    --admin-email=it@example.com --admin-name="IT Admin"
```

Prefer to type the database password at the prompt: values given as options end up in shell
history.

`--force` overwrites an existing `config/local.php` with **new keys**. Everything encrypted
with the old keys becomes unreadable: API keys, storage keys and authenticator secrets.
Use it only on a fresh install.

## version

```bash
php bin/kneppetelt version [--json]
```

Shows which release is installed. `check` and the admin **Overview** page show it too.
Visitors never see it.

## upgrade

Run after `git pull`:

```bash
git pull
php bin/kneppetelt upgrade --backup
```

The upgrade:
1. turns maintenance mode on
2. with `--backup`, dumps the database to `var/backups/`
3. checks the bundled libraries
4. applies new migrations
5. clears caches
6. turns maintenance mode off
7. runs `check`

If a step fails, maintenance mode stays on, so you can fix the problem first.

## migrate

```bash
php bin/kneppetelt migrate --status    # applied and pending migrations
php bin/kneppetelt migrate             # apply pending ones (upgrade does this)
```

Migrations only move forward. Each applied migration's checksum is stored, and the tool
refuses to continue if a migration file was changed after it was applied.

## check

```bash
php bin/kneppetelt check
php bin/kneppetelt check --skip-http      # when the server cannot reach its own address
php bin/kneppetelt check --json
```

Checks:
- PHP and its extensions, folder permissions and the configuration
- the database connection, and the clock against MariaDB (time zones, NTP)
- migrations, email, cron, administrators, the virus scanner and each storage
- that Entra ID can be reached (when single sign-on is set up)
- that break-glass accounts exist (when passwords are off for staff)
- the audit-log chain
- that private paths such as `/config/local.php` and `/.git/HEAD` cannot be downloaded

The exit code is `1` if anything failed, so `check` is suitable for monitoring.

## config

The file configuration: settings that only `config/local.php` can set, over the defaults
in `config/defaults.php`. These are the database login, `app.base_url`, the encryption
keys, logging, ClamAV, upload limits and `modules.disabled`.

```bash
php bin/kneppetelt config:list [--json]
php bin/kneppetelt config:doc scan.socket [--json]
```

```
L  db.password                    (set, hidden)
D  log.driver                     'file'
L  scan.socket                    'tcp://127.0.0.1:3310'
D  uploads.max_file_bytes         10737418240 (10 GB)
```

- **Markers:** **L** means the value comes from `config/local.php`; **D** means the
  default. Secrets (`app.key`, `app.pepper`, `db.password`) show only whether they are set.
- **`config:doc`** explains a key, shows its current and default values, points to the
  INSTALL.md section, and prints the line to put in `config/local.php`.
- **Typos:** `config:list` warns about unknown keys in `config/local.php`, which are usually
  typos and have no effect.
- **Runtime settings:** the settings admins change are listed by `settings:list` instead.
- **Server only:** the command refuses a `--token`, because the file holds the database
  login and keys.

Changes to `config/local.php` apply to the next page and the next command. No restart is
needed.

## maintenance

```bash
php bin/kneppetelt maintenance on|off|status
```

While it is on, every page answers 503 with a notice. `upgrade` switches it for you.

## cron

One crontab line runs every scheduled task when it is due:

```cron
* * * * * www-data php /var/www/kneppetelt/bin/kneppetelt cron
```

```bash
php bin/kneppetelt cron:list             # tasks, schedules, last results
php bin/kneppetelt cron:run links.expire # run one task now
```

| Task | Every | Does |
|------|-------|------|
| `mail.send` | 1 min | Sends queued email, with retries |
| `scan.pending` | 1 min | Virus-scans files that are waiting (for example after clamd was down) |
| `requests.notify` | 5 min | Tells requesters that files arrived |
| `links.expire`, `requests.expire` | 15 min | Ends expired links and requests, and erases their stored link copies |
| `sessions.purge`, `auth.purge` | 60 min | Removes old sessions, sign-in codes and rate-limit records |
| `uploads.cleanup` | 60 min | Removes abandoned upload parts |
| `quota.warn` | 60 min | Emails managers when a space passes 80% or 95% of its quota |
| `items.expire` | 60 min | Moves files past their expiry date to the trash; their links end |
| `items.expiry_warn` | daily | Emails uploaders (or the space's managers) about files expiring soon |
| `inbox.cleanup` | weekly | Moves empty inbox folders to the trash (setting `items.empty_inbox_folder_days`) |
| `mail.purge`, `audit.purge`, `links.purge`, `tokens.purge`, `trash.purge` | daily | Removes old mail, audit records, link activity, old API tokens and trash, as set under Retention |

A lock file keeps two runs from overlapping.

## audit

```bash
php bin/kneppetelt audit:verify          # exit code 1 if the hash chain is broken
php bin/kneppetelt audit:tail --limit=50 --action=auth.
```

## mail

```bash
php bin/kneppetelt mail:test --to=you@example.com   # send a test with the current settings
php bin/kneppetelt mail:send                         # send the queue now
```
