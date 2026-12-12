# CLAUDE.md

Guidance for Claude Code (and other contributors) working in this repository.

## Project

Kneppetelt is a self-hosted file sharing and receiving web application for small
businesses: PHP 8.4+, MariaDB, Apache httpd, server-rendered pages. The full design is in
[docs/plan/](docs/plan/README.md). Decisions are recorded in
[docs/plan/09-open-questions.md](docs/plan/09-open-questions.md). Read the relevant plan
document before building a feature, and follow it unless the owner agrees to a change.

Current status: **phase 0 (project skeleton)** of the [roadmap](docs/plan/08-roadmap.md).

## Git workflow (owner's standing instructions)

- Work on a feature branch (`feature/<topic>`, `planning/<topic>`, `fix/<topic>`), never
  directly on `main`.
- Commit and push your changes as you go.
- **Do not create a pull request unless the owner asks for one.**
- Add an entry to `CHANGELOG.md` under "Unreleased" for every user-visible change.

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
7. **All UI text goes through `lang/en.php`** (English only for now).
8. **Cryptography** follows [docs/plan/06-security.md](docs/plan/06-security.md):
   - Use only libsodium, `random_bytes`, `password_hash` (Argon2id) and SHA-256/SHA3-256.
     Never write your own crypto.
   - Never log tokens, passwords or file contents.
9. **Web, API and CLI share one service layer**, which does authorization and audit
   logging. Controllers and commands stay thin.
10. Copyright: J.T. Stokkeland, AGPL-3.0. The footer must keep the source link, because
    the AGPL requires offering the source to network users.

## Layout

| Path | Purpose | Web access |
|------|---------|------------|
| `index.php` | Front controller, the only PHP entry point | yes |
| `assets/`, `themes/` | CSS, JS, images; themes (`theme.css` + `manifest.json`) | yes (static only) |
| `src/` | Application code, namespace `Kneppetelt\` (PSR-4) | denied |
| `src/Core/` | Kernel: config, DB, router, view, URLs, migrations | denied |
| `src/Web/` | `routes.php` and page controllers | denied |
| `src/Cli/` | `bin/kneppetelt` commands | denied |
| `templates/` | Plain-PHP views. `templates/custom/` (gitignored) overrides them | denied |
| `lang/` | UI text | denied |
| `migrations/` | Numbered schema migrations | denied |
| `config/` | `defaults.php` (committed), `local.php` (gitignored, secrets) | denied |
| `bin/kneppetelt` | CLI entry point | denied |
| `var/` | Logs, cache, temp files, maintenance flag, backups (gitignored) | denied |
| `vendor/` | Committed production libraries | denied |
| `tools/` | Developer-only Composer project for PHPUnit, PHPStan, PHPCS | denied |
| `tests/` | PHPUnit tests | denied |
| `docs/` | Documentation and the plan | denied |

The source folder is `src/` rather than `app/`, because `/app/...` is the URL prefix for
corp pages and a real `app/` folder would collide with it in Apache.

## Commands

```bash
php bin/kneppetelt help                 # list commands
php bin/kneppetelt install              # first-time setup (config + database)
php bin/kneppetelt upgrade [--backup]   # after git pull
php bin/kneppetelt migrate [--status]
php bin/kneppetelt check [--skip-http]  # requirements, config, DB, web exposure test
php bin/kneppetelt maintenance on|off|status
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

Coding standard: PSR-12, `declare(strict_types=1)`, `final` classes by default, and typed
properties and parameters. PHPStan runs at level 8.

Servers run PHP 8.4+. The owner's Windows machine currently has PHP 8.3 with no
extensions, Composer or MariaDB. Until that changes, keep code compatible with PHP 8.3
syntax (no property hooks or asymmetric visibility), so it can at least be linted and
unit-tested locally.
