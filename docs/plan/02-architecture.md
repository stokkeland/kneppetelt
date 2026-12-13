# 02: Architecture

## Technology stack (proposed)

| Layer | Choice | Why |
|-------|--------|-----|
| Language | **PHP 8.4+** (the version Ubuntu 26.04 ships) with `php-fpm` | Runs straight from a cloned directory under Apache with no app server or build step. It has native Argon2id, libsodium, PDO and streaming output. |
| Web server | Apache httpd 2.4 + `mod_rewrite` + `mod_headers` + `php-fpm` (`proxy_fcgi`) | The requirements specify Apache. The app is configured with `.htaccess` only, so it needs no vhost-level config beyond `AllowOverride All`. |
| Database | **MariaDB only** (already installed), accessed through PDO | Handles concurrent download counters and audit writes well. No other database is supported. |
| Front end | Server-rendered PHP templates, **plain JavaScript**, plain CSS with custom properties | No bundler and no npm. jQuery was planned, but plain JavaScript (`fetch`, `File.slice`, `<details>` menus) covered everything through phase 2, so it was not added. Any library added later is committed under `assets/vendor/`. |
| PHP libraries | Few dependencies, with **`vendor/` committed** to the repository | Upgrading is a pure `git pull`, and the server needs no Composer. Developers use Composer to add or update libraries and commit the result. |
| Crypto | libsodium (`ext-sodium`), `password_hash` with Argon2id, `random_bytes`, `hash('sha3-256')` | See [06-security.md](06-security.md). |

**Python was considered.** It would need a WSGI server (mod_wsgi or gunicorn), a virtualenv
and a process manager, which breaks the "clone it into the web root" model. PHP fits that
model without extra pieces.

### Planned third-party PHP libraries (to keep small)

| Need | Candidate | Note |
|------|-----------|------|
| TOTP and QR codes | `chillerlan/php-qrcode` (QR); TOTP written in-house (about 40 lines, RFC 6238) | Renders the QR code server-side as SVG, so no JavaScript library is needed |
| Entra ID / OIDC | `firebase/php-jwt` for ID-token validation, with the code-plus-PKCE flow written in-house | Keeps control of the flow and avoids a large OAuth framework |
| Azure Blob | In-house REST client (Shared Key or user-delegation SAS) over `curl` | The official Azure PHP SDK is retired |
| Resend / SendGrid | In-house HTTPS clients over `curl` | Both are simple JSON APIs |
| Front-end uploads | Chunked uploads in plain JavaScript (`assets/js/upload.js`) | Needed for large files |

Only production dependencies (`composer install --no-dev`) are committed in `vendor/`.
Development tools such as PHPUnit and PHPStan are installed locally by developers and
gitignored, so they never reach a server.

## Directory layout (repository root = web root)

```
kneppetelt/                 <- Apache DocumentRoot
├── index.php               <- the ONLY PHP entry point reachable from the web
├── .htaccess               <- deny-all + rewrite everything to index.php
├── assets/                 <- public: css, js, images, fonts
│   ├── css/
│   ├── js/
│   └── vendor/             <- jquery etc. (committed)
├── themes/                 <- public: light/, dark/, custom/ (theme.css + manifest)
├── src/                    <- DENIED: application source (PSR-4, namespace Kneppetelt\)
│                              (not app/: /app/... is the corp URL prefix and must not hit a real folder)
│   ├── Core/               <- router, request/response, config, db, view, migrations (sessions: phase 1)
│   ├── Modules/
│   │   ├── Auth/           <- Local, Entra, (future: other OIDC, SAML, passkeys)
│   │   ├── Storage/        <- Local, AzureBlob
│   │   ├── Mail/           <- Resend, SendGrid, (dev: LogOnly)
│   │   ├── Sharing/        <- share links, guest lists, recipient lists
│   │   ├── Receiving/      <- upload requests, inbox spaces
│   │   └── Scanning/       <- ClamAV (in v1; can be switched off)
│   ├── Api/                <- internal JSON API controllers
│   ├── Web/                <- routes.php and page controllers
│   └── Cli/                <- CLI commands
├── templates/              <- DENIED: PHP view templates (templates/custom/ overrides, gitignored)
├── lang/                   <- DENIED: UI text (en.php)
├── migrations/             <- DENIED: numbered SQL/PHP migrations
├── config/                 <- DENIED: defaults.php (committed), local.php (gitignored)
├── bin/kneppetelt          <- DENIED: CLI entry point
├── var/                    <- DENIED + gitignored: cache, tmp upload chunks, local logs
├── vendor/                 <- DENIED: composer packages (committed, production only)
├── docs/                   <- DENIED: markdown documentation
├── tests/                  <- DENIED
├── tools/                  <- DENIED: developer-only Composer project (PHPUnit, PHPStan, PHPCS)
└── README.md, LICENSE, CHANGELOG.md, CLAUDE.md  <- DENIED
```

File data in **local** storage must live **outside** the web root (for example
`/srv/kneppetelt/storage`). The installer refuses a storage path inside the repository.

## Web-root protection (`.htaccess` strategy)

The root `.htaccess` will:

1. Deny every request by default (`Require all denied`).
2. Allow only `index.php`, the `assets/` and `themes/` folders, and `favicon.ico` / `robots.txt`.
3. Rewrite every other path to `index.php`, which routes it. Apache therefore serves no file
   directly except the allow-listed static assets.
4. Explicitly deny dotfiles, `*.md`, `*.sql`, `*.lock`, `*.json`, `*.php` (except
   `index.php`), `composer.*`, `LICENSE`, and the folders `app`, `config`, `templates`,
   `migrations`, `vendor`, `var`, `docs`, `tests` and `bin`. This is a second layer in case a
   rule is edited badly.
5. Set security headers: a strict CSP, `X-Content-Type-Options`, `Referrer-Policy: no-referrer`
   (so tokens never leak in the `Referer` header), `Permissions-Policy`, and HSTS.
6. Disable directory listings (`Options -Indexes`).

### Domain root or subdirectory

The app works both at a domain root (`https://files.example.com/`) and under a path
(`https://example.com/files/`). The `base_url` setting in `config/local.php` sets which.
Every link, redirect, cookie path and email URL is generated from `base_url`, and templates
never hard-code a leading `/`. The `.htaccess` rewrite rules work out the base path
themselves, so they need no `RewriteBase` edit. Session cookies are named `__Host-` at a
domain root. Under a subdirectory they use `__Secure-` with `Path` set to the subdirectory,
because browsers only accept `__Host-` cookies with `Path=/`.

### Self-test

`bin/kneppetelt check` makes HTTP requests to sensitive paths (`/README.md`,
`/config/local.php`, `/.git/HEAD`) and fails if any of them returns 200. It runs during
install and upgrade.

As defence in depth, the docs will also offer an optional vhost snippet that does the same
in the Apache config, for admins who prefer `AllowOverride None`.

## Request flow

```mermaid
flowchart LR
    B[Browser / CLI] -->|HTTPS, hybrid PQ TLS| A[Apache httpd]
    A -->|static allow-list| S[assets/, themes/]
    A -->|everything else| I[index.php]
    I --> K[Kernel: config, DB, session, CSRF]
    K --> R{Router}
    R -->|/s/, /r/| P[Public link controllers]
    R -->|/app/...| W[Web controllers]
    R -->|/api/...| J[JSON API controllers]
    P & W & J --> SV[Service layer]
    SV --> AZ[Authorization policy]
    SV --> DB[(MariaDB)]
    SV --> ST[Storage driver]
    SV --> ML[Mail transport]
    SV --> AU[Audit log]
    ST --> LF[(Local FS)]
    ST --> AB[(Azure Blob)]
```

The web controllers, the API controllers and the CLI are thin. They all call **one service
layer**, and that layer runs every authorization check and writes every audit record. This
is how the UI and CLI stay equal.

## Module system

Each module class implements a small interface and declares a manifest:

```php
interface Module {
    public static function id(): string;           // "storage.azure_blob"
    public static function kind(): ModuleKind;     // Auth | Storage | Mail | Feature | Scanner
    public static function settingsSchema(): array; // drives admin UI + validation
    public function register(Container $c): void;  // routes, services, menu items, cron tasks
}
```

- **Available** modules are those present in `app/Modules/`, minus any disabled in
  `config/local.php` (a hard off-switch for the server operator).
- **Enabled** modules are those with `enabled=1` in the `module_settings` table, switched
  from the admin UI or the CLI.
- Driver modules (storage, mail, auth) can have several **instances**: for example two Azure
  containers, or Entra plus a future second identity provider. Each instance is a database
  row with its own settings.
- A disabled feature module registers no routes or menu items, so its URLs return 404.

## Configuration layers

| Layer | Where | Examples | Who changes it |
|-------|-------|----------|----------------|
| Defaults | `config/defaults.php` (committed) | default link lifetime 30d, session lifetime, password policy | Developers |
| Local overrides | `config/local.php` (gitignored), or the file named by the `KNEPPETELT_CONFIG` env var | DB DSN and credentials, app secret key, `base_url`, local storage roots, ClamAV socket, hard-disabled modules | Server operator |
| Runtime settings | `settings` + `module_settings` tables | enabled modules, available themes, MFA policy, corp auth enforcement, mail provider, API keys | Admin, through UI or CLI |

Values are read in order: runtime setting, then local override, then default. Secrets kept
in the database, such as SendGrid keys and Azure account keys, are encrypted with the app key
from `local.php` (see [06-security.md](06-security.md)).

## Theming

- Every color, radius and spacing value is a CSS custom property, defined in `assets/css/base.css`.
- A theme is a folder in `themes/` with `theme.css`, which overrides those properties, and
  a `manifest.json` giving its name and light or dark type.
- **Light** and **Dark** ship by default. The default follows the browser's
  `prefers-color-scheme` setting until a user chooses one.
- The `themes.available` setting lists the themes users can pick. Admins can also set a
  logo, product name and accent color without writing CSS.
- A `themes/custom/` folder, gitignored, holds operator-specific CSS that survives upgrades.

## Time and time zones

Users may be in different time zones; the server, the database and the application are not.

- **Everything is stored and compared in UTC.** PHP runs with the UTC zone set at start-up
  (there is no time zone setting), and every database connection sets `time_zone = '+00:00'`.
  The OS and MariaDB server defaults therefore do not matter.
- **Times are shown in each user's zone.** Templates print dates with `$h->datetime()`, which
  outputs a `<time datetime="...Z">` element:
  - if the user picked a zone on their account page, it is rendered in that zone on the server;
  - otherwise it is rendered in UTC and `assets/js/app.js` converts it to the browser's zone
    (with the UTC value kept as a tooltip). Without JavaScript the reader sees UTC, labelled.
- **Emails** that mention a time (for example a link's expiry, from phase 3) use the
  recipient's zone when they have an account with one set, and otherwise UTC, labelled as such.
- **Clocks matter more than zones**: sign-in codes are time-based and links expire.
  `bin/kneppetelt check` compares the PHP and MariaDB clocks and, on Linux, whether the OS
  clock is synchronized (NTP), and shows the zone settings for information.

## Front end

- Pages are rendered on the server. Plain JavaScript handles the few interactions (uploads,
  confirmations, copying), attached through `data-` attributes because the CSP forbids
  inline scripts.
- The internal API returns JSON and is session-authenticated with a CSRF header for the
  browser, or authenticated with a personal API token for the CLI.
- Large uploads are chunked (for example 8 MB per chunk), can resume, and are assembled
  server-side in `var/tmp` before being streamed into the storage driver.
- Downloads are streamed by PHP with HTTP `Range` support, so large files and resumed
  downloads work. Local storage can optionally use `mod_xsendfile` for speed.
