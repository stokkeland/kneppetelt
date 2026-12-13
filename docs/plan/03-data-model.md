# 03: Data Model

Every table has `id` (BIGINT, auto-increment, internal only), `created_at` and `updated_at`.
Objects exposed in URLs or the API also have a `uuid` (UUIDv7), so internal IDs are never
exposed. Times are stored in UTC.

## Entity overview

```mermaid
erDiagram
    USERS ||--o{ USER_IDENTITIES : "logs in via"
    AUTH_PROVIDERS ||--o{ USER_IDENTITIES : issues
    AUTH_PROVIDERS ||--o{ PROVISIONING_RULES : "auto-creates via"
    USERS ||--o{ MFA_FACTORS : has
    USERS ||--o{ SESSIONS : has
    USERS ||--o{ API_TOKENS : has
    USERS ||--o{ GROUP_MEMBERS : "member of"
    GROUPS ||--o{ GROUP_MEMBERS : contains
    GROUPS ||--o{ SPACE_GRANTS : "granted"
    SPACES ||--o{ SPACE_GRANTS : "accessed by"
    STORAGES ||--o{ SPACES : hosts
    SPACES ||--o{ ITEMS : contains
    USERS ||--o{ ITEMS : "uploaded by"

    GUEST_LISTS ||--o{ GUEST_LIST_MEMBERS : contains
    USERS ||--o{ GUEST_LIST_MEMBERS : "guest in"
    RECIPIENT_LISTS ||--o{ RECIPIENT_LIST_ENTRIES : contains

    SHARE_LINKS ||--o{ SHARE_LINK_ITEMS : offers
    ITEMS ||--o{ SHARE_LINK_ITEMS : "offered in"
    SHARE_LINKS ||--o{ SHARE_RECIPIENTS : "sent to"
    SHARE_RECIPIENTS ||--o{ ACCESS_EVENTS : logs

    UPLOAD_REQUESTS ||--o{ UPLOAD_RECIPIENTS : "sent to"
    SPACES ||--o{ UPLOAD_REQUESTS : "lands in"
    UPLOAD_REQUESTS ||--o{ ITEMS : produces

    USERS ||--o{ AUDIT_LOG : "acts in"
```

## Identity

**users**
| Column | Notes |
|--------|-------|
| uuid | |
| email | **unique, required for everyone**, stored lower-case; this is the username |
| display_name | required for corp users |
| user_type | `admin`, `staff`, `guest` |
| status | `invited`, `active`, `disabled` |
| password_hash | Argon2id; NULL if the user only uses external identity providers |
| mfa_required | NULL = follow policy; true/false = per-user override (admin only) |
| sponsor_group_id | guests only: the group whose managers manage this guest |
| break_glass | corp only: may still use local login when SSO is enforced (created only from the CLI) |
| locale, theme | preferences |
| last_login_at, failed_login_count, locked_until | |

**user_identities**: links a user to one or more external identities.
| Column | Notes |
|--------|-------|
| user_id | |
| provider_instance_id | e.g. the "Entra (contoso)" provider row |
| subject | **immutable** provider id: Entra `tid` + `oid`, never the UPN |
| upn, external_email | stored and refreshed at each login, for display and matching |

When an Entra user logs in for the first time, they are matched to an existing `users` row
by UPN or email, then bound by `oid`. After that the match uses `oid` only, so a UPN rename
does not break the link. See [04-auth-and-access.md](04-auth-and-access.md).

**mfa_factors**: `type` (`totp`, `email`, `recovery`), an encrypted secret (TOTP), `confirmed_at`, `last_used_step` (stops a TOTP code being reused).

**sessions**: server-side sessions. Only a hash of the session ID is stored, alongside the user, MFA-passed flag, IP, user agent, created, last_seen and expires.

**api_tokens**: personal tokens for the CLI. The stored hash, name, scopes, expiry and last_used.

**auth_providers**: instances of auth modules, with type, name, encrypted settings JSON, `enabled`, and `allowed_user_types`.

**provisioning_rules**: just-in-time account creation rules for an Entra (or later OIDC) provider.
| Column | Notes |
|--------|-------|
| auth_provider_id, priority | rules are checked in priority order; the first match wins |
| match_domains | e.g. `["example.com","example.no"]`, checked against the UPN domain |
| match_entra_group_id | optional: the user must also be in this Entra security group |
| user_type | always `staff`. Admin rights are only ever assigned by hand in Kneppetelt. |
| default_groups | JSON list of `{group_id, role}` memberships given at creation |
| enabled | |

## Corp access

**groups** (table `user_groups`, because `GROUPS` is a reserved word in SQL): name, description.

**group_members**: `group_id`, `user_id`, `role` ∈ `manager`, `contributor`, `viewer`, `owned_only`.

**storages**: driver (`local`, `azure_blob`), name, encrypted settings (root path or account, container and key).

**spaces**
| Column | Notes |
|--------|-------|
| uuid, slug | slug used in the readable corp URLs `/app/spaces/{slug}/...` |
| storage_id | |
| root_path | folder within the storage; **unique per storage, never nested** (checked on create) |
| kind | `share` or `inbox` |
| classification | `standard` or `sensitive`: the minimum level for everything in the space |
| quota_bytes | default from `spaces.default_quota` (20 GB). It can be changed per space; NULL means unlimited (admin only). |
| default_link_ttl, max_link_ttl | per-space overrides, which must stay within the limits for the space's classification |

**space_grants**: `space_id`, `group_id`. A grant connects a group to a space, and the
user's role *in the group* decides what they can do there. (This is option A in
[04-auth-and-access.md](04-auth-and-access.md#authorization-model).)

**items**
| Column | Notes |
|--------|-------|
| uuid | |
| space_id, parent_id | folder tree |
| name, is_folder | |
| storage_key | the driver's path or blob name (never exposed to guests) |
| size, mime_type, sha256 | the hash is computed while uploading |
| uploaded_by_user_id / uploaded_via_request_id | used for owned-only and for receipts |
| classification | NULL = same as the space, or `sensitive` to raise one item in a standard space. It can never be lower than the space. |
| scan_status | `pending`, `clean`, `infected`, `skipped` |
| deleted_at | soft delete: the bytes move to `<space root>/.kneppetelt-trash/<uuid>` and are purged after `items.trash_days` (30) |

**upload_sessions**: chunked uploads in progress (user, space, folder, name, total and received bytes, chunk size, status, expiry). Chunks go to `var/tmp/uploads/<uuid>.part`. Abandoned uploads are removed by cron after 24 hours.

## Outgoing sharing

**share_links**
| Column | Notes |
|--------|-------|
| uuid, created_by | |
| mode | `guest` (must log in), `token` (one unique link per recipient), `public` (one link, anyone) |
| classification | set at creation to the highest classification of its items. `sensitive` forces `guest` mode. |
| title, message | shown on the landing page and in the email |
| expires_at | required; defaults from settings (30 days) |
| max_downloads_total | NULL = unlimited |
| max_downloads_per_window, window_seconds | e.g. 5 per 86400 |
| public_token_hash, public_token_enc | only for `public` mode |
| revoked_at, ended_reason | `expired`, `revoked`, `items_removed`, `limit_reached` |

When a link ends, for whatever reason, the encrypted token copies (`*_token_enc`) are
erased. Only the hashes remain, so the audit trail still works.

**share_link_items**: the items offered (one or many files, or a folder).

**share_recipients**: one row per person a link goes to. For `token` mode each row has its
own token, so access can be tracked and revoked per person.
| Column | Notes |
|--------|-------|
| share_link_id | |
| user_id | `guest` mode: the guest account; staff can also be recipients |
| email | `token` mode: plain email, no account |
| token_hash, token_enc | `token` mode |
| download_count, last_access_at, revoked_at | |

**guest_lists**, **guest_list_members**: named sets of guest users, e.g. "Acme Corp contacts". Sending to a list creates a recipient row per member, as it was when the link was sent.

**recipient_lists**, **recipient_list_entries**: named sets of email addresses with no
accounts, used for mass distribution. They can be imported from CSV.

## Incoming (receiving)

**upload_requests**
| Column | Notes |
|--------|-------|
| uuid, created_by | |
| target_space_id | must be an inbox space. A sensitive inbox allows only `guest` mode. |
| target_folder | a subfolder is created automatically per request (e.g. `2026-12-11 Acme tax docs`) |
| mode | `guest`, `token`, `public` (same meanings as share links) |
| expires_at, max_files, max_bytes_total, max_file_bytes, allowed_extensions | |
| notify_user_ids | who is emailed when files arrive |

**upload_recipients**: same shape as `share_recipients`.

## Records

**access_events**: one row per download or upload through a link, with recipient, item, IP,
user agent, bytes and result. This table is also used to count downloads per time window.

**audit_log**: append-only, written by the service layer.
| Column | Notes |
|--------|-------|
| occurred_at, actor_user_id, actor_type, ip | actor can be `system`, `cli`, `cron` |
| action | e.g. `share_link.create`, `item.delete`, `user.mfa.reset` |
| subject_type, subject_id | |
| details | JSON |
| prev_hash, row_hash | SHA3-256 hash chain that makes tampering detectable |

**mail_queue**: recipient, template, rendered subject and body, status, attempts, next_attempt_at, provider message ID.

**settings** and **module_settings**: key, JSON value, updated_by.

**schema_migrations**: version, applied_at, checksum.
