# 04: Authentication and Authorization

## Authentication providers

Authentication is a module type. Each provider *instance* is a database row with settings
and the list of user types it may log in. Planned:

| Provider | Phase | For | Notes |
|----------|-------|-----|-------|
| **Local** | 1 | admin, staff, guest | Email + Argon2id password + MFA |
| **Entra ID (OIDC)** | 5 | admin, staff | Authorization-code flow with PKCE, confidential client, with just-in-time provisioning rules |
| Generic OIDC | later | admin, staff | Google Workspace, Okta, Keycloak... |
| Passkeys (WebAuthn) | later | all | Could replace passwords and MFA for guests |

(The phase numbers refer to [08-roadmap.md](08-roadmap.md).)

### Users are always local records

Every person who logs in has a `users` row, whichever provider authenticated them. The
email address is the username and is required for everyone. A display name is required for
corp users. An external identity is attached through `user_identities`:

```mermaid
flowchart LR
    E[Entra login<br/>tid+oid, UPN, email] --> M{Identity with<br/>this tid+oid?}
    M -->|yes| U[Log in as linked user]
    M -->|no| F{User with email or UPN<br/>matching, type admin/staff?}
    F -->|yes| L[Link identity, log in]
    F -->|no| J{A provisioning rule<br/>matches UPN domain<br/>and optional Entra group?}
    J -->|yes| C[Create staff user,<br/>add rule's default groups,<br/>link, log in, notify admins]
    J -->|no| X[Refuse, audit]
```

- Matching tries the UPN against `email` first, then the Entra `email` claim.
- After the first login the link is by immutable `oid`. UPN and email changes in Entra are
  copied onto the stored identity at each login.

### Just-in-time provisioning (in v1)

Admins can set **provisioning rules** on an Entra provider, so people from chosen domains
get an account automatically the first time they sign in:

| Rule setting | Example |
|--------------|---------|
| Domains | `example.com`, `example.no` |
| Also require Entra group (optional) | "Kneppetelt Users" security group |
| Default group memberships | *All Staff* as `viewer`, *Staff Inbox* as `owned_only` |

Safeguards:
- Rules are **off until an admin creates one**.
- The domain is checked against the **UPN**, and the token's tenant ID (`tid`) must equal
  the configured tenant. The Entra `email` claim is never used for this check, because
  users can edit it in some tenants. A guest account inside your tenant with an
  outside-domain UPN therefore does not match.
- A rule only ever creates **staff**.
- **Admin rights are only ever assigned by hand inside Kneppetelt**, by an existing admin
  in the UI or with the CLI. No Entra claim, group or app role can make someone an admin,
  so a change in Entra can never quietly create a new admin here.
- New automatic accounts are audited, and admins can get an email or digest about them.
- A user later disabled in Kneppetelt stays disabled. Signing in again does not re-create
  or re-enable the account.

### Enforcing a corp login method

The setting `auth.corp.allowed_providers` holds a list such as `["local","entra"]`. After
setup an admin switches it to `["entra"]`, and from then on:

- admin and staff users can no longer log in with a local password;
- **break-glass:** accounts flagged `break_glass` (at most a couple, created only from the
  CLI) can still use local login, so an Entra outage cannot lock the business out. They have
  a stricter policy:
  - a password of **at least 20 characters** (configurable, minimum 16), checked against a
    local list of common and breached passwords, and not containing the email address or
    product name; the CLI can generate a strong one;
  - **TOTP is mandatory**, and email codes are not allowed. During an Entra or Microsoft 365
    outage the corporate mailbox may also be down, and a mailbox compromise should not be
    enough to get in;
  - every break-glass login is audited and emailed to all admins;
  - optionally, break-glass login is allowed only from listed IP ranges.

Guests always use the local provider.

## MFA

| Who | Policy (default) | Methods |
|-----|------------------|---------|
| Entra users | Handled by Entra (Conditional Access). Kneppetelt does not add a second prompt. | - |
| Local admin/staff | **Mandatory**, cannot be disabled by setting | TOTP (QR code enrollment), email code, recovery codes |
| Guests | **Mandatory by default**. The `mfa.guest.required` setting can turn it off. | Email code (default), TOTP optional |

- TOTP follows RFC 6238: 30-second steps, 6 digits, SHA-1. SHA-1 is kept only because
  authenticator apps still require it, and it is not a security weakness inside HMAC. The QR
  code is rendered server-side as SVG. Enrollment requires a confirmation code.
- Email codes are 6 digits, valid for 10 minutes and single-use. Each address is rate-limited.
- Recovery codes are a set of 10, stored hashed, and shown once.
- Admins can reset a user's MFA. The reset is audited and the user is emailed.

## Session handling

- Sessions are stored server-side in the DB. The cookie is `Secure`, `HttpOnly` and
  `SameSite=Lax`. It is `__Host-` prefixed at a domain root, or `__Secure-` prefixed with a
  path when installed in a subdirectory.
- Idle timeout is 30 minutes for corp users and 15 for guests, and absolute timeout is 12
  hours. All are configurable.
- The session ID changes on login and on MFA. Logout invalidates the session on the server.
- Every state-changing request needs a CSRF token in a header (API) or hidden field (forms).
- Login, MFA and link-token endpoints are rate-limited by IP and by account.

## Authorization model

The [original requirements](00-original-requirements.md) suggest that a user's role belongs to their **group membership**, and that
groups are tied to spaces. The plan follows that:

```mermaid
flowchart LR
    U[User] -->|member, role=contributor| G1[Group: Accounting]
    U -->|member, role=viewer| G2[Group: Management]
    G1 -->|grant| S1[Space: Accounting share]
    G1 -->|grant| S2[Space: Accounting inbox]
    G2 -->|grant| S3[Space: Board docs]
```

**Option A (recommended): the role is on the membership.**
`group_members(user, group, role)` + `space_grants(group, space)`.
A user's effective role in a space is the **highest** role from any group that grants the space.
- This is simple to explain: "Join *Accounting* as a contributor."
- It matches the original requirements directly.
- To give different access to different spaces, create another group.

**Option B (alternative): the role is on the grant.** In
`space_grants(group, space, role)`, membership only marks someone as a member or a manager.
This is more flexible, but a user's access is harder to work out at a glance.

Role order: `manager` > `contributor` > `owned_only` > `viewer`. `owned_only` and `viewer`
do not include each other's rights, so an `owned_only` member who is also a `viewer` gets both.

### Permission matrix (corp users, within a space they are granted)

| Action | viewer | owned_only | contributor | manager | admin |
|--------|:-----:|:-----:|:-----:|:-----:|:-----:|
| List all items | ✅ | ❌ (own only) | ✅ | ✅ | ✅ |
| Download | ✅ | own | ✅ | ✅ | ✅ |
| Upload, create folder | ❌ | ✅ (own) | ✅ | ✅ | ✅ |
| Delete, rename, move | ❌ | own | ✅ | ✅ | ✅ |
| Create share link (guest/token/public) ³ | ❌ | own items | ✅ | ✅ | ✅ |
| Create upload request (into inbox spaces) ³ | ❌ | ✅ ² | ✅ | ✅ | ✅ |
| Move or copy items to another space ⁴ | ❌ | own | ✅ | ✅ | ✅ |
| Raise an item to sensitive | ❌ | own | ✅ | ✅ | ✅ |
| Lower an item's classification (back to its space's level) | ❌ | ❌ | ❌ | ✅ | ✅ |
| See and revoke others' links in the space | ❌ | ❌ | ❌ | ✅ | ✅ |
| Add/remove group members, set roles | ❌ | ❌ | ❌ | ✅ (own group) | ✅ |
| Manage guest users and guest lists | ❌ | ❌ | ❌ | ✅ (sponsored by own group) | ✅ |
| Create spaces and storages, grant groups, set space classification and quota | ❌ | ❌ | ❌ | ❌ | ✅ |
| Settings, modules, themes, audit log | ❌ | ❌ | ❌ | ❌ | ✅ |

Viewers can list and download (decided).

² In an inbox space, `owned_only` users see only uploads arriving through their own requests.
³ For sensitive items or inboxes, only `guest` mode is offered. See
[classification](05-sharing-and-receiving.md#classification).
⁴ The user needs contributor rights or higher on the target space (or `owned_only` for
their own items). Moves from sensitive into standard are always refused.

### Guests, token recipients and public users

Their access never comes from roles. It comes only from a **share link** or **upload
request** that names them:

- **Guest**: the link's recipients include their user. They must log in (with MFA), and the
  logged-in user must match the recipient. They see a simple "Shared with me" page listing
  only their links that are still active. They never browse a space.
- **Token**: holding the unique URL is the credential. As an option per link, the recipient
  must also enter an emailed code before downloading (*token + email verify*). This proves
  they control the mailbox, which matters if the link is forwarded.
- **Public**: holding the URL is the credential. An optional passphrase can be added.

Guests are **sponsored** by a group (`users.sponsor_group_id`). Managers of that group, and
admins, can invite, edit, disable and delete them. Contributors can send links to existing
guests, but cannot create new ones (decided). To reach a new outsider, a contributor either
uses `token` mode (standard content only) or asks a manager to invite them as a guest.

### How a request is authorized

All authorization lives in one `Policy` service, which the web, API and CLI all call:

```
can(actor, action, resource) -> Allow | Deny(reason)
```

Each check is a pure function over the actor, the resource and the database state. A deny
on a sensitive action is audited. Policy tests will cover every row of the matrix above.
