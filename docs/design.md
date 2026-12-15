# Kneppetelt design

This page replaces the original planning documents (`docs/plan/`, removed in December
2026). They are still in the git history, in commit `8de06ca` and earlier. It keeps what
still guides the code: the principles, the shape of the system, the access and security
rules, and the decisions behind them. How to install and run the system is in
[INSTALL.md](../INSTALL.md), the [command-line guide](cli/README.md) and the
[user guide](help/README.md).

## History

The owner (J.T. Stokkeland) asked for a self-hosted way for a small business to send files
to staff, clients and the public, and to receive files from them:
- hidden storage
- expiring links
- modular sign-in with Microsoft Entra ID
- an audit trail
- deploy and upgrade with `git`

The design was planned in ten documents and then built in phases, all in late 2026:

| Phase | Built |
|-------|-------|
| 0 | Skeleton: front controller, router, configuration, migrations, web-root protection, themes, `bin/kneppetelt` |
| 1 | Local accounts, sign-in with a second step (TOTP, email codes, recovery codes), email, the audit log, admin pages, cron |
| 2 | Storage (local and Azure Blob), spaces, groups and roles, the file browser, chunked uploads, ClamAV scanning |
| 3 | Sharing: link modes, limits, guests, guest lists, recipient lists |
| 4 | Receiving: upload requests into inbox spaces |
| 5 | Microsoft Entra ID sign-in, automatic accounts, password enforcement, break-glass accounts |
| 6 | Personal API tokens, CLI parity, hardening |

Version 1.0.0 (December 2026) is the first release. It adds help pages, file expiry, SFTP
pickup, certificate sign-in for Entra, roles per space, address suggestions and more. The
[CHANGELOG](../CHANGELOG.md) lists what each release contains.

## Principles

- **Deploy by `git clone`.** The repository root is the Apache web root, at a domain root
  or in a subdirectory.
  - There is no build step, and no Composer or Node on the server.
  - Production libraries are committed in `vendor/`.
  - Upgrading is `git pull` plus `bin/kneppetelt upgrade`.
- **Deny by default.** `.htaccess` blocks everything except `index.php`, `assets/` and
  `themes/`, and `bin/kneppetelt check` proves it from outside. People get only what a
  permission grants.
- **The storage stays hidden.** Every byte passes through the application, so no storage
  path, file location or Azure URL reaches a browser. No byte is served before its virus
  scan, and downloads are always attachments.
- **One service layer.** The web pages, `/api` and the CLI call the same services, which do
  all authorization (`Files\Policy`, `Sharing\LinkService`, `Receiving\ReceivingService`) and
  audit logging.
- **Modular.** Sign-in providers, storage drivers, mail transports and features are modules.
  Code and configuration decide whether a module exists, and an admin switches it on or off.
- **Boring dependencies.** Ubuntu's PHP, MariaDB, Apache, OpenSSL and libsodium, plus a few
  pinned libraries: `chillerlan/php-qrcode` and `firebase/php-jwt`.
- **UTC everywhere.** Times are shown in each person's own zone.
- **English only for now.** All text goes through `lang/en.php`, or the help pages in
  `docs/help/`.

## Who uses it

| Type | Signs in with | Browses spaces? |
|------|---------------|-----------------|
| Admin | Entra ID, or a password and a second step | All spaces |
| Staff | Entra ID, or a password and a second step | Spaces their groups can open |
| Guest | A password and a second step (configurable) | Never. Sees only what is shared with them |
| Token recipient | A personal link from an email | Never. Sees one link |
| Public | A shared link | Never. Sees one link |

## Building blocks

- **Storage:** a local folder or an Azure Blob container. One storage holds many spaces.
- **Space:** a folder root in one storage. Spaces never overlap.
  - Its *kind* is a share space, or an inbox for upload requests.
  - Its *classification* is standard or sensitive.
- **Item:** a file or folder in a space. The database records its scan state, owner,
  classification and expiry.
- **Group:** a set of staff. A group gets access to a space with one role there: manager,
  contributor, sharer (sees and shares, changes nothing), viewer or own files only. When several of a person's groups can open a space,
  the strongest role wins (own files only combines with viewer or sharer, as neither includes the other).
  A *group manager* looks after the group's members and guests, with no extra file rights. See `Files\Policy` for the full permission
  matrix, and the planning help page for diagrams.
- **Share link:** one or more files offered for a limited time, in one of three modes:
  - **guest:** people who sign in
  - **token:** a personal link per email address
  - **public:** one link for anyone
- **Upload request:** permission to upload into an inbox for a limited time, in the same
  three modes.

## Classification

Classification is the main security control. Every space and item is standard or
sensitive. An item can be raised above its space's level, but never lowered below it.

| | Standard | Sensitive |
|-|----------|-----------|
| Share links and upload requests | guest, token or public (public requests only when `uploads.identified_only` is off) | **guest only** (sign-in with a second step) |
| Link lifetime, default / maximum | 30 / 365 days | **7 / 30 days** |
| Downloads | optional limits | at most **5 per person** by default |
| Emails | link, message, file names | link and sender only; **no file names** |
| Moving or copying | anywhere | **never into a standard space or folder** |

The settings are configurable. Other rules:
- Lowering an item needs a manager and a reason.
- Lowering a space needs an admin and a reason.
- Raising an item ends its token and public links at once.

Sensitive does **not** make the application suitable for regulated or classified data such
as PHI under HIPAA. The README and the help say so.

## Architecture

- **Front controller:** `index.php` → `Core\App` → `Core\Router` → controllers in `src/Web/`
  → services → repositories (PDO prepared statements, MariaDB only). The views are plain PHP
  templates that escape by default.
- **Configuration layers:**
  - database settings, which admins change in the UI or with `settings:set`
  - over `config/local.php`
  - over `config/defaults.php`

  `settings:list` and `config:list` show which layer each value comes from.
- **Strict security headers:** a CSP with no inline scripts or styles, `no-referrer`,
  `nosniff`, frame denial and HSTS. Front-end behaviour is attached through `data-`
  attributes in `assets/js/`.
- **Files:**
  - Uploads are chunked and resumable, assembled in `var/tmp`, scanned by ClamAV (small files
    at once, large ones by cron), then stored through the driver.
  - Downloads stream with Range support through `Web\FileResponse`.
- **Cron:** one crontab line runs `bin/kneppetelt cron`, which runs each task on its own
  schedule (mail, scans, expiry, purges, warnings).
- **Migrations** only move forward. Each one's checksum is stored, and `upgrade` refuses
  edited ones.

## Security and cryptography

| Purpose | Choice |
|---------|--------|
| Passwords | Argon2id (`password_hash`) |
| Tokens (links, sessions, API, remembered devices) | `random_bytes(32)`, stored only as HMAC-SHA3-256 with a server pepper |
| Secrets at rest (TOTP seeds, API keys, storage keys, Entra credentials, link copies) | XChaCha20-Poly1305 (libsodium) with `app.key` |
| Audit log | SHA3-256 hash chain; `audit:verify` checks it |
| File checksums | SHA-256 (receipts) |
| TOTP | HMAC-SHA1, as RFC 6238 and authenticator apps require |

**Post-quantum position.** The realistic risk is recorded TLS traffic decrypted later, so
INSTALL.md configures hybrid **X25519MLKEM768** key exchange in Apache. Inside the
application only symmetric 256-bit cryptography protects data. The exceptions are
signatures, which carry no harvest-now risk:
- validating Microsoft's RS256 ID tokens
- the RSA key Kneppetelt uses to sign its client assertion when Entra sign-in uses a
  certificate

**Main threats and controls**
- **Guessable links:** 256-bit tokens, rate limits, no sequential IDs.
- **Forwarded links:** guest mode, or email confirmation codes.
- **Sensitive leaks:** classification rules.
- **Credential stuffing:** Argon2id, lockouts, a second step, Entra.
- **Automatic Entra accounts:** matched on the UPN plus the tenant, staff only. Admin rights
  are only ever given by hand.
- **Break-glass accounts:** a 20+ character password, TOTP only, an admin email on each use,
  and an optional IP allow-list.
- **Tampering with history:** a hash-chained audit log.
- **Path traversal:** checked storage keys.
- **Malicious uploads:** limits, ClamAV, attachments only, `nosniff`, CSP.

**Audit.** Every state change is recorded after it commits, never inside a transaction,
with the actor, address and details. Passwords, tokens and codes are never recorded.

## Decisions worth remembering

1. **Groups only.** There is no per-person access to spaces. Admin rights are given by hand
   only, never by a group, rule or Entra claim.
2. **Link copies.** Links keep an encrypted copy of their token, so staff can copy or resend
   them. The copy is erased when the link ends, and the setting
   `links.store_retrievable_tokens` can turn this off.
3. **Counting downloads.** A download counts once the whole file has been sent. Range
   resumes and interrupted downloads do not count.
4. **Mass distribution.** Use personal links via recipient lists by default; the public link
   is the alternative.
5. **Entra sign-in.** OpenID Connect with PKCE, single tenant. Credentials are a client
   secret or, preferably, a certificate. SAML is not supported.
6. **Expiry.** Files expire (60 days by default), go to the trash, then are purged. Spaces
   and people can choose longer, or never.
7. **SFTP.** Files delivered over SFTP are picked up by hand (`Pick up new files`), never
   automatically, because transfers can take hours.
8. **Roles belong to the space's grant, not to the membership** (changed in migrations
   0013–0015). A group can have different roles in different spaces, and people with
   different roles in one space are in different groups.
9. **Guests are managed by a group**, which gives them no access to its spaces.
10. **The footer.** It keeps the AGPL source link. An option hides the visible footer, but
   the notice stays in the page source.

## Ideas for later

Passkeys (WebAuthn), generic OIDC providers, bounce and complaint webhooks, per-storage
encryption at rest, more of the API, file versioning, more UI languages, a third
classification level, a remote CLI mode (`--url`), "expiring soon" emails for links, and
zip downloads.
