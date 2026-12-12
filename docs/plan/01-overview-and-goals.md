# 01: Overview and Goals

## What Kneppetelt is

A self-hosted web application through which a small business sends files to, and receives
files from, staff, clients and the public. It runs on one Ubuntu server under Apache httpd,
installs with `git clone`, and keeps every external party away from the underlying storage.

## Objectives (from the [original requirements](00-original-requirements.md))

1. Staff share any type of file with other staff.
2. Staff share sensitive files with **authenticated** outsiders.
3. Staff share non-sensitive files with individuals.
4. Staff mass-share non-sensitive files.
5. Staff let guests or other staff upload files to them.
6. Every share or upload request goes out by email with its specific link.
7. Every operation is written to an audit log.
8. Every share or upload allowance expires (default 30 days). Guest and public links can
   also cap downloads, both in total and per time period.
9. Spaces and files carry a **classification** (standard or sensitive). Sensitive content
   always requires login, has stricter expiry, and cannot be copied or moved into standard
   spaces. (Added after the first review; see [05](05-sharing-and-receiving.md#classification).)

## Guiding principles

- **Deploy by `git clone`.** The repository root is the Apache web root, at a domain root
  or in a subdirectory. There is no build step, no Composer or Node toolchain on the server,
  and no container requirement. Upgrading is `git pull` followed by one `upgrade` command.
- **English only for now.** User-facing text goes through one translation helper, so
  adding languages later does not mean rewriting templates.
- **Deny by default.** `.htaccess` blocks every file except the front controller and the
  public asset folders. Users get only what a permission grants.
- **Modular.** Authentication providers, storage drivers, mail transports and features are
  modules behind small interfaces. Whether a module exists is decided by code and config.
  Whether it is switched on is a database setting an admin can change.
- **The storage backend stays hidden.** Every byte passes through the application, so no
  storage path, filename or Azure URL ever reaches a guest.
- **The CLI can do what the UI does.** Every admin and staff action can be scripted.
- **Use boring dependencies.** Use what Ubuntu ships: PHP, MariaDB, Apache, OpenSSL and
  libsodium. Keep third-party libraries few and pinned.

## User types

| Type | Authenticates with | Can browse spaces? | Typical use |
|------|--------------------|--------------------|-------------|
| **Admin** (corp) | Entra ID, or local account with MFA | Yes, all | Manage users, groups, spaces, settings |
| **Staff** (corp) | Entra ID, or local account with MFA | Yes, as granted by groups | Share and request files |
| **Guest** (authenticated) | Local account, MFA mandatory by default | No | Client or customer receiving confidential files |
| **Token recipient** | Possession of a unique emailed link | No | One person getting a file without an account |
| **Public** | Possession of a shared link | No | Anyone the link is passed to; mass distribution |

Guests, token recipients and public users never browse. They reach individual links only.

## Terminology

These terms are used throughout the plan. They can be renamed before implementation starts.

| Term | Meaning |
|------|---------|
| **Storage** | A configured backend: a local path or an Azure Blob container. |
| **Space** | A folder root inside a storage, created by an admin. Two spaces never overlap. A space is either a *share space* (outgoing and internal files) or an *inbox space* (incoming uploads). |
| **Item** | A file (or folder) in a space, recorded in the database. |
| **Classification** | How sensitive a space or item is: `standard` or `sensitive`. An item can be raised above its space's level but never lowered below it. |
| **Group** | A set of corp users. Members have a role in the group, and the group is granted access to spaces. |
| **Guest list** | A named set of guest users, such as everyone at one client company. |
| **Recipient list** | A named set of email addresses with no accounts, used for mass distribution. |
| **Share link** | An outgoing grant: one or more items, offered to recipients for a limited time. |
| **Upload request** | An incoming grant: permission to upload into an inbox space for a limited time. |
| **Token** | The unguessable random string in a share-link or upload-request URL. |
