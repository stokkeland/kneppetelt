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
