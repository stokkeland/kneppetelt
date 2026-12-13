---
title: Storing files in Azure Blob Storage
audience: admin
section: admin
order: 45
summary: Step by step: create a storage account and container in Azure, then connect it here.
---

# Storing files in Azure Blob Storage

Instead of a folder on the server, file contents can live in an **Azure Blob Storage
container**. People never see the container or its address: every upload and download
still goes through this site, with the same virus scan and permission checks. Only the
place where the bytes are kept changes.

You need:
- access to the [Azure portal](https://portal.azure.com) with a role that can create storage
  accounts, such as Contributor on a resource group
- an Azure subscription

## 1. Create a storage account

1. In the Azure portal, search for **Storage accounts** and select **Create**.
2. On the **Basics** tab:
   - **Subscription** and **Resource group:** choose or create one, for example
     `rg-kneppetelt`.
   - **Storage account name:** 3 to 24 lower-case letters and digits, unique in all of
     Azure, for example `contosofiles`. You will type this name into Kneppetelt.
   - **Region:** near your server and your users, and in a region your data rules allow.
   - **Primary service:** *Azure Blob Storage or Azure Data Lake Storage Gen 2*.
   - **Performance:** *Standard*.
   - **Redundancy:** *Locally-redundant (LRS)* is the cheapest. *Zone-redundant (ZRS)* or
     *Geo-redundant (GRS)* keep copies in other zones or regions, for more safety at a
     higher price.
3. On the **Advanced** tab:
   - **Require secure transfer for REST API operations:** on.
   - **Allow enabling anonymous access on individual containers:** **off**. Nothing should
     ever be public.
   - **Enable storage account key access:** **on**. Kneppetelt signs its requests with the
     account key.
   - **Minimum TLS version:** *Version 1.2*.
   - **Enable hierarchical namespace:** **off**. Kneppetelt uses the plain Blob service.
   - **Access tier:** *Hot*. Files are read whenever someone downloads them; *Cool* costs
     more for each read.
4. On the **Networking** tab, choose one:
   - **Enable public access from all networks:** simplest. The account key still protects
     everything.
   - **Enable public access from selected virtual networks and IP addresses:** stricter.
     Add your Kneppetelt server's public IP address under **Firewall**, or Kneppetelt cannot
     reach the container.
5. On the **Data protection** tab, these are recommended:
   - **Enable soft delete for blobs**, for example for 14 days. A deleted or overwritten file
     can then be recovered in Azure, separately from Kneppetelt's own trash.
   - **Enable soft delete for containers**, for example for 14 days.
6. Select **Review + create**, then **Create**, and wait for the deployment to finish.

## 2. Create a container

1. Open the new storage account. Under **Data storage**, select **Containers**.
   If the menu is not there, type `Containers` in the search box at the top of the
   account's menu, or use **Storage browser → Blob containers**.
2. Select **+ Container**.
3. **Name:** lower-case letters, digits and dashes, for example `kneppetelt`.
4. **Anonymous access level:** *Private (no anonymous access)*.
5. Select **Create**.

> **Not a file share.** *File shares* (sometimes *Classic file shares*) are Azure Files:
> network drives for SMB or NFS. Kneppetelt cannot use them. If **Data storage** shows only
> file shares, open the account's **Overview** and look at **Account kind**:
>
> - **FileStorage** (usually with *Premium* performance): this kind of account cannot hold
>   containers. Create a new one as in step 1, with *Azure Blob Storage* as the primary
>   service and *Standard* performance. Then delete the unused account, so it does not keep
>   costing money.
> - **StorageV2**: containers are supported; the portal is only hiding the menu item. Use
>   the search box or the Storage browser, as described above.

Kneppetelt does not create the container; it must exist first. One container can hold
several Kneppetelt spaces, because each space gets its own folder inside the storage.

## 3. Copy the access key

1. In the storage account, under **Security + networking**, select **Access keys**.
2. Next to **key1**, select **Show**, then copy the **Key**. It is a long string ending in
   `==`. Do not copy the connection string.

Treat this key like a master password for the storage account: it can read and delete
everything in it. Kneppetelt stores it encrypted and never shows it again.

## 4. Add the storage in Kneppetelt

1. Go to **Administration → Storage** and select **Add Azure Blob container**.
2. Fill in:

   | Field | Value |
   |-------|-------|
   | **Name** | A name for you, such as "Azure – West Europe". |
   | **Storage account name** | The account name from step 1, such as `contosofiles`. |
   | **Container** | The container name from step 2, such as `kneppetelt`. |
   | **Account key** | The key from step 3. |
   | **Endpoint** | Leave empty. It is only for special cases, such as a local test emulator. |

3. Select **Save**. Kneppetelt tests the connection before saving. If the test fails, the
   message says what Azure answered. See [Problems](#problems) below.

You can select **Test** on the **Storage** page at any time to check it again.

## 5. Use it for spaces

Create a space under **Spaces → New space** and choose the Azure storage. See
[Storage and spaces](admin-storage-spaces.md). The space's files are then kept in the
container, under the space's folder name.

An existing space cannot be moved to another storage. To move files, create a new space on
the Azure storage and move the files across with **Actions → Move**.

## Changing the key (key rotation)

Azure has two keys, so you can rotate without interruption:

1. In Azure, copy **key2**.
2. In Kneppetelt, open the storage, paste key2 into **Account key**, and save. The
   connection is tested.
3. In Azure, select **Rotate key** next to **key1**. The old key1 stops working.

Next time, do the same the other way round. Many organizations rotate keys once or twice a
year, and always when someone who knew the key leaves.

If the key is wrong, uploads and downloads in the Azure spaces fail. The storage list shows
the problem when you select **Test**.

## Costs

Azure bills for:
- the **data stored**, per GB per month
- **operations**: each upload, download and listing
- **data leaving Azure**: every download goes from Azure to your server, then on to the
  person downloading

Your server in the same Azure region avoids the outbound data charge between them. The
Azure pricing calculator gives estimates for your region and redundancy.

## Backups

Kneppetelt's trash keeps deleted files for 30 days by default. That does not protect
against someone deleting the storage account or the container. For stronger protection:
- keep **soft delete** on (step 1)
- add a **delete lock**: on the storage account, under **Settings**, select **Locks**, then
  add a *Delete* lock
- or use **Azure Backup** for blobs

Do not set up **lifecycle management** rules that delete or archive blobs. Kneppetelt expects
every file it lists to be readable right away.

## Problems

| Message | Fix |
|---------|-----|
| `AuthenticationFailed` / `Server failed to authenticate the request` | The key is wrong, or was rotated. Copy it again from **Access keys**. If the server's clock is far off, Azure also refuses; run `bin/kneppetelt check` and look at the clock lines. |
| `KeyBasedAuthenticationNotPermitted` | **Allow storage account key access** is off. Turn it on under **Settings → Configuration**. |
| `ContainerNotFound` | The container name is wrong, or the container does not exist yet. Names are lower-case. |
| `AuthorizationFailure` / `This request is not authorized` | The storage firewall blocks the server. Add the server's public IP under **Networking**. |
| Could not connect, or a timeout | The server cannot reach `*.blob.core.windows.net` on port 443. Check its outbound firewall and DNS. |
