# Changelog

All notable changes to Kneppetelt are recorded here. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and versions follow
[Semantic Versioning](https://semver.org/).

Read the notes for every version you pass before upgrading: anything that needs doing by
hand is listed under **Upgrading**.

## [Unreleased]

## [1.0.0] - 2026-12-15

The first release. The change-by-change record of its development is in the git history of
this file.

### Sharing files

- **Three kinds of link:** people who sign in, personal links by email, and one link for
  anyone (not recommended).
- **Email confirmation:** recipients of personal links confirm a code sent to their address,
  so a forwarded link is useless to others. On by default for new links made on the website.
- **Limits:** expiry date, and downloads per person, in total and per period. Public links can
  have a passphrase.
- **My links:** copy, send again, extend or stop a link, or one person's link, and see who
  downloaded.
- **Guests**, managed by a group, with guest lists; and recipient lists, shared by all staff.
- **Address suggestions** while typing, showing only people the user may know.

### Receiving files

- **Upload requests** into inbox spaces, for named guests or email recipients, with the same
  email confirmation. One link for anyone is possible if an administrator allows it.
- Limits on file count, sizes and types, resumable uploads, receipts with SHA-256 checksums,
  and a notice to the requester.
- **SFTP:** spaces can pick up files delivered outside the app.

### Spaces and files

- **Spaces** on local disk or in Azure Blob Storage, with quotas and warnings.
- **Groups** get a role in each space: manager, contributor, sharer, viewer or own files only.
  The strongest role wins for people in several groups.
- **File browser** with folders, move, copy, trash and resumable uploads up to 10 GB.
- **Sensitive files:** shared only with people who sign in, for a shorter time, and never moved
  to a standard place. Emails do not name them.
- **File expiry:** 60 days by default, with a warning first. Spaces and people can choose
  longer, or never.
- **Virus scanning** with ClamAV. No file can be downloaded before its scan.

### Signing in

- Local accounts with a second step: an authenticator app or an emailed code, recovery codes,
  and "remember this device".
- **Microsoft Entra ID** with a certificate or a client secret, automatic accounts by domain
  and group, and the option to require it for staff.
- **Break-glass accounts** for outages. The password form can be limited to chosen addresses.

### Administration and security

- Admin pages for users, groups, spaces, storage, sign-in, settings, modules, email and audit.
- **Audit log** with a hash chain that shows tampering.
- **Email** through Resend or SendGrid.
- Automatic clean-up of expired files, links, requests, old records and empty inbox folders.
- **`bin/kneppetelt`:** install, upgrade, check, cron, and the main admin and staff actions.
  Personal API tokens for scripts.
- Light and dark themes, custom CSS, and pages that work on a phone.
- Guides for users (shown under **Help**), administrators and server operators.

> **Not for regulated or classified data.** The *sensitive* classification adds stricter
> sharing rules. It does not make the application suitable for health information (HIPAA),
> card data (PCI DSS) or classified material.

### Upgrading

New installations need nothing from this section. If you ran a development version, run
`bin/kneppetelt upgrade --backup` as usual. Depending on how old it was:

- **File expiry** (migration `0012`): files that already exist expire 60 days after the
  upgrade. To keep a space's files forever, run
  `bin/kneppetelt space:expiry SLUG never --existing`.
- **Roles per space** (migrations `0013`–`0015`): nobody's access changes, but a group whose
  members had different roles is split, for example into "Accounting" and "Accounting –
  Managers". The audit log lists this as `group.roles_converted`. Review
  **Administration → Groups** afterwards.
- **Scripts:** `space:grant SLUG GROUP ROLE` now needs a role, and
  `group:add-member GROUP EMAIL [member|manager]` no longer takes file roles.

[Unreleased]: https://github.com/stokkeland/kneppetelt/compare/v1.0.0...HEAD
[1.0.0]: https://github.com/stokkeland/kneppetelt/releases/tag/v1.0.0
