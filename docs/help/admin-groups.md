---
title: Groups
audience: admin
section: admin
order: 30
summary: Groups, their members and who manages them.
---

# Groups

People get access to spaces through **groups**. A group has members, and one **role** in
each space it may use. Groups usually follow the organization, such as
"Accounting" or "Board". See [Planning spaces, groups and storage](admin-planning.md) for
good practice and an example layout.

## Create a group

Under **Administration → Groups**, type a group name and select **Create group**. Open the
group to add members and see its spaces.

## Members and group managers

Under **Add a member**, enter a staff member's email address and select **Add**. Choose one
of:

| Choice | Meaning |
|--------|---------|
| **Member** | Can use the group's spaces, with the role the group has in each. |
| **Group manager** | A member who also adds and removes members, and invites and looks after the group's guests. This gives **no extra rights to files**. |

Group managers find their groups on their start page. A group should always have a group
manager; only an administrator can remove the last one.

## Giving a group access to spaces

Access is given on the **space's** page: **Spaces → the space → Groups with access**. Choose
the group and its **role in that space**. Change the role there at any time. The same group
can have different roles in different spaces.

| Role in the space | Everyone in the group |
|-------------------|------------------------|
| **Viewer** | Sees and downloads all files. Cannot share. |
| **Sharer** | Viewer, plus: shares any file, and manages their own links. Cannot upload or change files. |
| **Own files only** | Sees and manages only the files they uploaded, and files that arrived through their own requests. |
| **Contributor** | Sees all files; uploads, renames, moves, deletes and shares. |
| **Manager** | Contributor, plus: sees and manages everyone's links in the space, may remove the sensitive marking (with a reason), picks up SFTP files, and gets the space's notices. |

When people need different roles in one space, use one group per role, such as "Accounting"
(contributor) and "Accounting managers" (manager).

**In several groups?** The strongest role wins. Someone who is in a viewer group and a
contributor group is a contributor. The one combination is *own files only* with
*viewer* or *sharer*: that person sees (or shares) every file, and can upload and change
their own.

The group page lists the spaces the group can use, with its role in each.

## Deleting a group

**Delete group** removes the group and the access it gave, and takes it out of the
automatic-account rules under **Sign-in**. The users, files and links are
not deleted. A group that still manages guests cannot be deleted: first choose another
group for them on the **Guests** page.
