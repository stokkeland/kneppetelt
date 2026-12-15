---
title: Sign-in and emergency accounts
audience: admin
section: admin
order: 60
summary: Microsoft Entra ID sign-in, automatic accounts, requiring single sign-on.
---

# Sign-in and emergency accounts

## Microsoft Entra ID

Staff and administrators can sign in with their Microsoft work account. Microsoft then
handles passwords, multi-factor authentication and Conditional Access, and this site
does not ask for its own code. Guests always use a password here.

Setting it up has two parts:
- registering an app in the Microsoft Entra admin center
- adding it under **Administration → Sign-in**

The server operator has a step-by-step guide (`docs/entra-id-setup.md` in the source code).
In short:

1. In Entra, register a single-tenant app. Use the **Redirect URI** shown on the
   **Sign-in** page, with platform *Web*.
2. Under **Sign-in → Add Entra ID**:
   - Enter the Directory (tenant) ID and the Application (client) ID.
   - Choose **Certificate (recommended)**.
   - Save. Kneppetelt creates a key and certificate.
3. Select **Download certificate (.cer)**. In Entra, upload it under **Certificates &
   secrets → Certificates**, and check that the thumbprints match.
4. Tick **Enabled** and save.
5. Test with a work account whose email matches an existing user here.

A **client secret** also works instead of the certificate, but the certificate is safer:
the private key never leaves this server.

The first time someone signs in, their Microsoft account is linked to the user with the
same email address. After that the link holds even if their email changes in Microsoft.

> **Renewing the certificate.** Certificates last 2 years. Admins are emailed from 30 days
> before. To renew without interruption:
> 1. On the provider's page, select **Create a new certificate**, and upload it to Entra.
> 2. Select **Switch to the new certificate**.
> 3. Delete the old certificate in Entra.
>
> Client secrets expire too, after 24 months at most, and nobody warns you: keep a reminder.

## Automatic accounts

Without rules, only people who already have a user here can sign in. An **automatic
account rule** creates a **staff** account the first time someone from a listed domain
signs in:

- **Domains:** for example `example.com`. They are matched against the Microsoft user
  name (UPN), never the editable email field.
- **Entra group** (optional): the person must also be in this Microsoft security group.
  The app registration must send a groups claim, which Entra does not do by default.
- **Groups to join:** the groups the new account joins, as member or group manager.

Select **Edit** next to a rule to change it. Changes apply to accounts created from then on;
people who already have an account keep their groups. Deleting a group also removes it from
the rules.

Rules never create administrators, and every new account is emailed to all admins. A user
you disabled stays disabled, even if they match a rule.

## Requiring single sign-on

Once everyone signs in with Microsoft, you can turn off passwords for staff:
**Settings → Security → Sign-in methods for admins and staff**, untick `local`. This is
refused until a Microsoft provider is enabled.

Before you do, make sure there are **emergency (break-glass) accounts**, so an outage at
Microsoft cannot lock everyone out. The server operator creates them on the server. They:
- are administrators who may still use a password
- need a password of at least 20 characters and an authenticator app (codes by email are
  not accepted)
- email every administrator each time they sign in
- can be limited to the office's addresses under **Settings → Security**

Your own administrator account is not an emergency account, even if it has a password. Have
a separate one made.

The sign-in page then shows the password form only to the **Break-glass allowed addresses**
in **Settings → Security**. Everyone else sees just the Microsoft button, plus a small link
to the form if there are guest accounts or no allowed addresses are set.

Guests keep signing in with passwords either way.
