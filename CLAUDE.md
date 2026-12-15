# CLAUDE.md

Guidance for Claude Code (and other contributors) working in this repository.

## Project

Kneppetelt is a self-hosted file sharing and receiving web application for small
businesses: PHP 8.4+, MariaDB, Apache httpd, server-rendered pages. The full design is in
[docs/design.md](docs/design.md), which also records the decisions that still guide the
code (the original planning documents are in the git history). Read the relevant section
before building a feature, and follow it unless the owner agrees to a change. Record new
lasting decisions there too.

Version 1.0.0 is the first release; [CHANGELOG.md](CHANGELOG.md) lists what it contains. Real
servers run this code, so changes need safe migrations and upgrade notes.

## Git workflow (owner's standing instructions)

- Work on a feature branch (`feature/<topic>`, `planning/<topic>`, `fix/<topic>`), never
  directly on `main`.
- Commit and push your changes as you go.
- **Do not create a pull request unless the owner asks for one.**
- Add an entry to `CHANGELOG.md` under "Unreleased" for every user-visible change, and note
  anything operators must do by hand under an "Upgrading" heading.

### Releases

The owner creates the release branch, tag (`vX.Y.Z`) and GitHub release. To prepare one, when
asked, in a pull request:
1. Set `Kneppetelt\Core\Version::NUMBER`, following semantic versioning.
2. In `CHANGELOG.md`, move "Unreleased" to `## [X.Y.Z] - YYYY-MM-DD`, leave an empty
   "Unreleased" above it, and update the links at the bottom. `VersionTest` checks both.
3. Run all tests and linters, and try a fresh install and an upgrade.

## Hard rules

1. **The repository root is the Apache web root.** Only `index.php`, `assets/` and
   `themes/` may be web-reachable.
   - Every other top-level folder has a `.htaccess` containing `Require all denied`.
   - **A new top-level folder must get one too**, and must be added to
     `SystemCheck::PROTECTED_DIRS`.
   - New sensitive root-level files must be added to `SystemCheck::SENSITIVE_PATHS`.
2. **No build step and no server-side tooling.** There is no npm and no bundler. Composer
   is used only by developers.
   - Production libraries are committed in `vendor/`, so upgrades are `git pull` +
     `php bin/kneppetelt upgrade`.
   - After changing `composer.json`, run `composer install --no-dev` and commit `vendor/`
     and `composer.lock` together.
   - Front-end libraries (such as jQuery) are committed in `assets/vendor/`.
3. **MariaDB only.** Use prepared statements through `Kneppetelt\Core\Database`. Never
   build SQL by joining strings with values.
4. **Migrations only move forward.** Add a new `migrations/NNNN_name.sql` (or `.php`)
   file. Never edit a migration that has been merged: its checksum is stored, and
   `upgrade` refuses to run if it changes. Keep each migration small, because MariaDB
   commits DDL immediately.
5. **Generate every URL through `Url`** (`$h->url()`, `$h->asset()` in templates). The
   app must work at a domain root and in a subdirectory, so never hard-code a leading `/`.
6. **Escape all output** in templates with `$h->e()`, or use `$h->t()` for UI text. The CSP
   forbids inline scripts and inline styles, so never use `<script>…</script>` bodies,
   `on*=` attributes or `style=""` attributes.
7. **All UI text goes through `lang/en.php`** (English only for now). Use `$h->t()` in HTML and
   `$h->text()` only in plain-text email templates. `tests/Unit/LangTest.php` fails on missing
   keys. The exception is the help pages: Markdown files in `docs/help/` (see its README),
   shown under `/help` by user level. Keep them in step with the UI when labels or
   behaviour change.
8. **Times are UTC everywhere** (PHP, database sessions, stored values). Print dates in
   templates only with `$h->datetime()`, which shows them in the viewer's zone. Never format a
   date for display with `date()` or `substr()`.
9. **Cryptography** follows [docs/design.md](docs/design.md#security-and-cryptography):
   - Use only libsodium, `random_bytes`, `password_hash` (Argon2id) and SHA-256/SHA3-256.
     Never write your own crypto.
   - Never log tokens, passwords or file contents.
10. **Web, API and CLI share one service layer**, which does authorization and audit
   logging. Controllers and commands stay thin.
   - Services are wired in `src/services.php` and fetched with `$app->services->get(Foo::class)`.
   - A rule that refuses an action throws `UserError('lang.key')`. Controllers turn it into a
     flash message, and the CLI prints it.
   - **Write audit records after the change commits, never inside a transaction.** `AuditLog`
     refuses, because writing mid-transaction could fork the hash chain.
   - Every state change gets an audit record. Never put passwords, tokens or codes in its details.
11. **Every file permission check goes through `Kneppetelt\Files\Policy`**; never test roles
    inline. Every file operation goes through `FileService` (rules, storage and audit together).
12. **No byte reaches a browser before its virus scan** (`Item::isReleased()`), and downloads
    are always attachments with a sandbox CSP. Never expose storage paths or Azure URLs.
13. Copyright: J.T. Stokkeland, AGPL-3.0. The footer must keep the source link, because
    the AGPL requires offering the source to network users.

## Layout

| Path | Purpose | Web access |
|------|---------|------------|
| `index.php` | Front controller, the only PHP entry point | yes |
| `assets/`, `themes/` | CSS, JS, images; themes (`theme.css` + `manifest.json`) | yes (static only) |
| `src/` | Application code, namespace `Kneppetelt\` (PSR-4) | denied |
| `src/Core/` | Kernel: config, DB, router, view, URLs, migrations | denied |
| `src/Web/` | `routes.php` and page controllers | denied |
| `src/Cli/` | `bin/kneppetelt` commands (`group:action` names map to one command class); `Acting` resolves `--token` | denied |
| `src/Auth/`, `src/Users/`, `src/Audit/`, `src/Mail/` | Sign-in and MFA, users, audit log, email | denied |
| `src/Auth/Sso/` | Entra ID (OIDC + PKCE) client, providers and provisioning rules, SSO sign-in | denied |
| `src/Admin/`, `src/Modules/`, `src/Cron/` | Settings registry, module switches, scheduled tasks | denied |
| `src/Storage/` | Storage drivers (local, Azure Blob), keys and names | denied |
| `src/Files/` | Spaces, items, `Policy` (all access decisions), file operations, uploads | denied |
| `src/Help/` | Help pages from `docs/help/`: audience filtering and a safe Markdown renderer | denied |
| `src/Groups/`, `src/Scanning/` | Groups and memberships; ClamAV client and scan service | denied |
| `src/Sharing/` | Share links (`LinkService`: all sharing rules), guests, guest lists, recipient lists | denied |
| `src/Receiving/` | Upload requests (`ReceivingService`: all receiving rules) | denied |
| `src/Web/FileResponse.php` | Every file download (Range, safe headers, completion tracking) | denied |
| `src/services.php` | Service wiring | denied |
| `templates/` | Plain-PHP views. `templates/custom/` (gitignored) overrides them | denied |
| `lang/` | UI text | denied |
| `migrations/` | Numbered schema migrations | denied |
| `config/` | `defaults.php` (committed), `local.php` (gitignored, secrets) | denied |
| `bin/kneppetelt` | CLI entry point | denied |
| `var/` | Logs, cache, temp files, maintenance flag, backups (gitignored) | denied |
| `vendor/` | Committed production libraries | denied |
| `tools/` | Developer-only Composer project for PHPUnit, PHPStan, PHPCS | denied |
| `tests/` | PHPUnit tests | denied |
| `.github/` | GitHub Actions workflow (CI) | denied |
| `docs/` | Documentation: `design.md` (design and decisions); `docs/help/` is the user guide shown under /help, `docs/cli/` the CLI guide | denied |

The source folder is `src/` rather than `app/`, because `/app/...` is the URL prefix for
corp pages and a real `app/` folder would collide with it in Apache.

## Installation guide

[INSTALL.md](INSTALL.md) is the operator's guide for Ubuntu. **Keep it in step with the
code.** When a change needs a new package, PHP setting, Apache directive, cron task or
manual upgrade step, update INSTALL.md (and the CHANGELOG) in the same branch.

## Commands

```bash
php bin/kneppetelt help                 # list commands
php bin/kneppetelt install              # first-time setup (config + database)
php bin/kneppetelt upgrade [--backup]   # after git pull
php bin/kneppetelt migrate [--status]
php bin/kneppetelt check [--skip-http]  # requirements, config, DB, web exposure test
php bin/kneppetelt maintenance on|off|status
php bin/kneppetelt version
```

Local development server (no Apache needed; `index.php` imitates the `.htaccess` rules):

```bash
KNEPPETELT_CONFIG=/path/to/test-local.php php -S localhost:8080 index.php
```

## Development tools

The dev tools live in a separate Composer project, so they never reach `vendor/` or a
server:

```bash
composer install -d tools
tools/vendor/bin/phpunit
tools/vendor/bin/phpstan analyse
tools/vendor/bin/phpcs
```

Database integration tests (`tests/Integration/`) run only when `KNEPPETELT_TEST_CONFIG` names a
config file for a **throwaway** MariaDB database that sets `'testing' => ['allow_reset' => true]`.
They drop every table before each test. Without that file they are skipped.

```bash
KNEPPETELT_TEST_CONFIG=/path/to/test-config.php tools/vendor/bin/phpunit
```

GitHub Actions ([ci.yml](.github/workflows/ci.yml)) runs all of this on PHP 8.4 and 8.5 for
every pull request, plus `composer audit`, a fresh install, and `tools/check-vendor.sh`
(`vendor/` must match `composer.lock`). `tools/composer.lock` is committed, so a new PHPStan
release cannot break CI by itself. Update the tools with `composer update -d tools`. If you
update Composer, change its version in `ci.yml` too.

Adding a production library: `composer require vendor/package --update-no-dev`. Then commit
`composer.json`, `composer.lock` and `vendor/` together. `composer.json` pins the platform to
PHP 8.4, so dependencies resolve for the servers even on an older dev PHP.

Coding standard: PSR-12, `declare(strict_types=1)`, `final` classes by default, and typed
properties and parameters. PHPStan runs at level 8.

Servers run PHP 8.4+. The owner's Windows dev machine has PHP 8.3 (WinGet), with the
extension DLLs present but no `php.ini` enabling them, and a local MariaDB with a dev/test
database. The owner gives its credentials when needed; never commit them. Keep code compatible
with PHP 8.3 syntax (no property hooks or asymmetric visibility), so the full test suite runs
locally. Composer is not installed globally: use a checksum-verified `composer.phar`.
