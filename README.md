# Kneppetelt

Self-hosted file sharing and receiving for small businesses.

Kneppetelt lets a business send files to staff, clients and the public, and receive files
from them, through expiring links that never reveal where the files are stored. It runs on
a single Ubuntu server under Apache, installs with `git clone`, and upgrades with `git pull`.

> **Status: early development.** Phases 0-6 are built:
> - local accounts, with a second sign-in step by authenticator app or emailed code
> - an admin area
> - email through Resend or SendGrid
> - a tamper-evident audit log
> - the `bin/kneppetelt` tool
> - spaces on local or Azure Blob storage, with groups and roles
> - a file browser for staff, with resumable uploads and ClamAV scanning
> - sharing with outsiders: sign-in guest links, personal links, public links, with limits
> - receiving files from outsiders: upload requests into inbox spaces, with receipts
> - sign-in with Microsoft Entra ID, automatic accounts by domain, and break-glass accounts
> - personal API tokens, and command-line equivalents of the main admin and staff actions
>
> All roadmap phases are built; version 1.0 has not been tagged yet. The design, its history and the
> decisions behind it are in [docs/design.md](docs/design.md). Progress is in
> [CHANGELOG.md](CHANGELOG.md).

## Features

- **Sharing with anyone, at the right level of trust**
  - Staff share with other staff through groups and shared spaces.
  - Sensitive files go to authenticated guests, who log in with MFA.
  - Non-sensitive files go to individuals through personal links, or to many people at
    once through recipient lists or a single public link.
- **Receiving files.** Staff send upload requests to guests or the public, and the files
  land in a dedicated inbox.
- **Limits on every link.** Each link expires (30 days by default) and can cap downloads,
  in total or per time period.
- **Classification.** Spaces and files are *standard* or *sensitive*. Sensitive content
  always requires login, expires sooner, and can never be moved into a standard space.
- **Authentication**
  - Local accounts with mandatory MFA (authenticator app or emailed code).
  - Microsoft Entra ID single sign-on, with optional automatic accounts for chosen domains.
  - Staff can be required to use Entra once setup is complete.
- **Storage** on a local disk or in Azure Blob Storage. Every file passes through the app,
  so the storage stays hidden.
- **Virus scanning** of every upload with ClamAV, and per-space storage quotas.
- **Email** through Resend or SendGrid.
- **Audit log** of every action, made tamper-evident with a hash chain.
- **Modular.** Features, login methods, storage backends and email providers can each be
  switched on or off.
- **Light and dark themes**, plus custom CSS and branding.
- **Command-line tool** that can do everything the admin UI can, plus maintenance tasks
  run by cron.
- **File expiry.** Files expire after 60 days by default, with warnings first. Spaces and
  people can choose longer, or never.
- **Post-quantum ready.** HTTPS uses hybrid ML-KEM key exchange, and the app protects data
  with symmetric cryptography only.

## Requirements

- Ubuntu 26.04 or newer
- Apache httpd 2.4 with PHP-FPM, PHP 8.4 or newer
- MariaDB
- ClamAV (`clamav-daemon`, `clamav-freshclam`)
- An account with Resend or SendGrid for email
- Optional: Microsoft Entra ID, Azure Blob Storage

## Installing

See [INSTALL.md](INSTALL.md) for a step-by-step installation on Ubuntu: packages,
Apache, TLS, the database, ClamAV, permissions, cron, email, backups and upgrades.

## Not for regulated or classified data

Files can be classified *sensitive*, which adds stricter sharing rules and limits.
However, Kneppetelt is **not** designed or certified for:
- classified information
- data that must meet regulatory standards, such as protected health information (PHI)
  under HIPAA, payment card data under PCI DSS, or similar

Use purpose-built systems for such information. Do not store PHI or other regulated data
in Kneppetelt unless your compliance and security officers have approved it.

## Documentation

| Document | Contents |
|----------|----------|
| [Design](docs/design.md) | History, principles, architecture, access and classification rules, security, and the decisions behind them |
| [INSTALL.md](INSTALL.md) | Installing on Ubuntu with Apache, MariaDB and ClamAV |
| [Entra ID setup](docs/entra-id-setup.md) | Single sign-on with Microsoft Entra ID, automatic accounts, break-glass |
| [User guide](docs/help/README.md) | How to use the website, for visitors, guests, staff and administrators. The site shows these pages under **Help**. |
| [Command-line guide](docs/cli/README.md) | `bin/kneppetelt` for operators, administrators and scripts; API tokens and `/api` |

## License

Copyright © J.T. Stokkeland.
<https://github.com/stokkeland/kneppetelt>

Licensed under the GNU Affero General Public License v3.0. See [LICENSE](LICENSE).
