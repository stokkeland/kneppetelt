# Adding files over SFTP

This guide is for the server administrator. It sets up an SFTP account that can put files
straight into one Kneppetelt space. The account:
- is locked into its own folder (chroot)
- can only sign in with an SSH key
- has no shell and no forwarding

A manager of the space then selects **Pick up new files** in the space. Kneppetelt adds
the files, scans them for viruses, and makes them available to the space's groups as
usual.

It suits very large files, and partners who send files by script.

Requirements:
- Ubuntu with OpenSSH server (`openssh-server`), as in [INSTALL.md](../INSTALL.md)
- `acl` (`sudo apt install acl`)
- a space on **local storage**. Azure Blob containers are not supported here.

> **Not for regulated data.** The same rules apply as everywhere in Kneppetelt: do not
> receive protected health information (PHI) or other regulated data this way unless your
> compliance and security officers have approved it.

The examples use:

| Name | Example |
|------|---------|
| Kneppetelt storage folder | `/srv/kneppetelt/storage` |
| The space's folder in that storage | `client-drop`, the space's short name unless chosen otherwise |
| SFTP group, for all SFTP accounts | `kneppetelt-sftp` |
| SFTP account | `acme` |
| Chroot folder for the account | `/srv/sftp/acme` |

The space's folder is shown on its page under **Administration → Spaces**, next to the
storage name.

## 1. In Kneppetelt: prepare the space

1. Create the space, or use an existing one, on the local storage. See
   **Help → Administration → Storage and spaces**.
2. Give access only to the groups that should see these files. The group needs the role
   **viewer** or higher in the space. Files added over SFTP have no uploader in Kneppetelt, so
   *own files only* members would not see them.
3. On the space's admin page, under **Files added by SFTP**, select **Turn on**. The space's
   managers now see **Pick up new files** in the file browser.

## 2. Create the group and the account

```bash
sudo groupadd --system kneppetelt-sftp

# A system account with no shell and no home of its own.
sudo useradd --system --no-create-home --home-dir / \
    --shell /usr/sbin/nologin --gid kneppetelt-sftp acme
```

Do not give the account a password; it signs in with a key only (step 5).

## 3. Build the chroot

OpenSSH requires every folder in the chroot path to be owned by root and not writable by
anyone else. So the account cannot be locked into the storage folder itself, which belongs
to `www-data`. Instead, create a root-owned chroot and **bind-mount** the space's folder
inside it:

```bash
sudo mkdir -p /srv/sftp/acme/upload
sudo chown root:root /srv/sftp /srv/sftp/acme
sudo chmod 755 /srv/sftp /srv/sftp/acme

# Mount the space's folder at /srv/sftp/acme/upload, now and after every reboot.
echo '/srv/kneppetelt/storage/client-drop  /srv/sftp/acme/upload  none  bind  0  0' | sudo tee -a /etc/fstab
sudo systemctl daemon-reload
sudo mount /srv/sftp/acme/upload
```

The account sees `/upload` and nothing else. Anything it writes there lands directly in the
space's folder.

To give the same account several spaces, add one bind mount per space, for example
`/srv/sftp/acme/projects`. To give several accounts the same space, give each its own
chroot and bind mount.

## 4. Set the permissions

Two sides must be able to work with the same files:

- **The SFTP account** must be able to create files and folders.
- **The web server** (`www-data`) must be able to read, rename and delete what the account
  writes, because the trash and the virus quarantine move files.

Access control lists (ACLs) handle both, including for files created later:

```bash
cd /srv/kneppetelt/storage/client-drop

# Now: the SFTP group and www-data may read and write everything that is there.
sudo setfacl -R -m g:kneppetelt-sftp:rwX -m u:www-data:rwX .
# Later: new files and folders inherit the same rights.
sudo setfacl -R -d -m g:kneppetelt-sftp:rwX -m u:www-data:rwX .
```

Keep the SFTP account out of Kneppetelt's own folder for the space's trash, quarantine and
temporary files:

```bash
sudo -u www-data mkdir -p .kneppetelt
sudo setfacl -R -m g:kneppetelt-sftp:--- -d -m g:kneppetelt-sftp:--- .kneppetelt
```

Kneppetelt creates new folders without group write permission. A folder made in the
**website** is therefore read-only for the SFTP account; create upload folders over SFTP
instead. Folders made over SFTP work both ways.

## 5. Configure OpenSSH: key only, SFTP only

Keys live in a folder only root can change, so the account cannot add keys itself:

```bash
sudo mkdir -p /etc/ssh/authorized_keys
sudo chmod 755 /etc/ssh/authorized_keys
```

Create `/etc/ssh/sshd_config.d/50-kneppetelt-sftp.conf`:

```
# Kneppetelt SFTP accounts: chrooted, SFTP only, SSH keys only.
Match Group kneppetelt-sftp
    ChrootDirectory /srv/sftp/%u
    ForceCommand internal-sftp -u 0002 -l INFO -f AUTHPRIV
    AuthorizedKeysFile /etc/ssh/authorized_keys/%u
    AuthenticationMethods publickey
    PasswordAuthentication no
    KbdInteractiveAuthentication no
    PubkeyAuthentication yes
    PermitTTY no
    AllowTcpForwarding no
    AllowAgentForwarding no
    AllowStreamLocalForwarding no
    PermitTunnel no
    X11Forwarding no
```

What these lines do:
- `ChrootDirectory` locks each account into `/srv/sftp/<account>`.
- `ForceCommand internal-sftp` allows file transfer only: no shell and no commands.
  - `-u 0002` makes new files group-writable, so the ACLs above work.
  - `-l INFO -f AUTHPRIV` logs every upload, rename and delete to `/var/log/auth.log`.
- `AuthenticationMethods publickey` turns off passwords for these accounts, whatever the
  rest of the server allows.
- The `Permit…` and `Allow…` lines block terminals and every kind of forwarding.

Check the configuration, then reload, keeping your own SSH session open in case of
mistakes:

```bash
sudo sshd -t && sudo systemctl reload ssh
```

## 6. Add the partner's key

Ask the partner for their **public** key: one line that starts with `ssh-ed25519` (or
`ssh-rsa` with 3072 bits or more). Never accept or send a private key. If they need to make
one:

```bash
ssh-keygen -t ed25519 -C "acme upload" -f ~/.ssh/kneppetelt_acme
# Send ~/.ssh/kneppetelt_acme.pub (the .pub file) to the server administrator.
```

Install it:

```bash
echo 'ssh-ed25519 AAAA... acme upload' | sudo tee /etc/ssh/authorized_keys/acme
sudo chmod 644 /etc/ssh/authorized_keys/acme
```

To limit where the key may be used from, put `from="203.0.113.0/24" ` in front of the key
on the same line.

## 7. Test

From another machine:

```bash
sftp -i ~/.ssh/kneppetelt_acme acme@files.example.com
sftp> cd upload
sftp> put bigfile.iso
sftp> ls -l
sftp> exit
```

These must fail:
- `ssh acme@files.example.com` (no shell)
- signing in without the key
- `cd /` and then leaving the chroot

Then, in Kneppetelt, open the space as one of its managers and select **Pick up new
files**. The file appears as *Being scanned*, then becomes available.

## How Kneppetelt treats these files

- **Nothing happens automatically.** Files appear only when a manager selects **Pick up new
  files**, or an administrator selects **Re-read files from storage**, or runs
  `bin/kneppetelt space:reindex <space>`.
- **Unfinished uploads are left alone.** Files changed in the last 5 minutes are skipped and
  listed as *still arriving*: an upload in progress keeps changing its file. The time is
  `spaces.pickup_settle_seconds` in `config/local.php`. So are temporary upload names such as
  `.filepart`, `.part`, `.tmp` and hidden files. Pick up again once the transfer is done.
- **Every file is virus-scanned** before anyone can download it. Infected files go to
  quarantine.
- **Names:** names Kneppetelt cannot use are skipped and listed. This includes names with
  `: * ? " < > |`, and some forms of accented letters. Rename them over SFTP and pick up
  again.
- **Deleting and replacing:**
  - A file deleted over SFTP goes to the space's trash at the next pickup.
  - A file replaced over SFTP with a different size is scanned again.
  - A file replaced with one of exactly the same size is not noticed. Use a new name, or
    delete the old file first.
- **No uploader:** these files belong to no Kneppetelt user, and the audit log records the
  pickup with the person who started it.
- **Quotas:** the space quota cannot stop SFTP uploads, because Kneppetelt only counts files
  once they are picked up. If that matters, use disk quotas or a separate partition for the
  storage.

## Good practice

- **One account per partner or system**, never shared. To end access, delete the key file
  in `/etc/ssh/authorized_keys/`, or remove the account with `sudo userdel acme`.
- **Firewall:** allow SSH only from known addresses where you can, for example
  `sudo ufw allow from 203.0.113.0/24 to any port 22 proto tcp`. Consider `fail2ban`.
- **Review the log** now and then: `sudo grep internal-sftp /var/log/auth.log`.
- **Clients:** WinSCP, FileZilla and most scripts upload under a temporary name and rename
  at the end, which matches the pickup rules. Plain `sftp put` writes the final name
  directly; the 5-minute rule covers that.
