---
title: Settings and modules
audience: admin
section: admin
order: 50
summary: What each group of settings controls, and switching features on or off.
---

# Settings and modules

## Settings

**Administration → Settings** holds the options admins can change while the system runs.
Each setting has a short explanation below it.

| Group | Main settings |
|-------|---------------|
| **General** | Product name (shown in the header, emails and authenticator apps); whether to show the page footer; which themes people may choose, and the default theme. |
| **Security** | Second sign-in step for guests; minimum password length; lockout after failed attempts; how many days a device may skip the sign-in code after "remember this device" (0 turns it off); idle timeouts for staff and guests; maximum session length; sign-in methods for staff (password and/or Microsoft); emergency-account password length and allowed addresses. |
| **Sharing** | Default and longest link lifetime for standard and sensitive files; downloads per person for sensitive files; whether senders may copy links again later. Also whether **uploads must come from identified people** (on by default). Turn it off to let staff create upload requests with one link for anyone. |
| **Email** | Mail service (Resend, SendGrid, or a log file for testing); sender address and name; API keys (stored encrypted, never shown again). |
| **Retention** | How long files last before they expire (60 days by default; 0 = never), how many days before that people are warned, and how long to keep audit records, deleted files in the trash, and link activity. Also when empty folders in inboxes are removed (after 7 days by default; 0 = never). |

Settings changed here are stored in the database, and they override the server's
configuration file. Every change is recorded in the audit log with the old and new value.
Secrets are only recorded as "changed".

> The server operator can see where each value comes from with
> `bin/kneppetelt settings:list`: **S** = set here, **L** = the server's configuration file,
> **D** = the built-in default.

## Modules

**Administration → Modules** switches whole features on or off:

| Module | When off |
|--------|----------|
| **Sharing** | Share links stop working, and the sharing pages disappear. Links are not deleted; they work again when sharing is turned back on (if not expired). |
| **Receiving** | Upload request links stop working, and the Requests pages disappear. |
| **Virus scanner** | New files are not scanned. Only for testing: leave it on. |
| **Storage and mail drivers** | That kind of storage or email service cannot be used. |
| **Local accounts** | Always on: guests and emergency accounts sign in with them. |

The server operator can turn modules off for good in the configuration file. Such modules
show as *Disabled by the server operator* and cannot be turned on here.
