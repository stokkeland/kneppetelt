---
title: Requesting files from people outside
audience: staff
section: sharing
order: 40
summary: Upload requests: asking clients or partners to send you files safely.
---

# Requesting files from people outside

An **upload request** gives people outside a page where they can send you files: tax papers
from a client, or drawings from a supplier. Their files arrive in an **inbox** space.
Email attachments are no longer needed, and the size limits of email no longer apply.

To create a request you need upload rights in an inbox space. Without them, the
**Requests** page says so; ask an administrator.

> **Do not ask for regulated data.** Upload requests are not meant for protected health
> information (PHI), payment card data or other data under regulations such as HIPAA, even
> into a sensitive inbox, unless your compliance and security officers have approved it.

## Create a request

Go to **Requests** and select **Request files**.

| Field | Meaning |
|-------|---------|
| **Inbox** | The inbox space where the files arrive. Each request gets its own new folder there, named after the date and title, for example "2026-12-13 Tax documents". |
| **Who may upload** | **Email recipients:** each address gets a personal link. **Named guests:** people who sign in; the only choice for a sensitive inbox. **Anyone with the link:** one link to pass on. This choice only shows if an administrator allows it. |
| **Recipients must confirm a code** | For email recipients, ticked to begin with. The person types a code emailed to the address you entered before they can upload, so a forwarded link is useless to others. |
| **Title** | Shown to the people you ask, and used to name the folder. |
| **Message** | Optional instructions. |
| **Open for (days)** | When the request closes. |
| **Maximum number of files**, **Maximum size per file (MB)**, **Maximum total size (MB)** | Optional limits. The first and last count everything sent to the request, by everyone. Empty means no limit. |
| **Allowed file types** | Optional extensions, for example `pdf, docx, xlsx`. Other files are refused. |

The address fields suggest people while you type, as when
[sharing files](sharing-files.md#choose-the-kind-of-link).

Select **Create request**. Emails go out within a minute. For **Anyone with the link**,
copy the link from the request's page.

## When files arrive

- Each file is checked for viruses before anyone can open it.
- When the sender selects **I am done**, you get an email right away. Otherwise you get one
  email for each request, about 15 minutes after files arrive. For sensitive inboxes the
  email does not name the files.
- The sender can get a receipt listing each file with its SHA-256 checksum.
- Open the request under **Requests** to see what arrived, or select **Open folder** to go
  to the files.

The files belong to you, the requester. If your role in the inbox is *Own files only*, you
see the files from your own requests, and other people with that role do not.

## Afterwards

- **Extend** gives more time. This also reopens an expired request.
- **Close request** ends it early. A closed request cannot be reopened; create a new one.
- **Empty folders clean themselves up.** Once the files are moved or have expired and the
  request has ended, its empty folder goes to the trash in a weekly clean-up. Extending an
  expired request makes a new folder if needed.
- To work with the files elsewhere, move them to a share space with **Actions → Move**.
  The sensitive-file rules apply.

See [Sending files](sending-files.md) for what the other person sees.
