# 09: Open Questions

Each question has a **proposed default**, and the plan already assumes that default.
Confirm or change each one. Answered questions will move into the relevant document.

## Platform

1. **Language: PHP 8.4+?** Proposed: yes (see [02](02-architecture.md#technology-stack-proposed)).
   Python would need a WSGI server and a process manager.
2. **Database: MariaDB only, or MariaDB plus SQLite?** Proposed: MariaDB only in production,
   with portable SQL so SQLite can be added later for tests and small installs.
3. **Composer dependencies.** Proposed: commit `composer.lock`, and have `upgrade` run
   `composer install --no-dev`. Alternative: commit `vendor/`, so an upgrade is a pure
   `git pull` and the server needs no Composer.
4. **Subdirectory installs.** Must the app work under a path such as
   `https://example.com/files/`, or only at a domain root such as `https://files.example.com/`?
   Proposed: support both, using a `base_url` setting.

## Access model

5. **Role on the group membership (option A) or on the space grant (option B)?** Proposed: A,
   as the README suggests. See [04](04-auth-and-access.md#authorization-model).
6. **Can `viewer` download, or only list?** Proposed: list and download.
7. **Can contributors invite new guest users?** Or can only managers and admins create
   guests, leaving contributors to choose existing guests or use `token` mode for new
   addresses? Proposed: managers and admins only, as the README says.
8. **Who sponsors (owns) a guest?** Proposed: a group, so the group's managers manage the guest.
9. **Can staff be recipients of share links?** Proposed: yes, as login-required links.
   This is useful for staff outside the group that owns the space.
10. **Mass distribution:** recipient lists with personal tokens as the default, and a single
    public link as the alternative. Is that right?

## Authentication

11. **Guest login: password + MFA, or passwordless (emailed code only)?** Proposed:
    password + email code by default. Passwordless is easier for clients, but it is only
    a single factor (access to the mailbox).
12. **Entra just-in-time provisioning:** off by default. Should it be available at all in v1?
13. **Break-glass local admins** remain after SSO is enforced. Is that acceptable?

## Sharing and receiving

14. **Can a link be set to never expire?** Proposed: no. The maximum lifetime is configurable
    (for example 365 days), and the default is 30 days.
15. **Re-viewable link tokens** (stored encrypted) on by default? Proposed: yes.
16. **When a shared file is deleted or replaced:** does the link show "no longer available",
    or follow the newest version? Proposed: "no longer available". Versioning comes later.
17. **Inbox to share:** can staff move received files from an inbox space into a share space?
    Proposed: yes, for users who hold contributor rights on both spaces.
18. **Virus scanning (ClamAV):** is it wanted in v1?
19. **Quotas:** are per-space size quotas needed in v1?

## Misc

20. **UI language(s):** English only at first, with translations prepared?
21. **Upload size target:** the largest file size that must be supported (affects chunking
    and PHP limits). Proposed: 10 GB, using chunked uploads.
22. **Is the name "Kneppetelt" also the product name shown in the UI**, or should the
    product name be configurable through branding? Proposed: configurable, with Kneppetelt
    as the default.
