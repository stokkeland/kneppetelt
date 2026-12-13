---
title: Audit log and email
audience: admin
section: admin
order: 70
summary: Finding out who did what, checking the log is intact, and the mail queue.
---

# Audit log and email

## Audit log

Every change and sign-in is recorded:
- uploads, downloads through links, shares
- changes to users, groups, spaces and settings
- failed sign-ins

Each record says who did it, from which address, when, and to what. Passwords, codes and
tokens are never recorded.

Under **Administration → Audit log**, filter by:
- **Action:** a prefix, such as `user.` for all user changes or `auth.login` for sign-ins
- **Who**
- **Subject** and **Subject id**
- a date range

**Export CSV** downloads the filtered records, for example for an auditor.

### Integrity

The records are chained together with cryptographic hashes, like a ledger. Changing or
deleting any record breaks the chain.

**Check integrity** recomputes the whole chain. It reports *Integrity check passed* or the
first broken record. Run it now and then, and always after anything unusual on the server.
Records older than the retention period (2 years by default) are removed in a way that
leaves the rest of the chain checkable.

## Email

**Administration → Email** shows:
- emails waiting to be sent, and failed emails from the last 7 days
- recent emails, with the number of attempts and the last error

Emails are sent by the scheduled task every minute and retried if the mail service fails.

- **Send me a test email** checks the whole path to your inbox.
- A warning shows while the mail driver is *log*. Then nothing is really sent; the emails
  are written to a file on the server for testing.

Common problems:
- the sender address is not on a domain verified with Resend or SendGrid
- the API key lacks the permission to send

The error column shows what the service answered.
