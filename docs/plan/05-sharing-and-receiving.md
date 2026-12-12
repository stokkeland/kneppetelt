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

## Outgoing: share links

### The three modes, and which objective each serves

| Objective (README) | Mode | Recipient | How they get in |
|--------------------|------|-----------|-----------------|
| Staff → staff | *(no link needed: grant through groups)*, or `guest` mode with staff recipients | staff | Corp login |
| Sensitive → authenticated outsiders | **`guest`** | guest user(s) or a guest list | Login + MFA, must match a recipient |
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
| `expires_at` | every link and request | now + 30 days (`links.default_ttl`). There is a maximum (`links.max_ttl`), and a link can never be set to never expire. |
| `max_downloads_total` | token, public | unlimited (configurable default) |
| `max_downloads_per_window` + `window_seconds` | token, public | off |
| per-recipient count | token, guest | counted in `share_recipients.download_count` |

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
- Staff can **upload into a space for other staff** with no link at all, because group
  grants already cover it. A `guest`-mode upload request whose recipients are staff covers
  "give staff the ability to send files".

### Upload safety

- Uploads are chunked and can resume. Partial uploads are removed by cron after 24 hours.
- Size and extension checks run on the server. Filenames are sanitized, and Unicode is
  normalized to NFC.
- An optional **ClamAV** scanner module runs `clamd` over a socket. While a scan is pending
  the item cannot be downloaded or shared. Infected files go to quarantine and admins are
  alerted.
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
