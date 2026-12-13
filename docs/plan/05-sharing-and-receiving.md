# 05: Sharing and Receiving

Sharing (outgoing) and Receiving (incoming) are **separate feature modules**, so either can
be switched off. Each uses spaces on top of the storage drivers.

## Storage drivers

```php
interface StorageDriver {
    public function write(string $key, $stream): StoredObject;  // returns size, sha256
    public function read(string $key, ?Range $range = null);    // returns stream
    public function delete(string $key): void;
    public function move(string $from, string $to): void;
    public function stat(string $key): ?StoredObject;
    public function list(string $prefix): iterable;             // used by reindex
    public function createRoot(string $rootPath): void;         // new space folder
}
```

| Driver | Notes |
|--------|-------|
| **Local** | A root path outside the web root, owned by the PHP-FPM user. Writes go to a temp file, which is renamed into place when complete. |
| **Azure Blob** | Uses the REST API with Shared Key (or a managed identity or service principal later). All traffic passes through the app, and blob URLs and SAS tokens never reach the browser. A space is a virtual folder prefix within a container. |

### Space rules

- Creating a space always creates a **new folder** in the storage.
- The new root may not equal, contain, or sit inside any other space root on the same
  storage. This is checked when the space is created.
- On disk, files use readable paths that mirror the logical folder tree. An admin browsing
  the storage directly then sees normal folders. The DB `items` table is the authoritative
  index.
- `kneppetelt space:reindex <space>` brings the DB index back in line after files are
  changed directly on disk or in Azure.

### Quotas

- Every space has a size quota. The default is **20 GB** (`spaces.default_quota`).
- Admins can change it per space, or set unlimited.
- An upload that would exceed the quota is refused before any chunk is accepted. The
  client sends the total size up front, and the server checks the size again when the file
  is assembled.
- Space owners and admins are warned at 80% and 95% (configurable), shown in the UI and by
  email.
- Soft-deleted items count toward the quota until they are purged.

## Classification

Every space and item has a classification. v1 ships with two levels. The code treats them
as an ordered list (`standard` < `sensitive`), so a third level such as `restricted` could
be added later without redesign.

| | **standard** (non-sensitive) | **sensitive** |
|-|------------------------------|---------------|
| Who sets it | An admin sets it on the space when creating it | An admin sets it on a space. Anyone allowed to edit an item can raise that item to sensitive. |
| Share link modes allowed | `guest`, `token`, `public` | **`guest` only** (recipient logs in, with MFA). Staff recipients log in with their corp login. |
| Upload request modes allowed | `guest`, `token`, `public` | **`guest` only** |
| Default / maximum link lifetime | 30 days / 365 days | **7 days / 30 days** (configurable) |
| Download limits | optional | at most **5 downloads per recipient** by default (configurable) |
| Email contents | link, message, file names | link and sender only. **No file names or message text**, which are shown only after login. |
| Landing page and UI | normal | marked with a visible "Sensitive" badge; the guest session idle timeout can be shorter |
| Guest MFA | follows `mfa.guest.required` | **always required**, whatever that setting says |

### Movement rules

```mermaid
flowchart LR
    S[standard space] -->|move/copy allowed:<br/>item becomes sensitive| X[sensitive space]
    X -.->|move/copy REFUSED| S
```

- **Sensitive to standard: always refused**, for moves, copies, inbox-to-share transfers, and
  adding to a share link that is not sensitive. This prevents sensitive content leaking out
  by being copied into a space that allows public links.
- **Standard to sensitive: allowed.** The item takes on the higher classification. This is
  how a file received in a standard inbox gets filed into a sensitive share space.
- **Lowering an item's classification** (back to its space's level) needs a manager or admin,
  requires a written reason, and is audited.
- **Lowering a space's classification** is admin-only. It is refused while the space has any
  active sensitive links, and it is audited with a reason.
- A share link's classification is fixed when it is created, from its highest item. If an
  item in a link is later raised to sensitive, any `token` or `public` links containing it
  are ended at once (`ended_reason = items_removed`) and the creator is notified.

## Outgoing: share links

### The three modes, and which objective each serves

| Objective (requirements) | Mode | Recipient | How they get in |
|--------------------|------|-----------|-----------------|
| Staff → staff | *(no link needed: grant through groups)*, or `guest` mode with staff recipients | staff | Corp login |
| Sensitive → authenticated outsiders | **`guest`** (the only mode for sensitive content) | guest user(s) or a guest list | Login + MFA, must match a recipient |
| Non-sensitive → individuals | **`token`** | email addresses | A unique link per person, optionally with an emailed verify code |
| Non-sensitive mass-share | **`token`** to a recipient list, *or* **`public`** | a recipient list, or anyone | Per-person links, or one shared link |

### Recommendation for mass distribution

Use one of two methods, chosen when the link is created:

1. **Recipient list with personal tokens** (recommended default). Each address on a
   recipient list gets its **own** token link by email. The sender can see who downloaded,
   revoke one person, and enforce a download limit per person. It scales to hundreds of
   recipients, with emails queued and sent by cron in batches.
2. **One public link.** A single URL that the sender posts or forwards anywhere. There is no
   tracking per person, but total and per-window download limits can still apply. This
   suits brochures, release notes and similar material.

**Authenticated multi-share**, for confidential material sent to trusted outsiders, uses
**guest lists**. Sending to the "Acme Corp" guest list adds each member as a recipient, and
each must log in with MFA to download.

### Limits

| Limit | Applies to | Default |
|-------|------------|---------|
| `expires_at` | every link and request | standard: 30 days, maximum 365. Sensitive: 7 days, maximum 30. All configurable. A link can **never** be set to never expire. |
| `max_downloads_total` | token, public | unlimited (configurable default) |
| `max_downloads_per_window` + `window_seconds` | token, public | off |
| per-recipient count | token, guest | counted in `share_recipients.download_count` |

### When shared files are deleted or replaced

If an item in a link is deleted, or replaced by a new upload with the same name, it is
removed from the link. When a link has no items left, it **ends immediately**
(`ended_reason = items_removed`). Recipients then see "This link has expired", and the
creator is notified. A replaced file is never offered through an old link. Versioning may
come later.

How downloads are counted (as built): a download that starts at byte 0 and covers the whole
file reserves a place (an `access_events` row in state `started`) under a row lock, then
becomes `completed` once every byte has been sent, or `aborted` if the browser disconnects.
Started rows older than an hour count as aborted. Resumed Range requests are not counted.

Download counters use `access_events` inside a transaction, so concurrent downloads cannot
exceed a limit. A failed or cancelled download is not counted. A download counts once at
least 95% of its bytes have been sent, or when a ranged request completes the file.

### URL scheme

| URL | Who | Predictable? |
|-----|-----|--------------|
| `/s/{token}` | share link landing page | **No.** The token is 32 random bytes in base64url (43 chars). |
| `/s/{token}/d/{itemUuid}` | single-file download from a link | The UUID alone grants nothing; the token is required |
| `/r/{token}` | upload request landing page | **No** |
| `/app/spaces/{space-slug}/{folder/path}` | corp browsing | Yes, readable and bookmarkable |
| `/app/shared-with-me` | logged-in guests | - |
| `/api/...` | internal JSON API | - |

Guest and public URLs never contain a filename, path or space name. The filename appears
only in the `Content-Disposition` header of the response.

### Outgoing flow

```mermaid
sequenceDiagram
    actor Staff
    participant App
    participant Mail
    actor Recipient
    Staff->>App: Select items, choose mode, recipients, limits
    App->>App: Policy check, create share_link + recipients (+ tokens)
    App->>Mail: Queue email per recipient (link, message, expiry)
    App->>App: Audit share_link.create
    Mail-->>Recipient: Email with /s/{token}
    Recipient->>App: GET /s/{token}
    alt guest mode
        App-->>Recipient: Login + MFA
    else token + verify
        App-->>Recipient: Enter emailed code
    end
    App->>App: Check expiry, revocation, limits
    App-->>Recipient: Landing page (file list, sizes)
    Recipient->>App: Download
    App->>App: Stream from storage driver, record access_event
    App->>Staff: Optional "first download" notification
```

## Incoming: upload requests

- A staff user creates an upload request that targets an **inbox space** they hold
  contributor rights (or higher) on, or `owned_only` rights.
- Each request gets its own subfolder, so uploads from different requests never mix.
- Modes are the same three: `guest` (log in), `token` (personal link), `public` (for example
  a "send us your files" link on a website).
- Limits per request: expiry, maximum number of files, maximum size per file, maximum
  total size, and allowed extensions.
- The uploader gets an upload receipt by email, listing filenames, sizes and SHA-256 hashes.
- The requester and any other named users are notified, either at once or in a digest.
- Guests uploading cannot see files other people uploaded. A guest sees only the list of
  files they uploaded in the current session.
- **Inbox to share:** staff with contributor rights on both spaces (or `owned_only` rights
  for their own requests) can move or copy received files into a share space. The
  classification rules above still apply, so files from a sensitive inbox can only go to a
  sensitive share space.
- Staff can **upload into a space for other staff** with no link at all, because group
  grants already cover it. A `guest`-mode upload request whose recipients are staff covers
  "give staff the ability to send files".

### Upload safety

- Uploads are chunked and can resume, with files of **up to 10 GB** supported (8 MB chunks,
  so PHP's `upload_max_filesize` and `post_max_size` only need to be about 16 MB). Partial
  uploads are removed by cron after 24 hours.
- Size, extension and quota checks run on the server. Filenames are sanitized, and Unicode
  is normalized to NFC.
- **ClamAV scanning is part of v1.** It is on by default and admins can switch it off.
  - The app streams each assembled file to `clamd` with the `INSTREAM` command over its
    Unix socket. clamd therefore never needs read access to the storage, which also makes
    scanning work for Azure Blob.
  - Uploads up to 100 MB (`scan.sync_max_bytes`) are scanned **before they are stored**, so
    an infected file never reaches the storage; the uploader sees "file rejected". Larger
    files are stored as `pending` and scanned by cron within a minute or two.
  - While a scan is pending, the item is shown but cannot be downloaded, copied or shared.
  - Infected files found by cron move to a `.kneppetelt-quarantine` folder at the storage
    root (outside every space) and are hidden; they are deleted with the trash retention.
    Admins are emailed in both cases. (From phase 4, requesters will be told too.)
  - If clamd is unreachable, items stay `pending` and cron retries, so nothing is released
    unscanned. `bin/kneppetelt check` reports clamd as failed. A manual "release without
    scanning" action for admins is not built yet.
  - clamd cannot scan streams larger than 4 GB (its `StreamMaxLength` ceiling). Files above
    the scan limit (`scan.max_bytes`) are allowed in standard spaces, marked `skipped` and
    shown as "not scanned", and refused in sensitive ones (decision 26; not a setting).
  - Packages needed: `clamav-daemon`, plus `clamav-freshclam` for signature updates (see
    [07-operations.md](07-operations.md#install-target-experience)).
- The `Content-Type` header comes from a server-side allow-list. HTML, SVG and similar
  types are always sent as `attachment` with `X-Content-Type-Options: nosniff`.

## Email

`MailTransport` interface with **Resend** and **SendGrid** drivers. A **LogOnly** driver
for development writes messages to `var/log`. The active driver and the sender address are
runtime settings.

- Email is queued (`mail_queue` table), and `kneppetelt cron` sends it with retry and
  back-off. Login codes and other urgent messages are sent immediately.
- Templates are PHP with HTML and text versions, can be translated, and can be overridden in
  `templates/custom/`.
- Bounce and complaint webhooks are a later feature. Each provider has its own endpoint,
  and the endpoint checks the provider's signature.
