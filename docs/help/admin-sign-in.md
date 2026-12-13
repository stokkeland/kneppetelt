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
2. Create a client secret, and copy its **value**.
3. Under **Sign-in → Add Entra ID**, enter the Directory (tenant) ID, the Application
   (client) ID and the secret, tick **Enabled**, and save.
4. Test with a work account whose email matches an existing user here.

The first time someone signs in, their Microsoft account is linked to the user with the
same email address. After that the link holds even if their email changes in Microsoft.

> Client secrets expire, after 24 months at most. Add a new secret in Entra and paste it
> here before the old one expires, or nobody can sign in with Microsoft.

## Automatic accounts

Without rules, only people who already have a user here can sign in. An **automatic
account rule** creates a **staff** account the first time someone from a listed domain
signs in:

- **Domains:** for example `example.com`. They are matched against the Microsoft user
  name (UPN), never the editable email field.
- **Entra group** (optional): the person must also be in this Microsoft security group.
- **Groups to join:** the groups and roles the new account gets.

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

Guests keep signing in with passwords either way.
