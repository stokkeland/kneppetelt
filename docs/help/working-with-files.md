---
title: Working with files
audience: staff
section: files
order: 20
summary: Uploading, downloading, folders, renaming, moving, copying and the trash.
---

# Working with files

Open a space from **Home**. The page shows the folders and files in it, with their size and
when they changed. The path at the top shows where you are; select a part of it to go back
up.

## Upload

- Drag files onto the upload area, or select **Choose files**. Several files can go at once.
- Large files are sent in parts. If the connection drops, upload the same file again into
  the same place: it continues where it stopped.
- New files show **Being scanned** while they are checked for viruses. They cannot be
  downloaded or shared until the scan is done, which usually takes seconds. A file that
  contains a virus is refused and removed.
- Uploading a file with the same name as an existing one is refused. Rename one of them
  first.

## Download

Select a file's name. Files always download, and never open inside the browser. That
keeps harmful documents from running in your browser.

## Folders

Type a name next to **New folder** and select it. Folders can be nested as deep as you
need.

## The Actions menu

Each row has an **Actions** menu. You see only the actions your role allows.

| Action | What it does |
|--------|--------------|
| **Share** | Share this file. See [Sharing files](sharing-files.md). |
| **Rename** | Type the new name, then select Rename. |
| **Move** / **Copy** | Choose a destination folder, in this space or another space you can upload to, then select Move or Copy. Copy is only offered once the virus scan is done. |
| **Mark as sensitive** | See [Sensitive files](sensitive-files.md). |
| **Delete** | Moves the file or folder, with everything in it, to the trash. |

Some moves are refused because of the sensitive-file rules. For example, nothing sensitive
can move into a standard space.

## Files added by SFTP

Some spaces also receive files over SFTP, which suits very large transfers. In those
spaces, **managers** see a **Pick up new files** button at the top:
- It adds what has arrived, and the new files are virus-scanned like any upload.
- Files still being transferred are listed as *still arriving*. Pick up again once the
  transfer is done.

## Expiry

Files do not stay forever. Each file has an **Expires** date, 60 days after upload unless
your administrator chose differently for the space. On that date the file moves to the
trash, and its share links stop.

- **See it:** the **Expires** column shows each file's date, or *Never*. A **Soon** badge
  marks files close to it. Select a column heading to sort, for example by **Expires** to
  see what goes first. Select it again to reverse the order.
- **Warning:** about a week before, the person who uploaded the files gets an email listing
  them. For files without an uploader, such as files added by SFTP, the space's managers
  get the email.
- **Keep a file longer:** open its **Actions** menu and choose a later date, then **Set
  expiry**. Or choose **Never expires**. This needs the right to change the file.
- **Taking "never" away:** giving a date to someone else's never-expiring file needs a
  manager.
- **Restoring:** an expired file can be restored from the trash for a while. It then gets a
  fresh expiry period.

## Trash

Deleted items go to the space's **Trash** (the link at the top of the space). From there
you can **Restore** them to where they were. After 30 days (an administrator may change
this) they are removed for good.

Deleting a file also stops every share link that offers it.

## Names

Names may contain letters in any language, digits, spaces and most punctuation. So that
files can be stored on any system, a few things are adjusted automatically:
- The characters `/ \ : * ? " < > |` become `_`.
- Spaces and dots at the start or end are removed.
- Very long names (over 255 bytes) are shortened, keeping the extension.

A name that is empty after this, or is only dots, is refused.
