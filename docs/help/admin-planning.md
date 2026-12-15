---
title: Planning spaces, groups and storage
audience: admin
section: admin
order: 15
summary: Good practice for organizing spaces and groups, with examples, before you set them up.
---

# Planning spaces, groups and storage

A few decisions shape how easy the system is to use and to keep safe. Some of them, such as
a space's short name and its storage, cannot be changed later. This page gives good
practice and examples. The step-by-step pages are [Groups](admin-groups.md) and
[Storage and spaces](admin-storage-spaces.md).

## How the pieces fit together

There are four building blocks: **storage**, **spaces**, **groups** and **people**.

![Storage holds many spaces; groups and spaces connect many-to-many; with a role per connection; groups and people connect many-to-many](img/spaces-groups-model.svg)

| Connection | How many | Set where |
|------------|----------|-----------|
| Storage → spaces | A storage holds **many** spaces. A space is in **exactly one** storage, chosen when it is created and never changed. | New space |
| Groups ↔ spaces | **Many to many.** A group can open many spaces, and a space can be opened by many groups. **Each connection has one role**: viewer, sharer, own files only, contributor or manager. | The space's page → **Give access** |
| Groups ↔ people | **Many to many.** A group has many members, and a person can be in many groups. A member can also be a **group manager**, who looks after the group's members and guests. | The group's page → **Add a member** |
| People → spaces | **Never direct.** People reach a space only through a group that can open it. Administrators are the exception: they open every space. | n/a |

The rules that follow from this:

1. **A group has one role in each space.** Everyone in the group gets it. "Accountants" can
   be *contributor* in `clients` and *own files only* in `client-inbox`.
2. **The strongest role wins.** When several of a person's groups can open the same space,
   the strongest role counts: manager, contributor, sharer, then viewer. The one
   combination is *own files only* plus *viewer* or *sharer*: that person sees (or shares)
   every file, and can upload and change their own.
3. **To give people different roles in the same space, use one group per role.** For
   example, "Accountants" (contributor) and "Accounting managers" (manager).
4. **Managing a group is separate from managing files.** A *group manager* looks after
   members and guests, and gets no extra rights to files from that. The *manager* role in a
   space is about its files and links.
5. **Removing access is removing a link.** Take a group off a space, or a person out of a
   group. Nothing is stored per person per space, so there is nothing left behind to clean
   up.
6. **Guests are outside this model.** A guest is managed by one group, but this gives no
   access to its spaces. Guests only ever see what is shared with them.

### Worked example

![Ana, Kim and Lee in the groups All staff, Accountants and Management, which open the spaces general, clients and budget](img/spaces-groups-example.svg)

What each person can do as a result:

| Person | `general` | `clients` | `budget` |
|--------|-----------|-----------|----------|
| **Ana** | manager (from Management, which is stronger than viewer from All staff) | manager (Management) | manager (Management) |
| **Kim** | viewer (All staff) | contributor (Accountants) | no access |
| **Lee** | viewer (All staff) | no access | no access |

Some changes and their effect:
- **Lee joins Accountants:** Lee gets `clients` as contributor, and nothing
  else changes.
- **Accountants gets access to `general` as contributor:** Kim becomes a contributor in
  `general`, because contributor is stronger than viewer from All staff.
- **Kim moves to another team:** remove Kim from Accountants. Kim keeps viewer access to
  `general` through All staff.

## Principles

1. **Spaces follow how information should be protected, not the org chart.** Make a new
   space when the *audience* or the *classification* differs. A different team working on
   the same material is not a reason. Two departments that share everything can share one
   space.
2. **Groups follow people.** Make groups for teams or roles, such as "Accounting",
   "Management" or "All staff". Then connect groups to spaces. One group can use many
   spaces, and one space can serve many groups.
3. **Keep it small.** Ten spaces that people understand beat fifty that nobody can find.
   A folder inside a space is usually enough; a new space is worth it only when access or
   classification differs.
4. **Sensitive material gets its own sensitive spaces.** Do not mix confidential and
   ordinary files in one standard space, relying on marking single files. A sensitive space
   makes every file in it sensitive automatically, and nothing can slip out to a standard
   place.
5. **Least privilege.** Give groups *viewer* or *own files only* where that is enough. For
   people who only pass files on, such as a front desk, use *sharer*: one group puts the
   files in, another sends them out. Make
   *contributor* the normal working role, and give *manager* to a small group of
   responsible people.
6. **Two group managers per group.** Then holidays and departures do not block changes.
   They look after members and guests, so they need to know the people and the material.
7. **Few administrators.** Two or three, with authenticator apps. Admins see every space.

## Example: a 20-person accounting firm

| Space | Kind | Classification | Groups (role) |
|-------|------|----------------|---------------|
| `general` – Company files | share | standard | All staff (viewer), Office (contributor), Management (manager) |
| `clients` – Client work | share | standard | Accountants (contributor), Management (manager) |
| `budget` – Accounting and budgeting | share | **sensitive** | Finance (contributor), Management (manager) |
| `board` – Board papers | share | **sensitive** | Management (manager) |
| `client-inbox` – Files from clients | **inbox** | standard | Accountants (own files only), Management (manager) |
| `contracts-inbox` – Signed contracts and engagement letters | **inbox** | **sensitive** | Accountants (own files only), Management (manager) |

Groups: **All staff** (everyone), **Office**, **Accountants**, **Finance** and **Management**.

How this plays out:
- A new employee joins *All staff* and one team group, and sees exactly the right spaces.
- Accountants ask clients for documents with upload requests into `client-inbox`. With
  *own files only*, each accountant sees the files from their own requests, and not their
  colleagues' clients.
- Signed contracts come back through a sensitive inbox. Only people who sign in can send
  them, and notices never name the files.
- Board papers can only be shared with people who sign in, for at most 30 days.

## Inboxes

- Have **at least one inbox** if outsiders send you files. Otherwise people fall back to
  email attachments.
- Give request-makers **own files only** in the inbox when their requests are private to
  them, such as each accountant's clients. Give **contributor** when a team works from one
  shared pile, such as a support desk.
- Use a **sensitive inbox** for confidential business documents: signed contracts, ID
  documents for client onboarding, tax files. Not for health information or other regulated
  data; see the warning below.
- An inbox is a landing area. Move finished material on to a share space, and let the
  inbox stay small. Empty folders are removed for you once a week, except in inboxes that
  get files over SFTP.

## Sensitive or standard?

Choose **sensitive** when a leak would cause real harm to the business or to people:
contracts under NDA, budgets and forecasts, board and legal material, client personal
details. The cost is convenience: shares need guest accounts, links are shorter, downloads
are limited, and the emails are vaguer.

If unsure, start sensitive. Making a space standard later needs a reason, which is kept in
the audit log. Making a standard space sensitive ends its email and public links at once.

## Regulated and classified data

> **Not for regulated or classified data.** The *sensitive* classification adds stricter
> sharing rules and limits inside this application. It does **not** make the application
> suitable for classified information, or for data that must meet regulatory standards:
> protected health information (PHI) under HIPAA, payment card data under PCI DSS,
> government classified material, and similar. Use systems built and certified for that
> purpose. Do not store PHI or other regulated data here unless your compliance and
> security officers have approved it.

When planning spaces, leave such material out entirely. Payroll, employee health and
benefits records, patient files and card data belong in the systems made for them, such as
your payroll provider or practice-management system, not in a sensitive space here. Tell
staff this when you introduce the system.

## Naming

- **Short names** (slugs) appear in addresses and **cannot be changed**. Make them short,
  lower-case and lasting: `clients`, not `clients-2026-new`.
- **Display names** can change any time. Make them plain: "Client work", not "Share 3".
- **Groups:** name them after the people, not the space, such as "Accountants" rather than
  "Clients-RW". A group then stays meaningful when it gets more spaces.
- **Folders inside spaces:** agree on a pattern, such as `Clients/Name/Year`, and write it
  in the space's description.

## Storage

- **One storage is normal.** Several make sense for different cost or location needs, such
  as a fast local disk for daily work and Azure for large archives, or data that must stay
  in a certain region.
- **A space cannot change storage later.** To move files, create a new space on the other
  storage and move the files across. Choose with care for big spaces.
- **Local disk:** the cheapest and fastest. Its backup is your server backup. Keep it on its
  own disk or volume, so a full disk cannot stop the database or the system.
- **Azure Blob:** grows without limit, can keep copies in other regions, and has soft delete.
  You pay for each download. See
  [Storing files in Azure Blob Storage](admin-azure-storage.md).
- **One container or folder can hold many spaces**, because each space gets its own folder.
  Separate storages only when cost or location needs differ.

## Expiry

Files expire 60 days after upload by default, move to the trash, and are removed once the
trash period ends. This keeps spaces from filling with forgotten files.
- Set **0 (never)** on spaces meant to keep things, such as archives, contracts and board
  papers.
- Set a **shorter** period on inboxes and exchange spaces.
- People can keep a single file longer, or forever, from its Actions menu.

## Quotas

- **Set quotas on every space.** They are a warning system as much as a limit: managers and
  admins are emailed at 80% and 95%.
- **Size them** for a year or two of growth, then review. Inboxes can be small, because
  their files move on.
- The trash counts toward the quota until it empties itself (30 days by default).

## Guests

- Each guest is **managed by one group**, whose group managers look after them. Choose the
  group that works with them; it can be changed later on the **Guests** page.
- Make **guest lists** per client or partner, such as "Acme Ltd": share once, and everyone at
  the client gets it.
- **Review guests** every few months. Disable the ones who no longer work with you.

## Routine checks

| How often | Check |
|-----------|-------|
| Monthly | **Spaces:** usage against quotas; archive spaces no longer in use. |
| Quarterly | **Groups:** members and group managers, especially people who changed jobs. **Spaces:** which groups are manager. **Guests:** disable those not needed. **My links / All links I manage:** long-running links. |
| Twice a year | **Administrators:** still the right people? **Storage keys:** rotate Azure keys. **Audit log:** run *Check integrity*. |
| When someone leaves | **Disable** the user the same day. Their files, requests and links stay. A manager can stop their links under *All links I manage*. |
