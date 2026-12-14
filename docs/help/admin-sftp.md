---
title: Adding files by SFTP
audience: admin
section: admin
order: 47
summary: Letting partners or scripts put large files straight into a space, and picking them up.
---

# Adding files by SFTP

For very large files, or for partners who send files by script, a space's folder can also
receive files over **SFTP**: secure file transfer over SSH, with a key. The server
administrator sets up the SFTP account. The guide for that is `docs/sftp-setup.md` in the
source code. It covers the locked-in (chroot) account, sign-in by SSH key only, and the
folder permissions.

This page covers the Kneppetelt side.

> **Not for regulated data.** Do not receive protected health information (PHI) or other
> regulated data this way unless your compliance and security officers have approved it.

## Turn it on for a space

1. Use a space on **local storage**. Azure Blob containers are not supported for SFTP.
2. Give access only to the groups that should see these files, with the role **viewer** or
   higher. Files that arrive by SFTP have no uploader in Kneppetelt, so *own files only*
   members would not see them.
3. On the space's page (**Administration → Spaces → the space**), under **Files added by
   SFTP**, select **Turn on**.

The space's **managers** now see **Pick up new files** at the top of the space in the file
browser. Other members do not.

## Picking up files

Nothing is picked up automatically, because transfers can take a long time. When a
transfer is done, a manager selects **Pick up new files**. An administrator can use
**Re-read files from storage** instead, which does the same.

| Result | Meaning |
|--------|---------|
| **New** | Files added to the space. They show *Being scanned* until the virus scan is done, then everyone with access can download and share them as usual. |
| **Changed** | Files whose size changed on the server. They are scanned again. |
| **No longer in the folder** | Files deleted on the server. They go to the space's trash. |
| **Still arriving** | Files changed in the last 5 minutes, or with a temporary upload name such as `.filepart` or `.part`. They are left alone. Pick up again when the transfer has finished. |
| **Skipped** | Names Kneppetelt cannot use, such as names containing a colon, `*`, `?` or `<`. Rename them on the server, then pick up again. |

The audit log records each pickup under the name of the person who started it.

## Things to know

- **Same name, same size:** a file replaced on the server with one of exactly the same size
  is not noticed. Ask senders to use new names.
- **Quotas:** the space quota cannot stop SFTP uploads, because files only count once they
  are picked up.
- **Folders:** folders created in the website are read-only for the SFTP account. Create
  folders for uploads over SFTP.
- **Viruses:** infected files are quarantined at the scan, as with any upload.
- **Turning it off** hides **Pick up new files** again. Files already picked up stay. The
  SFTP account itself must be removed on the server.
