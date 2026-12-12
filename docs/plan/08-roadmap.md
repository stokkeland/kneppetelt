# 08: Roadmap

Each phase finishes with something that can be deployed and is useful on its own. Each
phase is built on its own feature branch, merged after review.

## Phase 0: Project skeleton
- `CLAUDE.md`, `CHANGELOG.md`, `.gitignore`, `.htaccess`, `composer.json`, coding standard
  (PSR-12), PHPUnit and PHPStan setup
- Front controller, router, config loader (defaults, then local, then DB), PDO wrapper,
  migration runner
- `bin/kneppetelt` with `install`, `migrate`, `upgrade` and `check`, including the
  `.htaccess` self-test
- Base layout, light and dark themes, theme switcher
- Copyright footer: "© J.T. Stokkeland", with a link to the GitHub repository and AGPL-3.0 notice

## Phase 1: Local users, authentication and audit
- Users, local login with Argon2id, lockout, sessions, CSRF
- MFA: TOTP with QR code, email codes (needs mail), recovery codes
- Mail module with Resend, SendGrid and LogOnly drivers, plus the mail queue
- Audit log with hash chain, and an admin viewer for it
- Admin: users CRUD, settings page, modules page
- `cron` with session and code purge tasks

## Phase 2: Storage, spaces, groups and corp browsing
- Storage drivers: Local first, then Azure Blob
- Spaces, with the rules against overlap
- Groups, memberships, roles and grants; the policy service with tests for the full matrix
- Corp file browser: list, upload (chunked), download (with Range support), folders, rename,
  move and delete; `owned_only` behaviour
- `space:reindex`

## Phase 3: Outgoing sharing
- Share links in `token` and `public` modes, with limits, landing pages and emails
- Guest users (invite, password, MFA), guest lists, `guest` mode, the "Shared with me" page
- Recipient lists with CSV import; mass sending through the queue
- "My links" page: copy, resend, extend, revoke, see access log
- Optional token + email verify

## Phase 4: Receiving
- Inbox spaces, upload requests in all three modes, upload page for guests and the public
- Receipts, notifications, digests
- ClamAV scanner module (optional)

## Phase 5: Entra ID and enforcement
- OIDC provider module for Entra, identity linking, optional just-in-time provisioning and
  role mapping
- `auth.corp.allowed_providers` enforcement and break-glass accounts
- `docs/entra-id-setup.md`

## Phase 6: CLI parity and hardening
- Personal API tokens; every admin and staff action available as a CLI command
- Security review, rate-limit tuning, header audit, full documentation pass
- First tagged release, `v1.0.0`

## Later ideas
- Passkeys (WebAuthn) for guests and staff
- Generic OIDC and SAML providers
- Bounce and complaint webhooks
- Per-storage at-rest encryption (libsodium secretstream)
- Public API with scoped tokens
- File versioning
- Translations (Norwegian and English to start?)
