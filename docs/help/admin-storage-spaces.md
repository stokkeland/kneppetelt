---
title: Storage and spaces
audience: admin
section: admin
order: 40
summary: Where files are kept, creating spaces, inboxes, classification and quotas.
---

# Storage and spaces

Planning a layout? Start with [Planning spaces, groups and storage](admin-planning.md).

## Storage

A **storage** is where file contents are kept. Each space is a folder inside one storage.
Under **Administration → Storage**:

- **Add local folder:** a folder on the server, such as `/srv/kneppetelt/storage`. It must
  exist, be writable by the web server user, and be outside the web root.
- **Add Azure Blob container:** the storage account name, the container, and an access
  key from the storage account's *Access keys* page. The key is stored encrypted. For a step
  by step guide, including creating the account in Azure, see
  [Storing files in Azure Blob Storage](admin-azure-storage.md).

Every storage is tested when you save it. Select **Test** at any time to check it still
works. Visitors never see storage paths or Azure addresses: every download goes through
this site.

## Create a space

Under **Spaces → New space**:

| Field | Meaning |
|-------|---------|
| **Name** | Shown to users. |
| **Short name** | Used in addresses, such as `/app/spaces/accounting`. Lower-case letters, digits and dashes. It cannot be changed later. |
| **Folder in the storage** | A new folder is created for the space. It may not overlap another space's folder. By default it is the short name. |
| **Kind** | **Share space** for everyday work; **Inbox** to receive files through upload requests. |
| **Classification** | **Standard**, or **Sensitive** for confidential material. See the help page on sensitive files, and the warning below. |
| **Quota (GB)** | Optional size limit. The space's managers and the administrators are warned at 80% and 95%. |

On the space's page, after it is created, **Files expire after (days)** sets how long new
files last here. Leave it empty for the site default (Settings → Retention), or enter 0 to
keep files forever, for example in an archive space. The command
`bin/kneppetelt space:expiry SLUG never --existing` also applies this to the files already
in the space.

> **Not for regulated or classified data.** The *sensitive* classification adds stricter
> sharing rules and limits inside this application. It does **not** make the application
> suitable for classified information, or for data that must meet regulatory standards:
> protected health information (PHI) under HIPAA, payment card data under PCI DSS,
> government classified material, and similar. Use systems built and certified for that
> purpose. Do not store PHI or other regulated data here unless your compliance and
> security officers have approved it.

Then open the space and use **Give access** to choose the groups that may use it, and each group's
**role** there: manager, contributor, sharer, viewer or own files only. Any number of groups can
have access. See [Groups](admin-groups.md#giving-a-group-access-to-spaces). A space without
groups is visible only to administrators.

## Changing a space

On the space's page you can:

- change the name, description, classification and quota
- **remove** a group's access
- **Archive space:** the space disappears for everyone except administrators, but the
  files are kept. Select **Unarchive space** to bring it back.

**Changing the classification:**
- *Standard to sensitive* takes effect at once. Personal and public links to its files end,
  because sensitive files may only be shared with people who sign in.
- *Sensitive to standard* needs a reason, which is kept in the audit log.

## Re-read files from storage

If files were changed directly in the storage, for example copied in by a server
administrator or delivered over SFTP (see [Adding files by SFTP](admin-sftp.md)), select
**Re-read files from storage** under **Maintenance**:
- New files are added to the list and virus-scanned.
- Missing files go to the trash.
- Files whose size changed are scanned again.

Files with names the system cannot use are skipped and listed. Files changed in the last 5
minutes, or with temporary upload names such as `.filepart`, are left for the next run,
because they may still be uploading.
