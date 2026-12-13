---
title: API tokens for scripts
audience: staff
section: basics
order: 40
summary: Personal tokens for the command-line tool and automated uploads.
---

# API tokens for scripts

An API token lets a script act as you, for example a nightly job that uploads a report.
Most people never need one.

## Make a token

1. Go to **My account**, then **API tokens**.
2. Give the token a name that says what uses it, such as "Nightly export".
3. Choose the access:
   - **Read only:** look, but change nothing.
   - **Read and change:** upload, share, and so on.
4. Choose how many days it stays valid (at most 365), and select **Create token**.
5. Copy the token straight away. It starts with `knp_` and is shown **only once**.

## Keep it safe

- A token can do everything you can do. Store it like a password, never in an email or a
  shared document.
- When a script is retired, or a token may have leaked, select **Revoke** next to it. It
  stops working at once.
- Tokens stop working when they expire, or when your account is disabled.

Your administrator has the technical guide for using tokens with the command-line tool and
the API.
