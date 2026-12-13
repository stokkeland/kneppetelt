# 09: Decisions and Open Questions

Parts A and B record the decisions from the first two reviews (2026-12-12). The owner's answer is
quoted as given, and the last column says where the plan was updated.

## Part A: Decisions (round 1)

### Platform

| # | Question | Answer | Applied in |
|---|----------|--------|------------|
| 1 | Language: PHP 8.4+? | "Yes" | [02](02-architecture.md) |
| 2 | MariaDB only, or MariaDB plus SQLite? | "MariaDB Only" | [02](02-architecture.md) |
| 3 | Composer at upgrade time, or commit `vendor/`? | "Commit vendor so use pure git pull" | [02](02-architecture.md), [07](07-operations.md) |
| 4 | Support subdirectory installs as well as a domain root? | "yes support both" | [02](02-architecture.md#domain-root-or-subdirectory), [04](04-auth-and-access.md) (cookies) |

### Access model

| # | Question | Answer | Applied in |
|---|----------|--------|------------|
| 5 | Role on group membership (A) or on space grant (B)? | "A as proposed" | [04](04-auth-and-access.md#authorization-model) |
| 6 | Can `viewer` download? | "as proposed, list and download" | [04](04-auth-and-access.md) |
| 7 | Can contributors invite new guests? | "As proposed, managers and admin only" | [04](04-auth-and-access.md) |
| 8 | Who sponsors a guest? | "yes, a group" | [03](03-data-model.md), [04](04-auth-and-access.md) |
| 9 | Can staff be recipients of share links? | "yes as proposed" | [05](05-sharing-and-receiving.md) |
| 10 | Mass distribution: personal tokens by default, public link as the alternative? | "yes as proposed" | [05](05-sharing-and-receiving.md) |

### Authentication

| # | Question | Answer | Applied in |
|---|----------|--------|------------|
| 11 | Guest login: password + MFA, or passwordless? | "as proposed" (password + email code) | [04](04-auth-and-access.md) |
| 12 | Entra just-in-time provisioning in v1? | "Yes, let us include this, and can we include that if configured, anyone from specific domains will get an account automatically, some default group/access perhaps?" | [03](03-data-model.md) `provisioning_rules`, [04](04-auth-and-access.md#just-in-time-provisioning-in-v1) |
| 13 | Break-glass local admins after SSO is enforced? | "Yes, password requirement should be significant for this one" | [04](04-auth-and-access.md#enforcing-a-corp-login-method): 20+ chars, TOTP only |

### Sharing and receiving

| # | Question | Answer | Applied in |
|---|----------|--------|------------|
| 14 | Can a link never expire? | "As proposed" (no; maximum 365 days) | [05](05-sharing-and-receiving.md) |
| 15 | Re-viewable link tokens on by default? | "yes, as long as they have a time limit" | [06](06-security.md): encrypted copy erased when the link ends |
| 16 | Shared file deleted or replaced? | "as proposed, expire it" | [05](05-sharing-and-receiving.md#when-shared-files-are-deleted-or-replaced) |
| 17 | Move from inbox to share space? | "yes" | [05](05-sharing-and-receiving.md) |
| 18 | ClamAV in v1? | "yes - please have docs include what packages are needed" | [05](05-sharing-and-receiving.md), [07](07-operations.md#install-target-experience), [08](08-roadmap.md) (phase 2) |
| 19 | Per-space quotas in v1? | "yes, configurable - and default max 20GB." | [03](03-data-model.md), [05](05-sharing-and-receiving.md#quotas) |

### Misc

| # | Question | Answer | Applied in |
|---|----------|--------|------------|
| 20 | UI languages? | "english only for now" | [01](01-overview-and-goals.md) |
| 21 | Upload size target? | "As proposed" (10 GB, chunked) | [05](05-sharing-and-receiving.md) |
| 22 | Configurable product name? | "As proposed" | [02](02-architecture.md#theming) |

### New requirement from the owner

> "We should have file and space classification setting, like non-sensitive and sensitive
> perhaps? and not allow copy between, and auth always required for sensitive content -
> stricter expiry perhaps?"

This was designed as two levels, `standard` and `sensitive`. See
[05: Classification](05-sharing-and-receiving.md#classification), with the related changes
in [01](01-overview-and-goals.md), [03](03-data-model.md), [04](04-auth-and-access.md),
[06](06-security.md) and [08](08-roadmap.md).

## Part B: Decisions (round 2)

These questions came from the classification feature and from answer 12.

| # | Question | Answer | Applied in |
|---|----------|--------|------------|
| 23 | Copying between classifications: which direction? | "yes standard to sensitive is ok". Standard → sensitive is allowed (the item becomes sensitive); sensitive → standard is always refused. | [05](05-sharing-and-receiving.md#movement-rules) |
| 24 | Does "auth required" for sensitive content mean a guest account? | "yes as proposed". Only `guest` mode; token + emailed code is not accepted. | [05](05-sharing-and-receiving.md#classification) |
| 25 | Sensitive limits: 7-day default lifetime, 30-day maximum, no file names in email; download limit? | "looks good but let us use max 5 downloads max" | [05](05-sharing-and-receiving.md#classification): at most 5 downloads per recipient by default |
| 26 | Files too large to virus-scan (over 4 GB)? | "as proposed". Allowed in standard spaces, marked "not scanned"; refused in sensitive spaces. | [05](05-sharing-and-receiving.md#upload-safety) |
| 27 | Automatic accounts from domain rules: staff only, admin by manual assignment or Entra app role? | "admin role should ONLY be assigned manually in this app." | [03](03-data-model.md), [04](04-auth-and-access.md#just-in-time-provisioning-in-v1), [06](06-security.md): no Entra app-role mapping |

## Part C: Owner requests (round 3, after the first install)

| Request | Decision | Applied in |
|---------|----------|------------|
| Option to hide the footer ("Powered by", copyright) | Setting `layout.show_footer` (on by default). When off, the notice stays in the page source as an HTML comment. | Settings page, `templates/layout.php` |
| Theme picker in the header instead of the footer | Moved to the right of the header, for everyone. | `templates/layout.php` |
| `check` failed with "Front page: HTTP 303" | Was a bug in `check`: the front page redirects to `/login` since phase 1. It now tests `/login`. | `SystemCheck` |
| Be time-zone agnostic: UTC on the system, local time for users | Everything in UTC; dates shown in the user's chosen zone or the browser's; `check` reports clocks and zones. | [02](02-architecture.md#time-and-time-zones) |

Note on the footer: the copyright holder may hide it. For anyone else running a modified
copy for network users, the AGPL-3.0 requires offering them the source; the HTML comment
alone may not be enough there.

## Open questions

None at the moment. New questions that come up during the build will be added here.
