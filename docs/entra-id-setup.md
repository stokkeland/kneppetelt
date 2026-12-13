# Signing in with Microsoft Entra ID

This guide connects Kneppetelt to Microsoft Entra ID (formerly Azure Active Directory), so
admins and staff sign in with their work account. Guests always sign in with a Kneppetelt
password, whatever you set here.

You need:
- a Kneppetelt admin account
- an Entra role that can register applications, such as Application Administrator
- the site address users open, for example `https://files.example.com`

How it works: Kneppetelt uses the OpenID Connect authorization-code flow with PKCE, as a
confidential client with a client secret. Microsoft handles MFA and Conditional Access, so
Kneppetelt does not ask for a second step after an Entra sign-in. Kneppetelt reads only the
ID token. It asks for no Microsoft Graph permissions and never sees passwords.

## 1. Register the application in Entra

1. In the [Microsoft Entra admin center](https://entra.microsoft.com), go to
   **Identity → Applications → App registrations → New registration**.
2. **Name:** for example `Kneppetelt`.
3. **Supported account types:** *Accounts in this organizational directory only (Single tenant)*.
   Kneppetelt refuses tokens from any other tenant.
4. **Redirect URI:** choose platform **Web** and enter
   `https://files.example.com/login/sso/callback`, using your own address. If Kneppetelt
   runs in a subdirectory, include it, as in `https://example.com/files/login/sso/callback`.
   The exact value is shown in Kneppetelt under **Admin → Sign-in**. It must match
   character for character.
5. Select **Register**.

On the app's **Overview** page, copy two values:
- **Application (client) ID**
- **Directory (tenant) ID**

## 2. Create a client secret

1. Go to **Certificates & secrets → Client secrets → New client secret**.
2. Enter a description and choose an expiry. Microsoft allows at most 24 months.
3. Copy the secret's **Value** right away, not its ID. Entra shows the value only once.

Put a reminder in your calendar before the secret expires. When the secret expires,
nobody can sign in with Entra until you add a new one. To replace it:
1. Create a second secret in Entra.
2. Paste it into Kneppetelt.
3. Delete the old secret in Entra.

Break-glass accounts (section 6) still work while the secret is expired.

## 3. Token settings

Go to **Token configuration**, then **Add optional claim**. Choose token type **ID** and tick:
- `upn`: Kneppetelt matches domains against the user principal name. Without this claim it
  falls back to `preferred_username`, which is normally the UPN for work accounts.
- `email`: optional. It is used only to find an existing Kneppetelt account, and never to
  decide whether to create one, because users can edit this field in some tenants.

**Only if your provisioning rules name an Entra group** (section 5):
1. Select **Add groups claim**.
2. Tick **Security groups**.
3. Under **ID**, keep **Group ID**.

If a user belongs to more than 200 groups, Entra leaves the list out of the token
("groups overage"). Kneppetelt then refuses automatic account creation for that person
and records `groups_overage` in the audit log. Either create their account by hand, or
use **Groups assigned to the application** instead of **Security groups**:
1. Tick **Groups assigned to the application**.
2. Under **Enterprise applications → Kneppetelt → Users and groups**, assign the group.

## 4. Add the provider in Kneppetelt

1. Go to **Admin → Sign-in → Add Entra ID**.
2. Fill in:
   - **Button label:** shown as "Sign in with …" on the sign-in page
   - **Directory (tenant) ID** and **Application (client) ID:** from section 1
   - **Client secret:** from section 2. It is stored encrypted, and leaving the field empty
     later keeps the current secret.
3. Tick **Enabled** and save.

The sign-in page now shows the button. To test it, sign in with a work account whose
email address already belongs to a Kneppetelt admin or staff account.

Who can sign in:
- **People who already have an account.** The UPN, or else the `email` claim, is matched
  against the Kneppetelt account's email address. After the first sign-in, the account is
  linked to the person's immutable Entra object ID, so later changes to their UPN or email
  do not break the link.
- **Invited users.** Someone invited but not yet signed in can sign in with Entra instead of
  setting a password.
- **Guests never.** An Entra account can never take over a guest account.
- **Disabled or locked accounts never.** Disabled accounts stay disabled.

To remove a link, open the user in **Admin → Users** and select **Unlink**.

## 5. Automatic accounts (optional)

Without a rule, only people who already have an account can sign in. A rule creates a
**staff** account the first time someone matching it signs in:

| Field | Meaning |
|-------|---------|
| Domains | `example.com, example.no`. Matched against the **UPN** domain. |
| Entra group | Optional. The object ID of a security group the person must also be in. Needs the groups claim (section 3). |
| Groups to join | Kneppetelt groups and roles the new account gets, for example *All staff* as Viewer. |
| Priority | Rules are tried from the lowest number. The first match wins. |

Safeguards:
- Rules only ever create **staff**. Admin rights are only ever given by hand, by an admin
  in **Admin → Users**. No Entra role, group or claim can make someone an admin here.
- The token must come from your tenant, so a guest account in your tenant with an outside
  UPN never matches your domain.
- Every automatic account is audited and emailed to all admins.

## 6. Require single sign-on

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

   Keep the password and the authenticator in a safe place, such as a sealed envelope or a
   password manager shared by two people.
2. Optional: in **Admin → Settings**, set **Break-glass allowed addresses** to your office
   ranges, for example `203.0.113.0/24`.
3. In **Admin → Settings → Sign-in methods for admins and staff**, untick `local`. You can
   do this only while an Entra provider is enabled.

From then on, admins and staff who type a password are told to use single sign-on. The
exceptions are break-glass accounts and guests. Sessions that are already signed in last
until they time out, at most `session.absolute_hours`.

The same switch from the command line:

```bash
sudo -u www-data php bin/kneppetelt settings:set auth.corp.allowed_providers entra
```

To undo it, use `local,entra`.

## Troubleshooting

Failed sign-ins are recorded in **Admin → Audit log** as `auth.sso_failed`, with a reason:

| Reason | Meaning and fix |
|--------|-----------------|
| `token_exchange` | Entra refused the code. The details include the `AADSTS` error. `AADSTS7000215`: wrong or expired secret. `AADSTS50011`: the redirect URI does not match. |
| `wrong_state`, `expired`, `no_pending_sign_in` | The sign-in took over 10 minutes, was started in another browser, or the session cookie was lost (check that `app.base_url` uses https and matches the address in the browser). |
| `wrong_tenant`, `wrong_issuer`, `wrong_audience` | The token came from another tenant or app. Check the tenant and client IDs. |
| `invalid_token`, `keys_unavailable` | The signature could not be checked, or the server cannot reach `login.microsoftonline.com`. Check outbound HTTPS and the server clock (`bin/kneppetelt check`). |
| `no_account` | No account and no matching rule. Create the user, or add a rule. |
| `not_corp` | The address belongs to a guest account. |
| `disabled`, `locked` | The Kneppetelt account is disabled or locked. |
| `groups_overage` | See the groups claim notes in section 3. |
| `provider_error` | Entra returned an error, for example `access_denied` when the user cancels or is not assigned to the app. |
