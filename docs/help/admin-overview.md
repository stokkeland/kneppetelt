---
title: Administration overview
audience: admin
section: admin
order: 10
summary: What administrators do, and a checklist for a new installation.
---

# Administration overview

Administrators set up storage and spaces, manage people and groups, choose settings, and
keep an eye on the audit log. Everything is under **Administration**, with these tabs:

| Tab | For |
|-----|-----|
| **Overview** | Counts of users, emails waiting and failed emails, scheduled tasks, and the installed version. |
| **Users** | Staff and admin accounts. See [Users](admin-users.md). |
| **Groups** | Who belongs together, and who manages the group. See [Groups](admin-groups.md). |
| **Spaces** | File areas and who may use them. See [Storage and spaces](admin-storage-spaces.md). |
| **Storage** | Where file contents are kept: a folder on the server or Azure Blob. |
| **Sign-in** | Microsoft Entra ID single sign-on. See [Sign-in and emergency accounts](admin-sign-in.md). |
| **Settings** | Product name, security, sharing limits, email, retention. See [Settings and modules](admin-settings.md). |
| **Modules** | Turn features on or off. |
| **Audit log** | Every change and sign-in, tamper-evident. See [Audit log and email](admin-audit-email.md). |
| **Email** | The outgoing mail queue and a test email. |

Administrators can open every space, and each admin action is recorded in the audit log
under the admin's name.

## Checklist for a new installation

Before creating spaces and groups, read
[Planning spaces, groups and storage](admin-planning.md): short names and storage choices
cannot be changed later.

1. **Email:** under **Settings → Email**:
   - choose Resend or SendGrid
   - enter the API key and the sender address
   - send yourself a test from **Email**

   Until this is done, invitations and codes are only written to a log file on the server.
2. **Storage:** add a local folder or an Azure container under **Storage**.
3. **Groups:** create groups, for example by department.
4. **Spaces:** create spaces, then give groups access on each space's page, each
   with a role there. Make at least
   one **inbox** space if people outside will send you files.
5. **Users:** invite staff under **Users → New user**, then add them to groups.
6. **Product name** and **themes** under **Settings → General**, if you want your company
   name in the header, emails and authenticator apps.
7. Optional: **Sign-in** for Microsoft Entra ID.

The server operator should also check that `bin/kneppetelt check` reports no failures.
