---
title: Users
audience: admin
section: admin
order: 20
summary: Inviting staff and admins, disabling, unlocking and resetting sign-in codes.
---

# Users

**Administration → Users** lists every account: administrators, staff and guests. Search by
name or email, or filter by type and status. Select a user to see the details and actions.

## Kinds of accounts

| Type | Who |
|------|-----|
| **Administrator** | Full control. Keep this to a few people. |
| **Staff** | Employees. Their access to files comes from their groups. |
| **Guest** | People outside the business, invited by group managers under **Guests**. They only see what is shared with them. |

Admin rights are only ever given by hand, here or with the command-line tool. No setting,
group or single sign-on rule can make someone an administrator.

## Invite a user

1. Select **New user**.
2. Enter the email address (it is also the username), name and type.
3. Select **Create and send invitation**.

The person gets an email to choose a password. The link works for 72 hours; use **Send
invitation again** if it expires. If the business uses Microsoft sign-in, the person can
sign in that way instead, without a password.

## Actions on a user

| Action | When to use it |
|--------|----------------|
| **Save** (name, type) | Correct a name; promote staff to administrator or back. The last active administrator cannot be demoted. |
| **Disable user** | Someone leaves. They are signed out at once, cannot sign in, and their API tokens stop working. Their files and links stay. |
| **Enable user** | Undo a disable. |
| **Unlock** | Someone locked themselves out with wrong passwords or codes. |
| **Reset sign-in codes** | Someone lost their phone and recovery codes. Their authenticator app, recovery codes and remembered devices are removed; they get codes by email until they set up a new app. They are told by email. |
| **Send invitation again** | The invitation expired or was lost. |
| **Unlink** (under Single sign-on) | The person's Microsoft account was linked to the wrong user. The next sign-in matches by email again. |

**Show this user's audit log** lists everything the person did, and everything done to
their account.

## Emergency (break-glass) accounts

An **emergency account** is an administrator that can still sign in with a password after
staff are required to use Microsoft sign-in, for example during an outage. Emergency
accounts:
- can only be created on the server with the command-line tool
- need a long password and an authenticator app
- send every administrator an email each time they sign in

See [Sign-in and emergency accounts](admin-sign-in.md).
