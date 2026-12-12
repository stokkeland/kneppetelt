# 04: Authentication and Authorization

## Authentication providers

Authentication is a module type. Each provider *instance* is a database row with settings
and the list of user types it may log in. Planned:

| Provider | Phase | For | Notes |
|----------|-------|-----|-------|
| **Local** | 1 | admin, staff, guest | Email + Argon2id password + MFA |
| **Entra ID (OIDC)** | 2 | admin, staff | Authorization-code flow with PKCE, confidential client |
| Generic OIDC | later | admin, staff | Google Workspace, Okta, Keycloak... |
| Passkeys (WebAuthn) | later | all | Could replace passwords and MFA for guests |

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
    F -->|no| J{Just-in-time<br/>provisioning on?}
    J -->|yes, and in allowed Entra group| C[Create staff user, link, log in]
    J -->|no| X[Refuse, audit]
```

- Matching tries the UPN against `email` first, then the Entra `email` claim.
- After the first login the link is by immutable `oid`. UPN and email changes in Entra are
  copied onto the stored identity at each login.
- Just-in-time provisioning is **off by default**. When on, it can be restricted to members
  of an Entra security group. Entra app roles can optionally map to admin and staff.

### Enforcing a corp login method

The setting `auth.corp.allowed_providers` holds a list such as `["local","entra"]`. After
setup an admin switches it to `["entra"]`, and from then on:

- admin and staff users can no longer log in with a local password;
- **break-glass:** accounts flagged `break_glass` (at most a couple, created only from the
  CLI) can still use local login with MFA, so an Entra outage cannot lock the business out.
  Every break-glass login is audited and emailed to all admins.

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

- Sessions are stored server-side in the DB. The cookie is `__Host-` prefixed, `Secure`,
  `HttpOnly` and `SameSite=Lax`.
- Idle timeout is 30 minutes for corp users and 15 for guests, and absolute timeout is 12
  hours. All are configurable.
- The session ID changes on login and on MFA. Logout invalidates the session on the server.
- Every state-changing request needs a CSRF token in a header (API) or hidden field (forms).
- Login, MFA and link-token endpoints are rate-limited by IP and by account.

## Authorization model

The README suggests that a user's role belongs to their **group membership**, and that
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
- It matches the README directly.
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
| Download | ✅ ¹ | own | ✅ | ✅ | ✅ |
| Upload, create folder | ❌ | ✅ (own) | ✅ | ✅ | ✅ |
| Delete, rename, move | ❌ | own | ✅ | ✅ | ✅ |
| Create share link (guest/token/public) | ❌ | own items | ✅ | ✅ | ✅ |
| Create upload request (into inbox spaces) | ❌ | ✅ ² | ✅ | ✅ | ✅ |
| See and revoke others' links in the space | ❌ | ❌ | ❌ | ✅ | ✅ |
| Add/remove group members, set roles | ❌ | ❌ | ❌ | ✅ (own group) | ✅ |
| Manage guest users and guest lists | ❌ | ❌ | ❌ | ✅ (sponsored by own group) | ✅ |
| Create spaces and storages, grant groups | ❌ | ❌ | ❌ | ❌ | ✅ |
| Settings, modules, themes, audit log | ❌ | ❌ | ❌ | ❌ | ✅ |

¹ The README describes viewers as "can list items". The plan assumes they may also download.
See open questions.
² In an inbox space, `owned_only` users see only uploads arriving through their own requests.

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
guests. Whether contributors can also invite new guests is an open question.

### How a request is authorized

All authorization lives in one `Policy` service, which the web, API and CLI all call:

```
can(actor, action, resource) -> Allow | Deny(reason)
```

Each check is a pure function over the actor, the resource and the database state. A deny
on a sensitive action is audited. Policy tests will cover every row of the matrix above.
