# Signing in with Microsoft Entra ID

This guide connects Kneppetelt to Microsoft Entra ID (formerly Azure Active Directory), so
admins and staff sign in with their work account. Guests always sign in with a Kneppetelt
password, whatever you set here.

You need:
- a Kneppetelt admin account
- an Entra role that can register applications, such as Application Administrator or Cloud
  Application Administrator
- the site address users open, for example `https://files.example.com`

## How it works

Kneppetelt uses **OpenID Connect**, the sign-in layer of OAuth 2.0:
- the authorization-code flow with **PKCE**
- as a **confidential client** (a "Web" app registration)
- for a **single tenant**

1. Someone selects **Sign in with Microsoft**. Kneppetelt sends the browser to Microsoft.
2. Microsoft handles the password, MFA and Conditional Access, then sends the browser back
   with a one-time code.
3. Kneppetelt exchanges the code for an **ID token**, proving its own identity to Microsoft
   with a **certificate** (recommended) or a client secret.
4. It checks the token's signature, tenant, audience and lifetime, then signs the person
   in.

Kneppetelt reads only the ID token. It asks for no Microsoft Graph data, and never sees
passwords. It does not ask for its own second step after an Entra sign-in.

**Certificate or secret?** Both prove that a token request comes from Kneppetelt.
- **Certificate (recommended):**
  - Kneppetelt makes a key pair itself. You upload only the **public certificate** to
    Entra.
  - The private key never leaves the server and is stored encrypted.
  - Each sign-in sends a short-lived signed assertion, not a reusable password.
- **Client secret:** a password created in Entra and pasted into Kneppetelt. It is simpler,
  but the secret travels with every token request, and secrets can be copied.

SAML (federation metadata XML) is not supported. OpenID Connect gives the same single
sign-on with less to go wrong.

## 1. Register the application

1. In the [Microsoft Entra admin center](https://entra.microsoft.com), go to
   **Entra ID → App registrations → New registration**.

   > Microsoft renames and moves these menus from time to time. If a path in this guide does
   > not match, use the search box at the top of the admin center (for example *App
   > registrations* or *Enterprise apps*).
2. **Name:** for example `Kneppetelt`. Users see it on Microsoft's sign-in and consent
   pages.
3. **Supported account types:** *Accounts in this organizational directory only (Single
   tenant)*. Kneppetelt refuses tokens from any other tenant.
4. **Redirect URI:** choose platform **Web** and enter
   `https://files.example.com/login/sso/callback`, using your own address. If Kneppetelt runs
   in a subdirectory, include it, as in `https://example.com/files/login/sso/callback`. The
   exact value is shown in Kneppetelt under **Administration → Sign-in**, with a copy
   button. It must match character for character.
5. Select **Register**.

On the app's **Overview** page, note two values:
- **Application (client) ID**
- **Directory (tenant) ID**

### Authentication settings

Under **Manage → Authentication**:
- The **Web** platform lists the redirect URI above.
- Under **Implicit grant and hybrid flows**, leave **Access tokens** and **ID tokens**
  **unticked**. Kneppetelt uses the authorization-code flow, which does not need them.
- **Allow public client flows:** **No**.
- **Front-channel logout URL:** leave empty.

### API permissions

Under **Manage → API permissions**, the registration needs only the OpenID Connect
permissions of **Microsoft Graph**, all *Delegated*:
- `openid`
- `profile`
- `email`

A new registration lists `User.Read`; you may keep it or remove it, as Kneppetelt does not
use it. Select **Grant admin consent for <your organization>**, so users are not asked to
consent one by one.

### Optional: limit who can sign in

By default, anyone in the tenant can use the app. To limit it to certain people:
1. Under **Entra ID → Enterprise apps → Kneppetelt → Properties**, set **Assignment required?**
   to **Yes**.
2. Under **Users and groups**, add the users or groups who may sign in.

Others then get an error from Microsoft and never reach Kneppetelt. A Conditional Access
policy can also target this app, for example to require MFA or compliant devices.

## 2. Add the provider in Kneppetelt

1. Go to **Administration → Sign-in → Add Entra ID**.
2. Fill in:
   - **Button label:** shown as "Sign in with …" on the sign-in page
   - **Directory (tenant) ID** and **Application (client) ID:** from step 1
   - **How Kneppetelt proves itself to Entra:** **Certificate (recommended)**
3. Leave **Enabled** unticked for now, and select **Save**.

Kneppetelt creates a 3072-bit RSA key and a self-signed certificate, valid for 2 years, and
opens the provider's page. It shows:
- the certificate's **Thumbprint**
- its **Expires** date
- **Download certificate (.cer)**

## 3. Upload the certificate to Entra

1. On the provider's page in Kneppetelt, select **Download certificate (.cer)**. The file
   holds only the public certificate.
2. In Entra, open the app registration and go to **Certificates & secrets → Certificates →
   Upload certificate**.
3. Choose the `.cer` file, add a description such as "Kneppetelt 2026", and select **Add**.
4. Check that the **Thumbprint** Entra shows matches the one in Kneppetelt.

Then, in Kneppetelt, tick **Enabled** on the provider and save. The sign-in page now shows
the button.

### Using a client secret instead

1. In Entra: **Certificates & secrets → Client secrets → New client secret**. Choose an
   expiry; Microsoft allows at most 24 months.
2. Copy the secret's **Value** at once, not its ID. Entra shows it only once.
3. In Kneppetelt: choose **Client secret**, paste the value, tick **Enabled**, and save.

Kneppetelt does not know when a secret expires, so put a reminder in your calendar.

## 4. Token settings

Go to **Token configuration**, then **Add optional claim**. Choose token type **ID** and tick:
- `upn`: Kneppetelt matches domains against the user principal name. Without this claim it
  falls back to `preferred_username`, which is normally the UPN for work accounts.
- `email`: optional. It is used only to find an existing Kneppetelt account, and never to
  decide whether to create one, because users can edit this field in some tenants.

If Entra asks to also turn on the Microsoft Graph `email` permission, accept.

**Required if an automatic-account rule names an Entra group** (step 6). Entra does not send
groups by default, and without this claim nobody matches such a rule, even real members:
1. Select **Add groups claim**.
2. Tick **Security groups**. If the group is a Microsoft 365 group, tick **All groups** instead.
3. Under **ID**, keep **Group ID**.
4. Select **Add**, then sign in again. Only new sign-ins get the claim.

If a user belongs to more than 200 groups, Entra leaves the list out of the token
("groups overage"). Kneppetelt then refuses automatic account creation for that person
and records `groups_overage` in the audit log. Either create their account by hand, or
use **Groups assigned to the application** instead of **Security groups**:
1. Tick **Groups assigned to the application**.
2. Under **Entra ID → Enterprise apps → Kneppetelt → Users and groups**, assign the group.

## 5. Test

Sign out of Kneppetelt, then select **Sign in with …**. Use a work account whose email
address already belongs to a Kneppetelt admin or staff account. If it fails, the reason is
in **Administration → Audit log** under `auth.sso_failed`. See [Troubleshooting](#troubleshooting).

Who can sign in:
- **People who already have an account.** The UPN, or else the `email` claim, is matched
  against the Kneppetelt account's email address. After the first sign-in, the account is
  linked to the person's immutable Entra object ID, so later changes to their UPN or email
  do not break the link.
- **Invited users.** Someone invited but not yet signed in can sign in with Entra instead of
  setting a password.
- **Guests never.** An Entra account can never take over a guest account.
- **Disabled or locked accounts never.** Disabled accounts stay disabled.

To remove a link, open the user in **Administration → Users** and select **Unlink**.

## 6. Automatic accounts (optional)

Without a rule, only people who already have an account can sign in. Rules are set per
provider, under **Administration → Sign-in → Automatic accounts → Add a rule**. A rule
creates a **staff** account the first time someone matching it signs in, and adds it to the
groups you choose:

| Field | Meaning |
|-------|---------|
| Domains | `example.com, example.no`. Matched against the **UPN** domain. |
| Entra group | Optional. The object ID of a security group the person must also be in (**Entra ID → Groups →** the group → **Object ID**). Needs the groups claim (step 4). |
| Groups to join | Kneppetelt groups the new account joins, as member or group manager. What a group may do is set on each space's page. |
| Priority | Rules are tried from the lowest number. The first match wins. |

To change a rule later, select **Edit** next to it. This affects new accounts only.

Safeguards:
- Rules only ever create **staff**. Admin rights are only ever given by hand, by an admin
  in **Administration → Users**. No Entra role, group or claim can make someone an admin here.
- The token must come from your tenant, so a guest account in your tenant with an outside
  UPN never matches your domain.
- Every automatic account is audited and emailed to all admins.

## 7. Renewing the certificate

Certificates expire after 2 years. Kneppetelt warns you:
- **Emails:** every admin gets one 30, 14, 7, 3 and 1 day(s) before.
- **`check`:** `bin/kneppetelt check` warns in the last 30 days.
- **Sign-in page:** a badge appears on the **Sign-in** page.

Renew without downtime:
1. On the provider's page, select **Create a new certificate**. The new one waits; sign-in
   still uses the current one.
2. Download the new certificate and upload it to the app registration. Keep the old one in
   Entra for now.
3. In Kneppetelt, select **Switch to the new certificate**.
4. In Entra, delete the old certificate.

Renew earlier if the server may have been compromised. Entra stops accepting the old key
as soon as its certificate is deleted there.

## 8. Require single sign-on

Once everyone can sign in with Entra:

1. Create at least one **break-glass** account, so an Entra or Microsoft 365 outage cannot
   lock you out:

   ```bash
   sudo -u www-data php bin/kneppetelt user:create --break-glass --totp --email=emergency@example.com --name="Emergency admin"
   ```

   Break-glass accounts:
   - are admins
   - need a password of at least 20 characters (setting `auth.break_glass.min_length`, at
     least 16)
   - must use an authenticator app; emailed codes are not accepted
   - send an email to every admin each time they sign in

   An ordinary admin account does not count, even if it has a password: from step 3 on, its
   password is refused. Make a separate account, with an email address that is not a
   Microsoft work account in your tenant, and test it before step 3.

   Keep the password and the authenticator in a safe place, such as a sealed envelope or a
   password manager shared by two people.
2. Recommended: in **Administration → Settings**, set **Break-glass allowed addresses** to your
   office ranges, for example `203.0.113.0/24`. This also hides the password form from
   everyone else (see below). Emergency accounts then work only from these addresses, so
   include one you can still reach during an outage.
3. In **Administration → Settings → Sign-in methods for admins and staff**, untick `local`. You can
   do this only while an Entra provider is enabled.

From then on, admins and staff who type a password are told to use single sign-on. The
exceptions are break-glass accounts and guests. The sign-in page shows the Microsoft button
and, depending on who is asking:

| Visitor | Password sign-in |
|---------|------------------|
| From a break-glass allowed address | The form is shown |
| From elsewhere, and there are guest accounts | A small link opens the form, because guests only have passwords |
| From elsewhere, and there are no guest accounts | Nothing: no form and no link |
| From anywhere, when no allowed addresses are set | A small link opens the form |

The address is the one Apache sees. Behind a reverse proxy, configure Apache's `mod_remoteip`
so that this is the visitor's address and not the proxy's.

If the last Entra provider is turned off, the form is shown to everyone again. Sessions that are already signed in last
until they time out, at most `session.absolute_hours`.

The same switch from the command line:

```bash
sudo -u www-data php bin/kneppetelt settings:set auth.corp.allowed_providers entra
```

To undo it, use `local,entra`.

## Troubleshooting

Failed sign-ins are recorded in **Administration → Audit log** as `auth.sso_failed`, with a reason:

| Reason | Meaning and fix |
|--------|-----------------|
| `token_exchange` | Entra refused the request. The details include the `AADSTS` error. **`AADSTS700027`**: the certificate is not uploaded to this app registration, or a different one is in use; compare the thumbprints. **`AADSTS700024`**: the assertion's time is off; check the server clock (`bin/kneppetelt check`). **`AADSTS7000215`**: wrong or expired client secret. **`AADSTS50011`**: the redirect URI does not match. |
| `no_certificate` | The provider is set to use a certificate but has none. Open it and create one. |
| `wrong_state`, `expired`, `no_pending_sign_in` | The sign-in took over 10 minutes, was started in another browser, or the session cookie was lost (check that `app.base_url` uses https and matches the address in the browser). |
| `wrong_tenant`, `wrong_issuer`, `wrong_audience` | The token came from another tenant or app. Check the tenant and client IDs. |
| `invalid_token`, `keys_unavailable` | The signature could not be checked, or the server cannot reach `login.microsoftonline.com`. Check outbound HTTPS and the server clock (`bin/kneppetelt check`). |
| `no_account` | No account and no matching rule. Create the user, or add a rule. |
| `not_corp` | The address belongs to a guest account. |
| `disabled`, `locked` | The Kneppetelt account is disabled or locked. |
| `no_groups_claim` | A rule matches the person's domain and names an Entra group, but the token holds no groups. Add the groups claim (step 4). If it is there, Entra found no groups of the chosen type for this person. |
| `not_in_group` | The token holds groups, but not the one in the rule. The details show the rule's group and how many groups were sent. Check that the rule has the group's **Object ID**, that the person is a member, and that the claim covers this type of group (step 4). |
| `groups_overage` | See the groups claim notes in step 4. |
| `provider_error` | Entra returned an error, for example `access_denied` when the user cancels or is not assigned to the app. |
