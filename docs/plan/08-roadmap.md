# 08: Roadmap

Each phase finishes with something that can be deployed and is useful on its own. Each
phase is built on its own feature branch, merged after review.

## Phase 0: Project skeleton
- `CLAUDE.md`, `CHANGELOG.md`, `.gitignore`, `.gitattributes` (line endings), `.htaccess`,
  `composer.json` with production `vendor/` committed, coding standard (PSR-12), PHPUnit and
  PHPStan setup (dev only, not committed)
- Front controller, router with `base_url` support (domain root or subdirectory), config
  loader (defaults, then local, then DB), PDO wrapper for MariaDB, migration runner
- English UI text through a translation helper, ready for more languages later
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

## Phase 2: Storage, spaces, groups and corp browsing (done)

Built as planned, with these choices made during the build:
- Plain JavaScript instead of jQuery (see doc 02).
- Deleted items move to a `.kneppetelt-trash` folder inside their space until purged.
- Small uploads are scanned before they are stored (see doc 05, "Upload safety").
- The Azure Blob driver is built against the REST API but has not been tested against a
  live storage account yet.
- Upload resume works within a page (retries after network errors); resuming after the
  page is closed is not supported.
- Storage drivers: Local first, then Azure Blob
- Spaces, with the rules against overlap, **quotas** (default 20 GB) and **classification**
  (standard and sensitive)
- Groups, memberships, roles and grants; the policy service with tests for the full matrix,
  including the classification movement rules
- Corp file browser: list, upload (chunked, up to 10 GB), download (with Range support),
  folders, rename, move, copy and delete; `owned_only` behaviour; marking items sensitive
- **ClamAV scanner module.** All uploads are scanned from the start, including staff uploads.
- `space:reindex`

## Phase 3: Outgoing sharing (done)

Built as planned, with these choices made during the build:
- Links offer **files** (one or more, from one space). Sharing a whole folder is not built.
- Every recipient of a guest or token link gets their own link. For guest links, the person
  must also be signed in as that account.
- A download counts once the whole file has been sent. Resumed (Range) requests and downloads
  interrupted by the browser do not count. A running download holds its place against the
  limits, so parallel downloads cannot exceed them.
- Unknown, expired, stopped and ended links all get the same "not found" page.
- Guest lists belong to a group (its managers maintain them). Recipient lists are shared by
  all staff; their creator and admins can change them.
- Not built yet: "expiring soon" reminder emails, and downloading all of a link's files as one zip.
- Share links in `token` and `public` modes, with limits, landing pages and emails
- Links end when their items are deleted or replaced; encrypted tokens are erased when a link ends
- Guest users (invite, password, MFA), guest lists, `guest` mode, the "Shared with me" page
- Recipient lists with CSV import; mass sending through the queue
- "My links" page: copy, resend, extend, revoke, see access log
- Optional token + email verify

## Phase 4: Receiving (done)

Built as planned, with these choices made during the build:
- Each request gets its own folder in the inbox, named "date title" (for example
  "2026-12-13 Tax documents"). Received files are owned by the requester, so an owned-only
  requester sees what arrived for them, and nobody else with that role does.
- The upload page shows only the files sent in this browser visit, never the inbox. An
  unfinished upload belongs to the browser session that started it.
- "I am done" sends the uploader a receipt with SHA-256 checksums (to their account email,
  their personal-link email, or an address they type) and tells the requester at once.
  Otherwise the requester gets one batched notice per request, 15 minutes after files arrive.
  Notices for sensitive inboxes name no files.
- Only the requester is notified. Extra people to notify, and daily digests, are not built.
- Limits: request lifetime (the same rules as share links), most files, largest file, total
  size and allowed extensions. A closed request cannot be reopened; an expired one can be
  extended.
- Moving received files to a share space uses the file browser's move, with its
  classification rules.
- Inbox spaces, upload requests in all three modes (`guest` only for sensitive inboxes),
  upload page for guests and the public
- Receipts, notifications, digests
- Moving received files from inbox to share spaces, following the classification rules

## Phase 5: Entra ID and enforcement (done)

Built as planned, with these choices made during the build:
- One redirect URI for all providers, `/login/sso/callback`. The provider is remembered in the
  session with the state, nonce and PKCE verifier. Tokens are refused unless they come from the
  configured tenant (a GUID; "common" is not accepted).
- ID-token signatures are checked against the tenant's published keys, cached for a day in
  `var/cache` and fetched again when Microsoft rotates them. The library is `firebase/php-jwt`
  7.x (6.x has a security advisory).
- No Microsoft Graph calls. A rule's Entra group is read from the token's `groups` claim; when
  Entra leaves the list out (over 200 groups), automatic account creation is refused for that
  person and the reason is audited.
- An invited user who signs in with Entra becomes active without setting a password.
- Turning off `local` for admins and staff is refused until an Entra provider is enabled.
  Sessions already signed in last until they time out.
- Admins can see and remove a user's linked Entra identity on the user's page.
- Break-glass: IP allow-list setting, break-glass minimum length setting (at least 16), and an
  email to all admins after every break-glass sign-in.
- OIDC provider module for Entra, identity linking (admin rights stay manual-only)
- Just-in-time provisioning rules: domains, optional Entra group, default group memberships
- `auth.corp.allowed_providers` enforcement and break-glass accounts (20+ character
  password, TOTP only, optional IP allow-list)
- `docs/entra-id-setup.md`

## Phase 6: CLI parity and hardening (built; release tag waits for the owner)

Built, with these choices made during the build:
- Personal API tokens (`knp_…`, keyed hash only, `read` or `write`, at most 365 days, 20 per
  person, staff and admins only). Made on the Account page or with `token:create`.
- A token works for the CLI (`--token` / `KNEPPETELT_TOKEN`) and for `/api` as
  `Authorization: Bearer` (no session or CSRF then). Tokens never sign in to web pages.
- New commands: `token`, `group`, `module`, `file` (list, upload), `share` (create, list,
  revoke), `request` (create, list, close), plus `space:create`, `space:grant` and
  `user:update`. Existing admin commands accept an admin's token. Passwords and break-glass
  accounts stay server-only.
- Not built: the remote CLI mode (`--url`, running commands against another server through
  `/api`). Scripts on other machines can call `/api` directly; today that covers uploads.
- Hardening pass: the last SQL strings built with values were changed to parameters, `check`
  warns when passwords are off with no break-glass account and when Entra cannot be
  reached, and the guide `docs/cli.md` was added.
- The `v1.0.0` tag is left to the owner.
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
- More UI languages (v1 is English only)
- A third classification level (e.g. `restricted`) if needed
