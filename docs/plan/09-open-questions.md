# 09: Decisions and Open Questions

Part A records the decisions from the first review (2026-12-12). The owner's answer is
quoted as given, and the last column says where the plan was updated. Part B lists the new
questions raised by those answers.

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

## Part B: Open questions (round 2)

These come from the classification feature and answer 12. Each has a proposed default
that the plan already assumes.

23. **Copying between classifications, in which direction?** You wrote "not allow copy
    between". The plan **refuses sensitive → standard** and **allows standard → sensitive**,
    where the copied item becomes sensitive. Allowing that direction is what lets a file
    received in a standard inbox be filed into a sensitive space, and it cannot leak
    anything. Should both directions be blocked instead?

    -

24. **Does "auth required" for sensitive content mean a guest account?** Proposed: yes.
    Sensitive content allows only `guest` mode (account + password + MFA). The lighter
    *token + emailed code* option is **not** accepted for sensitive content.

    -

25. **Sensitive limits.** Proposed defaults: link lifetime of 7 days (maximum 30), a
    per-recipient limit of 10 downloads, and emails without file names. Do these numbers
    look right?

    -

26. **Files too large to virus-scan** (clamd's limit is 4 GB, but uploads go up to 10 GB).
    Proposed: allow them in standard spaces, marked "not scanned", and refuse them in
    sensitive spaces. Alternatives are to refuse them everywhere, or to lower the upload
    limit to 4 GB.

    -

27. **Automatic accounts from domain rules.** Proposed: they are always created as
    **staff**. Admin rights come only from manual assignment or the Entra app role
    `Kneppetelt.Admin`. Is that right?

    -
