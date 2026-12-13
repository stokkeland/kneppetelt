# Changelog

All notable changes to Kneppetelt are recorded here. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and versions follow
[Semantic Versioning](https://semver.org/).

## [Unreleased]

### Added

- Design plan in `docs/plan/`, including the original requirements and a decision log.
- Phase 0 project skeleton:
  - Front controller (`index.php`), router, configuration layers (defaults, `local.php`,
    database settings), MariaDB access layer and migration runner.
  - Works at a domain root or in a subdirectory, set by `app.base_url`.
  - Web-root protection: a deny-by-default root `.htaccess` with front-controller routing,
    plus a `Require all denied` `.htaccess` in every private folder.
  - Security headers on every page, including a strict Content-Security-Policy.
  - Base layout with light and dark themes, a theme picker (follows the browser by
    default), and support for operator CSS in `themes/custom/`.
  - Copyright footer with a source-code link (AGPL-3.0).
  - English UI text through a translation helper.
  - Error pages for 403, 404, 405, 500 and 503.
  - Maintenance mode.
  - `bin/kneppetelt` command-line tool with `install`, `upgrade`, `migrate`, `check`
    (including a test that private files cannot be downloaded) and `maintenance`.
  - First migration: `settings` and `module_settings` tables.
  - Unit tests, plus PHPUnit, PHPStan and PHPCS configuration (developer tools are kept
    in `tools/`).
  - `CLAUDE.md`, `.gitignore`, `.gitattributes` and `.editorconfig`.
- Phase 1: local users, sign-in, email and audit log:
  - Users (administrators and staff) with email as the username. Passwords are hashed
    with Argon2id and checked against a minimum length, the email address and a list of
    common passwords.
  - Sign-in with a mandatory second step for staff and administrators:
    - emailed one-time codes (no setup needed)
    - authenticator apps (TOTP, set up by scanning a QR code; a code cannot be reused)
    - ten one-time recovery codes
  - Account lockout after repeated failures, with doubling lock times. Rate limits apply
    per IP address and per account. Unknown accounts and wrong passwords give the same
    answer.
  - Server-side sessions with idle and maximum lifetimes. A new session ID is issued at
    sign-in. CSRF protection (token plus Origin check) covers every form, and signed-in
    pages are never cached.
  - Invitation and "forgot password" emails with one-time links.
  - Account page: name, theme (saved per user), password change, authenticator app,
    recovery codes.
  - Administration:
    - users: create, invite, edit, disable, unlock, reset sign-in codes; the last active
      administrator is protected
    - settings, with API keys stored encrypted
    - modules
    - audit log viewer with filters, CSV export and an integrity check
    - email queue with a test-email button
  - Email through Resend or SendGrid, or a log file for testing:
    - messages are queued and retried with back-off
    - sign-in codes are sent at once
    - emails containing secrets are wiped from the queue after sending
    - SendGrid click tracking is switched off
  - Hash-chained audit log (SHA3-256) of every sign-in, failure and administrative
    action. `bin/kneppetelt audit:verify` detects edited or deleted records.
  - Cron: `bin/kneppetelt cron` runs from one crontab line. It sends email and removes
    expired sessions, codes, links, old emails and audit records past retention.
  - New commands: `user:*`, `settings:*`, `audit:verify`, `audit:tail`, `mail:test`,
    `mail:send`, `cron`, `cron:list` and `cron:run`.
  - `install` now creates the first administrator, either with a password and an
    authenticator app set up in the terminal, or by invitation.
  - `check` now also reports Argon2id support, the mail driver, whether cron is running,
    active administrators and audit log integrity.
  - Database migrations `0002` (users, sessions, MFA, password links, rate limits) and
    `0003` (audit log, mail queue, cron state).
  - Third-party library: `chillerlan/php-qrcode` (QR codes), committed in `vendor/`.
  - Database integration tests (`tests/Integration`), run against a throwaway database.

### Fixed

- PHPStan and PHPCS findings in the phase 0 code, from the first run of the real tools.
