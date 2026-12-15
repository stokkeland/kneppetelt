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
- Phase 2: storage, spaces, groups and the file browser:
  - **Storage:**
    - local folders, plus Azure Blob containers (REST API with Shared Key, streamed in
      both directions)
    - settings are stored encrypted, and each storage is tested when saved
    - local folders inside the web root are refused
  - **Spaces:**
    - each space is a new folder in a storage, and spaces never overlap
    - share or inbox, standard or sensitive
    - per-space quota (20 GB default) with email warnings at 80% and 95%
    - archiving
  - **Groups:** members have roles (manager, contributor, viewer, own-files-only), and
    groups are given access to spaces. Admins manage everything; a group's managers manage
    its members from their own page.
  - **Permission service:** one place for every access decision, following the
    permission matrix in plan doc 04.
  - **File browser** at readable URLs (`/app/spaces/{space}/{folder}/{file}`):
    - folders, rename, move and copy (across spaces and storages)
    - delete to a trash, restore, and automatic purge after 30 days (configurable)
    - own-files-only behaviour
  - **Classification:**
    - mark files and folders sensitive
    - sensitive content can never be moved or copied to a standard place
    - only managers can remove a marking, and only with a reason
  - **Uploads:**
    - chunked and resumable (up to 10 GB), with drag and drop
    - SHA-256 checksums, file type detected from content, quota checks
    - duplicate names become "name (2).ext"
  - **Downloads:**
    - streamed, with HTTP Range (resume) support
    - always sent as attachments, with safe content types and a sandbox CSP
    - audited
  - **Virus scanning with ClamAV:**
    - small uploads are scanned before they are stored
    - larger ones stay "being scanned" until cron has checked them
    - infected files are refused or quarantined, and admins are emailed
    - files too large to scan are marked "not scanned" in standard spaces and refused in
      sensitive ones
  - **Commands and cron:**
    - `bin/kneppetelt space:list` and `space:reindex`, which re-reads files changed
      directly in the storage
    - new cron tasks: pending scans, abandoned uploads, quota warnings and trash purge
  - **`check`** reports clamd and every storage.
  - **Admin pages:** Storage, Spaces, Groups.
  - **Migration `0004`:** storages, spaces, groups, members, grants, items, upload sessions.

- `INSTALL.md`: step-by-step installation on Ubuntu. It covers packages, PHP-FPM settings,
  MariaDB, ClamAV, file permissions, the Apache virtual host (including denying private
  folders and keeping link tokens out of the access log), Let's Encrypt with post-quantum
  TLS, cron, email (SPF, DKIM, DMARC), log rotation, backups, upgrades, a security
  checklist and troubleshooting.

- Setting `layout.show_footer` (Administration → Settings → General): hide the page footer.
  The copyright and source notice then stays in the page source as an HTML comment.
- Time zones: dates are shown in each user's time zone, either chosen on the account page or
  taken from the browser. The system stays on UTC. `check` now compares the PHP and MariaDB
  clocks, checks NTP sync on Linux, and lists the zone settings.
- Migration `0005`: users' time zone.

- Phase 3: sharing with people outside the business:
  - **Three kinds of share link:**
    - people who sign in (guests or staff, with their second sign-in step)
    - personal links by email, optionally with an emailed confirmation code
    - one public link, optionally protected by a passphrase
  - **Limits:** expiry, downloads per person, in total, and per period. A download counts
    once the whole file has been sent. Limits hold under parallel downloads.
  - **Sensitive files:**
    - shared only with people who sign in
    - links last at most 30 days (7 by default), with at most 5 downloads per person
    - emails name no files
  - **Links end automatically** when their files are deleted. Marking a file sensitive ends
    its personal and public links; guest links continue, as they are allowed to carry
    sensitive files.
  - **Pages:**
    - "Share selected" in the file browser, and the share form
    - "My links": copy a link again, send again, extend, stop a link or one person's link,
      see the activity log
    - "Shared with me"
    - Guests and guest lists, for admins and group managers
    - Recipient lists, with CSV import
  - **Emails:**
    - invitations to shared files
    - confirmation codes for verified links
    - an optional notice to the sender on each download
    - a notice when a link ends because its files changed
  - **Settings:** link lifetimes, sensitive download limit, keeping copies of links, and
    how long link activity is kept.
  - **Module:** `feature.sharing`. When off, links stop working and the pages disappear.
  - **Cron:** `links.expire` (every 15 minutes) and `links.purge` (daily).
  - **Migration `0006`:** share links, recipients, guest lists, recipient lists, access log.

- Phase 4: receiving files from people outside the business:
  - **Upload requests** to inbox spaces, in three modes: named accounts who sign in, personal
    links by email, or one public link. Sensitive inboxes accept named accounts only.
  - Each request gets its own folder in the inbox. Received files belong to the requester.
  - **Limits:** how long the request stays open, most files, largest file, total size and
    allowed file types.
  - **Upload page** (`/r/...`) with resumable uploads. Uploaders see only the files they sent
    in this visit, and an unfinished upload can only be continued from the same browser.
  - **Emails:** the request itself, a receipt with SHA-256 checksums for the uploader, and a
    notice to the requester (sent right away when the uploader finishes, otherwise batched).
  - **Pages:** "Requests" (list, create, see received files, extend, close).
  - **Module:** `feature.receiving`. When off, request links stop working and the pages disappear.
  - **Cron:** `requests.expire` (every 15 minutes) and `requests.notify` (every 5 minutes).
  - **Migration `0007`:** upload requests and their recipients; received-file columns on items.

- Phase 5: sign-in with Microsoft Entra ID:
  - **Single sign-on** with Entra ID (OpenID Connect, authorization code with PKCE), for
    admins and staff. A "Sign in with …" button appears on the sign-in page.
  - **Accounts are linked** by UPN or email on the first sign-in, then by the immutable Entra
    object ID. Admins can see and unlink the identity on the user's page.
  - **Automatic accounts:** rules by UPN domain, optionally also requiring an Entra security
    group, add new people as staff to chosen groups and email the admins. Rules never
    create admins.
  - **Require single sign-on:** the setting `auth.corp.allowed_providers` can turn off
    passwords for admins and staff. Break-glass accounts and guests keep them.
  - **Break-glass accounts:** an optional IP allow-list, a configurable minimum password
    length (20 by default), and an email to every admin after each break-glass sign-in.
  - **Admin page:** "Sign-in" (providers and rules, with the redirect URI to copy).
  - **Guide:** `docs/entra-id-setup.md`.
  - **Migration `0008`:** sign-in providers, linked identities and provisioning rules.
  - **New library:** `firebase/php-jwt` 7.x (committed in `vendor/`).

- Phase 6: command line and API tokens:
  - **Personal API tokens** on the Account page:
    - read-only, or read and change
    - expire after at most a year
    - only a keyed hash is stored, and the token is shown once
  - **API access:** `/api` accepts `Authorization: Bearer` tokens, so scripts can upload
    without a browser session.
  - **New `bin/kneppetelt` commands** act as the token's owner, with their rights, and are
    audited under their name:
    - `file:list` and `file:upload`
    - `share:create`, `share:list` and `share:revoke`
    - `request:create`, `request:list` and `request:close`
    - `group:*`, `module:*`, `token:*`
    - `space:create`, `space:grant` and `user:update`
  - **Existing admin commands** also accept an admin's token. Setting passwords and creating
    break-glass accounts remain server-only.
  - **`check` warns** when passwords are off for staff but no break-glass account exists,
    and when Entra ID cannot be reached.
  - **Guide:** `docs/cli/`.
  - **Migration `0009`:** API tokens. **Cron:** `tokens.purge` (daily).
  - **Apache:** the `.htaccess` passes the `Authorization` header on to PHP-FPM, and the
    INSTALL vhost adds `CGIPassAuth On`.

- **Help** in the menu, for everyone including visitors who are not signed in:
  - a user guide shown on the site, with pages chosen by who is reading: people who
    received a link, guests, staff and administrators
  - the pages are Markdown files in `docs/help/`, so they read the same on GitHub
- A command-line guide in `docs/cli/`: system commands, administration, files and sharing,
  scripting and the API. It replaces `docs/cli.md`.
- `settings:list` marks where each value comes from: **S** set in the UI or CLI, **L**
  `config/local.php`, **D** the default. The new `settings:reset KEY` returns a setting to
  its file value. `settings:doc KEY` (or `settings:get KEY --doc`, or `settings:list --doc`)
  explains a setting: label, explanation, where it is in the admin pages, allowed values,
  and its current, default and `config/local.php` values.
- Explanations for the settings that had none. Checkbox and multiple-choice settings now
  show their explanation on the Settings page too.
- `space:list --json` includes each space's ID, for scripts using the API.

- **Remember this device** on the sign-in code page:
  - the ticked browser skips the code for a number of days, set with
    `auth.mfa_remember_days` (default 30; 0 turns the option off)
  - the password is still required every time, and break-glass accounts always need a code
  - the browser keeps a random token in an HttpOnly cookie; only its hash is stored
  - remembered devices are forgotten when the password changes, when the account is
    disabled, when an admin resets the sign-in codes, or with **Forget remembered
    devices** on the account page
  - migration `0010`

- A favicon: a simple blue folder (`assets/img/favicon.svg`). `/favicon.ico` redirects to it,
  instead of answering with a "not found" page.

- `config:list` and `config:doc KEY` show the file-only configuration from
  `config/local.php` and `config/defaults.php`: database, base URL, keys, logging, ClamAV,
  upload limits and module switches.
  - **L** and **D** markers show where each value comes from, and secrets show only
    whether they are set.
  - `config:doc` explains a key and prints the line to put in `config/local.php`.
  - Unknown keys in `config/local.php`, usually typos, are reported.

- A help page for administrators: storing files in Azure Blob Storage, step by step. It
  covers creating the storage account and container, the key, connecting it here, key
  rotation, costs, backups and common errors.

- An admin help page: planning spaces, groups and storage. It covers principles, an example
  layout for a small firm, inboxes, sensitive spaces, naming, storage, quotas, guests and
  routine checks.
- The Azure storage help explains how a *file share* differs from a blob *container*, and
  what to do when the portal shows only file shares.

- Warnings that the application is not for regulated or classified data. "Sensitive" adds
  stricter sharing rules, but does not make the application suitable for:
  - protected health information (PHI) under HIPAA
  - card data under PCI DSS
  - classified material

  Such data needs purpose-built systems, unless the organization's compliance and security
  officers approve. The warning appears:
  - in the README and INSTALL.md (including the security checklist)
  - in the help pages on getting started, sensitive files, sharing, requests, sending files,
    storage and spaces, and planning
  - on the staff upload area, the share form, the upload request form, the classification
    choice for new spaces, and the upload page that outsiders use
- The planning help has a new section, "How the pieces fit together". It has two diagrams
  and explains:
  - one storage holds many spaces
  - groups and spaces connect many to many
  - groups and people connect many to many, with a role per membership
  - roles add up across groups
  - giving the same people different roles in different spaces takes two groups

  A worked example shows the resulting access for three people.
- Help pages can show diagrams: SVG images in `docs/help/img/`, served under `/help/img/`
  with a locked-down content policy.
- The help said that the strongest of a person's roles counts. In fact roles add up, for
  example viewer plus own files only, and the help now says so.
- The planning example no longer suggests payroll, HR or health records as sensitive-space
  content. It uses accounting and budgeting, and signed contracts, instead.

- **Files added by SFTP:** an admin can mark a space whose folder also receives files from
  outside (migration `0011`). The space's managers then get **Pick up new files** in the
  file browser.
  - Pickup is manual, because transfers can take hours.
  - New files are virus-scanned as usual. Deleted files go to the trash, and changed sizes
    are scanned again.
  - Guides: `docs/sftp-setup.md` for the server (chroot, SSH keys only, bind mounts, ACLs)
    and an admin help page.
- Re-reading a space (the admin button, `space:reindex` and the pickup) now leaves files
  that may still be uploading for the next run, and lists them:
  - files changed in the last `spaces.pickup_settle_seconds` (default 300)
  - temporary names such as `.filepart`, `.part` and `.tmp`

  It also lists the names it skipped, instead of only counting them.

- **File expiry.** Every file has an expiry date:
  - The default is 60 days after upload (setting `items.default_expiry_days`; 0 = never).
    Spaces can set their own number.
  - On that date the file moves to the trash, its share links end, and the trash purge
    removes it later.
  - The uploader, or the space's managers for files without one, are emailed a week before
    (`items.expiry_warning_days`). Sensitive files are counted, never named.
  - People who can change a file can set a later date or **Never expires**. Taking "never"
    away from someone else's file needs a manager.
  - The file list has an **Expires** column with a **Soon** badge, and every column can be
    sorted.
  - `space:expiry SLUG DAYS|never|default [--existing]` sets a space's default, and can apply
    it to the files already there.
  - New cron tasks: `items.expire` (hourly) and `items.expiry_warn` (daily).
  - **Upgrade note:** migration `0012` gives files that already exist 60 days **from the
    upgrade**, so nothing disappears at once. See INSTALL.md section 16 to keep a space's
    files forever.
- **Entra ID sign-in with a certificate** instead of a client secret, now the recommended
  choice.
  - Kneppetelt makes a 3072-bit RSA key and a self-signed certificate. The admin downloads
    the public `.cer` and uploads it to the app registration.
  - Sign-in proves itself with a short-lived signed client assertion (`private_key_jwt`).
    The private key never leaves the server and is stored encrypted.
  - A new certificate can wait until it is in Entra, then be switched on, so renewal needs
    no downtime.
  - Admins are emailed 30, 14, 7, 3 and 1 day(s) before it expires (cron
    `sso.certificates`), and `check` warns too.
  - Existing providers keep using their client secret until switched.
- `docs/entra-id-setup.md` is rewritten as a complete guide:
  - app registration, authentication settings, API permissions and admin consent
  - optional assignment, certificate upload, token claims and testing
  - automatic accounts, certificate renewal, requiring single sign-on, and troubleshooting
    (including `AADSTS700027` and `AADSTS700024`)
- The **Sign-in** admin page explains automatic accounts (domains, groups and role) even
  before a provider is added.
- `docs/design.md`: one page with the history, principles, architecture, access and
  classification rules, security and lasting decisions. It replaces the planning documents
  in `docs/plan/`, which were removed; they remain in the git history.
- A new role for groups in a space, **Sharer**: sees, downloads and shares every file, but
  cannot add or change anything. For people who pass on files that others put there.
- Address fields suggest people while you type: when sharing or requesting files, adding a
  group member, and adding to a guest list. Staff see colleagues, guests of their own groups,
  recipient lists, and addresses they used before. Guests and visitors get no suggestions, and
  emergency accounts are never shown.
- The pages for recipient lists and guest lists now explain who can use and change them, and
  recipient lists show who created them.

### Changed

- Upload requests now only go to identified people: named guests, or email addresses with a
  personal link each. **Anyone with the link** is gone unless you turn off **Settings →
  Sharing → Uploads must come from identified people**. Open requests of that kind keep
  working until they end, but cannot be extended.
- Upload requests by email can ask each person to confirm a code sent to their address before
  uploading, so a forwarded link is useless to others. This is ticked to begin with for new
  requests; open requests are unchanged. On the command line, add `--verify-email`.
- On the page for creating a share link, **Recipients must confirm a code** is now ticked to
  begin with, and **One link for anyone** is marked "(Not recommended)". The command line and
  existing links are unchanged.
- Automatic-account rules under **Sign-in** can be edited. Changes apply to accounts created
  from then on.
- **Empty inbox folders are removed.** Once a week, folders in inboxes that are empty and at
  least 7 days old go to the trash. Folders of open requests stay, and so do all folders in
  inboxes that get files over SFTP. Change the age, or turn this off, with **Settings →
  Retention → Remove empty inbox folders after (days)**.
- The limits on an upload request have clearer names ("Maximum number of files" instead of
  "Most files"), and say that empty means no limit.
- A space's page now says so when every group already has access, instead of only hiding the
  form.
- **Roles are now set per space.** When you give a group access to a space, you choose what
  the whole group may do there: manager, contributor, viewer or own files only. A group can
  have different roles in different spaces. For someone in several groups, the strongest role
  wins. Group memberships are now just *member* or *group manager*, who looks after the
  group's members and guests and gets no extra file rights from it.
  - **Upgrading:** nobody's access changes. A group whose members had different roles is
    split, for example into "Accounting" and "Accounting – Managers". See INSTALL.md,
    section 16.
  - **Scripts:** `space:grant SLUG GROUP ROLE` now needs a role, and `group:add-member GROUP
    EMAIL [member|manager]` no longer takes file roles.
- A guest's group is now labelled **Managed by** and can be changed on the **Guests** page. A
  group cannot be deleted while it still manages guests, and administrators now also see
  guests whose group was deleted earlier.
- When admins and staff must use single sign-on, the sign-in page shows the password form only
  to the **Break-glass allowed addresses**. Others see just the Microsoft button, plus a small
  link to the form if there are guest accounts or no allowed addresses are set. `check` now
  explains that an ordinary admin with a password is not a break-glass account.
- The start page now lists the spaces you can open (guests go to "Shared with me").
- Downloads now go through one shared response, which also records whether a download
  completed.
- The theme picker moved from the footer to the right of the header.
- The `app.timezone` setting was removed: the application always runs in UTC.
- `upgrade --backup` uses `mariadb-dump`, falling back to `mysqldump`. Newer MariaDB
  packages may no longer provide the old name.
- Plain JavaScript is used instead of jQuery (no build step and no library needed so far).

### Fixed

- The **Actions** menu in the file browser was cut off at the bottom of the file list,
  which was easy to see with only one or two files. Tables kept their rounded corners by
  hiding anything that stuck out; they now round the corner cells instead.
- Admins got "403 Access denied" on **Guests** before any group existed. The page now opens
  and explains that a group is needed first, with a link to Groups.
- `check` warned that the clock was not synchronized on servers that keep time with chrony,
  ntpd or a cloud provider's agent instead of systemd-timesyncd. It now asks `timedatectl`,
  which reports the sync state whichever time service is used.
- `check` reported "Front page: HTTP 303" on a working install. It now tests the sign-in page.
- PHPStan and PHPCS findings in the phase 0 code, from the first run of the real tools.
- Three list queries put a user ID into the SQL text instead of passing it as a parameter
  (safe, because IDs are integers, but against the project rules). They now use parameters.
- A crypto unit test failed now and then, because it changed a base64 character that can
  carry unused bits.
- On a phone, the top menu ran off the screen. On small screens it now folds into a
  **Menu** button that opens the links as a list. Without JavaScript the links wrap below the
  product name instead.
- On a group's page, a long member email address pushed the Members box over the "Spaces this
  group can use" box. The page now stacks full-width boxes (spaces, members, then the
  group's settings) and long addresses wrap.
- The Entra ID setup guide pointed to menus that no longer exist in the Entra admin center
  (**Identity → Applications**). It now uses **Entra ID → App registrations** and
  **Entra ID → Enterprise apps**.
- On a phone, wide tables (users, files, links, audit log and others) ran past the edge of
  the screen. On small screens each row now shows as a card, with the column names as
  labels. In the file list the column headings stay as sort links, and the Actions menu
  opens inside the card.
- When an automatic-account rule named an Entra group and the sign-in did not match it, the
  audit log only said `no_account`. It now says `no_groups_claim` (Entra sent no groups: add
  the groups claim to the app registration) or `not_in_group`. The rule form, help and setup
  guide now say that Entra does not send groups by default.
- Deleting an upload request's folder stopped the trash from being emptied: 30 days later,
  removing the folder for good failed, and so did the rest of that clean-up, every day. The
  folder is now removed, and the request is kept. Extending a request whose folder is gone
  makes a new one.
- A file deleted just before its folder could stay on the storage after the trash was emptied.
- Deleting a group left it in the automatic-account rules, where it showed as "?". It is now
  removed from them, and a message says so.
- Viewers saw a **Trash** button that led to "Access denied". It now only shows to people who
  can open the trash.
