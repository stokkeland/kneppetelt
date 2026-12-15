# Installing Kneppetelt on Ubuntu

This guide sets up Kneppetelt on a fresh Ubuntu server, following good practice for a
small, internet-facing business server. It covers packages, Apache, TLS, the database,
virus scanning, file permissions, cron, email, backups and upgrades.

> **Status:** Kneppetelt is in early development. This guide describes how it installs
> today (roadmap phases 0–2: sign-in, admin, spaces and file browsing). Sharing with
> outsiders arrives in later phases; nothing in this guide will need redoing for those.

Commands are run as a user with `sudo`. Replace `files.example.com` with your own host
name throughout.

## Contents

1. [What you need](#1-what-you-need)
2. [Prepare the server](#2-prepare-the-server)
3. [Install packages](#3-install-packages)
4. [Configure PHP](#4-configure-php)
5. [Create the database](#5-create-the-database)
6. [Set up ClamAV](#6-set-up-clamav)
7. [Get the code and set permissions](#7-get-the-code-and-set-permissions)
8. [Configure Apache](#8-configure-apache)
9. [TLS certificate and post-quantum key exchange](#9-tls-certificate-and-post-quantum-key-exchange)
10. [Run the installer](#10-run-the-installer)
11. [Cron](#11-cron)
12. [First steps in the admin area](#12-first-steps-in-the-admin-area)
13. [Email](#13-email)
14. [Logs and log rotation](#14-logs-and-log-rotation)
15. [Backups](#15-backups)
16. [Upgrading](#16-upgrading)
17. [Security checklist](#17-security-checklist)
18. [Troubleshooting](#18-troubleshooting)
19. [Installing in a subdirectory](#19-installing-in-a-subdirectory)

---

## 1. What you need

| Item | Notes |
|------|-------|
| Server | Ubuntu 26.04 LTS or newer, 64-bit. 2 CPU cores and **4 GB RAM** minimum (ClamAV alone uses about 1–1.5 GB). |
| Disk | System disk, plus space for files. A **separate disk or volume for file storage** is recommended (`/srv/kneppetelt`), so a full storage disk cannot stop the operating system or database. |
| DNS name | An A/AAAA record such as `files.example.com` pointing at the server. |
| Ports | 80 and 443 open to the internet (80 is needed for certificate renewal and redirects). |
| Email provider | An account with [Resend](https://resend.com) or [SendGrid](https://sendgrid.com), with your sending domain verified. Not needed to install, but needed before real users sign in. |
| Optional | An Azure storage account, if files should live in Azure Blob Storage instead of on the server. The guide is in the site's Help, and in [docs/help/admin-azure-storage.md](docs/help/admin-azure-storage.md). |
| Optional | A Microsoft Entra ID tenant, for single sign-on. The server then needs outbound HTTPS to `login.microsoftonline.com`. |

> **Before you start:** the *sensitive* classification adds stricter sharing rules, but
> Kneppetelt is not designed or certified for classified information or regulated data,
> such as protected health information (PHI) under HIPAA or card data under PCI DSS. Do not
> store such data here unless your compliance and security officers have approved it.

Software versions (all from Ubuntu's own repositories):

| Software | Version | Why |
|----------|---------|-----|
| PHP | 8.4 or newer, as **PHP-FPM** | Application runtime |
| Apache httpd | 2.4, with the **event** MPM | Web server |
| MariaDB | Ubuntu's version | Database (MariaDB only) |
| OpenSSL | 3.5 or newer | Post-quantum (ML-KEM) TLS key exchange |
| ClamAV | Ubuntu's version | Virus scanning of every upload |

## 2. Prepare the server

```bash
sudo apt update && sudo apt full-upgrade -y

# Time zone: the application stores everything in UTC, but logs are easier in local time.
sudo timedatectl set-timezone Europe/Oslo        # your zone
timedatectl status                               # "System clock synchronized: yes"

# Automatic security updates.
sudo apt install -y unattended-upgrades
sudo dpkg-reconfigure -plow unattended-upgrades

# Firewall: SSH and web only. MariaDB and clamd stay local.
sudo apt install -y ufw
sudo ufw allow OpenSSH
sudo ufw allow 80/tcp
sudo ufw allow 443/tcp
sudo ufw enable
```

Accurate time matters: authenticator-app codes are time-based, and a clock that is off by
more than 30 seconds makes sign-in fail.

The server's time zone does not matter to Kneppetelt: it stores and compares everything in
UTC and shows each user times in their own zone (from their browser, or chosen on their
account page). Pick whatever zone suits your logs. `bin/kneppetelt check` reports the
clocks and zones it sees.

## 3. Install packages

```bash
sudo apt install -y \
    apache2 \
    php-fpm php-cli php-mysql php-curl php-mbstring php-intl php-xml \
    mariadb-server mariadb-client \
    clamav-daemon clamav-freshclam \
    certbot python3-certbot-apache \
    git
```

What each is for:

| Package | Used for |
|---------|----------|
| `apache2` | Web server |
| `php-fpm` | Runs PHP outside Apache (faster and safer than `mod_php`) |
| `php-cli` | The `bin/kneppetelt` command-line tool and cron |
| `php-mysql` | PDO driver for MariaDB |
| `php-curl` | Email (Resend, SendGrid) and Azure Blob API calls |
| `php-mbstring`, `php-intl` | Unicode text and file names |
| `php-xml` | Reading Azure Blob listings |
| `mariadb-server`, `mariadb-client` | Database; `mariadb-dump` for backups |
| `clamav-daemon`, `clamav-freshclam` | Virus scanner and its signature updates |
| `certbot`, `python3-certbot-apache` | Free TLS certificates from Let's Encrypt |
| `git` | Installing and upgrading Kneppetelt |

`sodium` (encryption), `fileinfo` (file type detection) and `openssl` are built into
Ubuntu's PHP; no extra packages are needed. **Do not install the `php` meta-package or
`libapache2-mod-php`**: they switch Apache to the older prefork MPM.

Check the versions:

```bash
php -v                      # 8.4 or newer
openssl version             # 3.5 or newer
apache2 -v
mariadb --version
```

## 4. Configure PHP

Kneppetelt uploads large files in 8 MB chunks, so PHP's upload limits can stay small.
Create one override file for both PHP-FPM and the command line (the commands detect your
PHP version):

```bash
PHPV=$(php -r 'echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;')
sudo tee /etc/php/$PHPV/mods-available/kneppetelt.ini > /dev/null <<'EOF'
; priority=99
; Kneppetelt settings. See INSTALL.md, section 4. Loaded after the defaults.
expose_php = Off
display_errors = Off
log_errors = On
date.timezone = UTC

; Upload chunks are 8 MB; leave headroom.
upload_max_filesize = 16M
post_max_size = 16M

; Kneppetelt always works in UTC itself; this only affects PHP's own messages.
; Finishing an upload hashes and virus-scans the file. 5 minutes covers 100 MB
; scans on modest hardware. (Time spent streaming downloads does not count.)
max_execution_time = 300
memory_limit = 256M

; OPcache is on by default; make sure it is.
opcache.enable = 1
opcache.validate_timestamps = 1
EOF
sudo phpenmod -v $PHPV kneppetelt
sudo systemctl restart php$PHPV-fpm
php -i | grep -E 'upload_max_filesize|post_max_size'    # 16M
```

The default PHP-FPM pool (`www`, running as `www-data`) is fine. If the server also runs
other PHP sites, give Kneppetelt its own pool and user instead.

## 5. Create the database

Ubuntu's MariaDB lets the system `root` user connect through the local socket, with no
password over the network. Keep it that way and create a dedicated database user:

```bash
sudo mariadb-secure-installation     # answer: switch to unix_socket = n (already), remove anonymous users = y,
                                     # disallow root login remotely = y, remove test database = y
sudo mariadb <<'SQL'
CREATE DATABASE kneppetelt CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER 'kneppetelt'@'localhost' IDENTIFIED BY 'REPLACE-WITH-A-LONG-RANDOM-PASSWORD';
GRANT ALL PRIVILEGES ON kneppetelt.* TO 'kneppetelt'@'localhost';
FLUSH PRIVILEGES;
SQL
```

Generate the password with `openssl rand -base64 24`, and keep it: the installer asks for it.

MariaDB listens only on `127.0.0.1` by default (`bind-address` in
`/etc/mysql/mariadb.conf.d/50-server.cnf`). Leave it like that.

## 6. Set up ClamAV

```bash
sudo systemctl enable --now clamav-freshclam    # downloads signatures (first run takes a few minutes)
sudo systemctl status clamav-freshclam          # wait until it reports the database is up to date
sudo systemctl enable --now clamav-daemon
```

clamd will not start until the first signature download has finished. Check that it
answers:

```bash
ls -l /var/run/clamav/clamd.ctl                  # the socket Kneppetelt uses
echo PING | sudo -u www-data socat - UNIX-CONNECT:/var/run/clamav/clamd.ctl   # PONG  (apt install socat)
```

Kneppetelt sends each file's bytes to clamd (the `INSTREAM` command), so clamd does not need
access to the storage folder. It does need to accept large streams. Edit
`/etc/clamav/clamd.conf` and set:

```
StreamMaxLength 4000M
MaxFileSize 4000M
MaxScanSize 4000M
```

Then `sudo systemctl restart clamav-daemon`. 4000 MB is clamd's maximum. Files larger than
that are marked "not scanned" in standard spaces and refused in sensitive spaces.

On Ubuntu, `clamd.conf` is managed by debconf. To keep your edits across package upgrades,
make the same changes with `sudo dpkg-reconfigure clamav-daemon` if your edits get reset.

If your clamd socket is somewhere else, or clamd runs on another host, set `scan.socket` in
Kneppetelt's configuration (step 10), e.g. `tcp://10.0.0.5:3310`.

## 7. Get the code and set permissions

The repository folder is the web root. Good practice is that **the web server can read the
code but cannot change it**; only `var/` (logs, temporary files) is writable by `www-data`.

```bash
sudo git clone https://github.com/stokkeland/kneppetelt.git /var/www/kneppetelt
cd /var/www/kneppetelt

# Code owned by root, readable by everyone, writable by nobody else.
sudo chown -R root:root /var/www/kneppetelt
sudo find /var/www/kneppetelt -type d -exec chmod 755 {} +
sudo find /var/www/kneppetelt -type f -exec chmod 644 {} +
sudo chmod 755 bin/kneppetelt

# Runtime data: writable by the web server only.
sudo chown -R www-data:www-data var
sudo chmod 750 var

# The installer writes config/local.php (it holds secrets). Let www-data write the
# folder for now; step 10 locks it down again.
sudo chown www-data:www-data config
```

Create the folder for uploaded files, **outside the web root**:

```bash
sudo mkdir -p /srv/kneppetelt/storage
sudo chown -R www-data:www-data /srv/kneppetelt
sudo chmod 750 /srv/kneppetelt /srv/kneppetelt/storage
```

If `/srv/kneppetelt` is a separate disk, mount it before creating the folder, and add it to
`/etc/fstab` with `nodev,nosuid,noexec` options: nothing in it should ever be executed.

Git refuses to work in a repository owned by another user unless told it is safe. Since
upgrades run `git pull` as root:

```bash
sudo git config --system --add safe.directory /var/www/kneppetelt
```

## 8. Configure Apache

Enable the modules Kneppetelt needs, and use PHP-FPM with the event MPM:

```bash
PHPV=$(php -r 'echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;')
sudo a2dismod php$PHPV mpm_prefork 2>/dev/null || true
sudo a2enmod mpm_event proxy_fcgi setenvif rewrite headers ssl http2
sudo a2enconf php$PHPV-fpm
sudo a2dissite 000-default
```

Hide version details from error pages and headers. In
`/etc/apache2/conf-available/security.conf` set:

```apache
ServerTokens Prod
ServerSignature Off
TraceEnable Off
```

Create `/etc/apache2/sites-available/kneppetelt.conf`:

```apache
# Kneppetelt. See INSTALL.md, section 8.

# Plain HTTP: only redirects to HTTPS (and lets certbot renew certificates).
<VirtualHost *:80>
    ServerName files.example.com
    RewriteEngine On
    RewriteCond %{REQUEST_URI} !^/\.well-known/acme-challenge/
    RewriteRule ^ https://%{SERVER_NAME}%{REQUEST_URI} [R=301,L]
</VirtualHost>

<VirtualHost *:443>
    ServerName files.example.com
    DocumentRoot /var/www/kneppetelt

    Protocols h2 http/1.1

    <Directory /var/www/kneppetelt>
        # Kneppetelt's own .htaccess files do the routing and access rules.
        AllowOverride All
        Options -Indexes +SymLinksIfOwnerMatch
        Require all granted
        # Pass "Authorization: Bearer" to PHP-FPM, for personal API tokens on /api.
        CGIPassAuth On
    </Directory>

    # Defence in depth: these folders are also closed by their own .htaccess,
    # but deny them here too in case an .htaccess is ever lost or edited.
    <DirectoryMatch "^/var/www/kneppetelt/(\.git|src|config|templates|migrations|bin|var|lang|docs|tests|tools|vendor)(/|$)">
        Require all denied
    </DirectoryMatch>

    # Upload chunks are 8 MB; refuse anything much bigger.
    LimitRequestBody 33554432

    # Finishing a large upload (hash + virus scan) can take a few minutes.
    ProxyTimeout 600

    # Logs. Links to shared files carry secret tokens in the path (/s/... and
    # /r/..., from phase 3), so log those requests without the path.
    SetEnvIf Request_URI "^/(s|r)/" kneppetelt_secret_path
    LogFormat "%h %l %u %t \"%m [link] %H\" %>s %O \"-\" \"%{User-Agent}i\"" kneppetelt_masked
    CustomLog ${APACHE_LOG_DIR}/kneppetelt-access.log combined env=!kneppetelt_secret_path
    CustomLog ${APACHE_LOG_DIR}/kneppetelt-access.log kneppetelt_masked env=kneppetelt_secret_path
    ErrorLog ${APACHE_LOG_DIR}/kneppetelt-error.log

    # TLS: the certificate lines are added in section 9.
    SSLEngine on
</VirtualHost>
```

The combined log format records the `Referer` header. Kneppetelt sends
`Referrer-Policy: no-referrer`, so browsers do not leak link tokens to other sites, but the
masked format above logs `"-"` for those requests anyway.

Enable the site **after** getting a certificate (next section), because Apache refuses to
start an `SSLEngine on` site without one.

## 9. TLS certificate and post-quantum key exchange

Get a certificate from Let's Encrypt. Start with a temporary HTTP-only site so certbot can
prove you control the name:

```bash
sudo tee /etc/apache2/sites-available/kneppetelt-bootstrap.conf > /dev/null <<'EOF'
<VirtualHost *:80>
    ServerName files.example.com
    DocumentRoot /var/www/html
</VirtualHost>
EOF
sudo a2ensite kneppetelt-bootstrap
sudo systemctl reload apache2
sudo certbot certonly --apache -d files.example.com
sudo a2dissite kneppetelt-bootstrap
```

Add the certificate to the HTTPS virtual host in `kneppetelt.conf`, below `SSLEngine on`:

```apache
    SSLCertificateFile    /etc/letsencrypt/live/files.example.com/fullchain.pem
    SSLCertificateKeyFile /etc/letsencrypt/live/files.example.com/privkey.pem
```

Then configure TLS server-wide, with hybrid post-quantum key exchange (see
[docs/design.md](docs/design.md#security-and-cryptography)). Create
`/etc/apache2/conf-available/kneppetelt-tls.conf`:

```apache
# Modern TLS only. TLS 1.2 is kept for older clients.
SSLProtocol             -all +TLSv1.3 +TLSv1.2
SSLHonorCipherOrder     off
SSLSessionTickets       off

# Key exchange: hybrid post-quantum ML-KEM first, classic curves as fallback.
# Needs OpenSSL 3.5 or newer.
SSLOpenSSLConfCmd       Groups X25519MLKEM768:X25519:secp384r1

# TLS 1.2 cipher suites (TLS 1.3 suites are fine by default).
SSLCipherSuite          ECDHE-ECDSA-AES256-GCM-SHA384:ECDHE-RSA-AES256-GCM-SHA384:ECDHE-ECDSA-CHACHA20-POLY1305:ECDHE-RSA-CHACHA20-POLY1305:ECDHE-ECDSA-AES128-GCM-SHA256:ECDHE-RSA-AES128-GCM-SHA256

# No OCSP stapling: Let's Encrypt stopped running OCSP in 2025.
```

Enable everything:

```bash
sudo a2enconf kneppetelt-tls
sudo a2ensite kneppetelt
sudo apache2ctl configtest          # "Syntax OK"
sudo systemctl reload apache2
```

Certbot installs a timer that renews certificates automatically. Check it with
`sudo certbot renew --dry-run`.

Check that post-quantum key exchange is used:

```bash
openssl s_client -connect files.example.com:443 -groups X25519MLKEM768 </dev/null 2>/dev/null | grep -i "group"
# Expect: Negotiated TLS1.3 group: X25519MLKEM768
```

Current Chrome, Edge, Firefox and Safari negotiate `X25519MLKEM768` automatically.
Kneppetelt itself sends `Strict-Transport-Security` on HTTPS responses.

## 10. Run the installer

The installer checks the requirements, asks for the site address and database details,
writes `config/local.php` with newly generated encryption keys, creates the database
tables, and creates the first administrator:

```bash
cd /var/www/kneppetelt
sudo -u www-data php bin/kneppetelt install
```

Answers:

| Question | Answer |
|----------|--------|
| Public URL | `https://files.example.com` |
| Host / port | `localhost` / `3306` |
| Database name / user | `kneppetelt` / `kneppetelt` |
| Database password | from step 5 |
| First administrator | your email address and name |

For the first administrator, the installer asks for a password (or press Enter to use a
generated one) and shows a **QR code in the terminal**: scan it with an authenticator app
(Microsoft Authenticator, Google Authenticator, 1Password...) and type the code it shows.
Store the **recovery codes** it prints somewhere safe. This avoids depending on email,
which is not set up yet.

Now lock the configuration down. It holds the database password and the encryption key:

```bash
sudo chown root:www-data config config/local.php
sudo chmod 750 config
sudo chmod 640 config/local.php
```

**Back up `config/local.php` somewhere safe, away from the server** (a password manager is
good). Without the `app.key` in it, stored secrets (email API keys, Azure keys,
authenticator secrets) cannot be decrypted after a restore.

Optional settings go in `config/local.php` too (see `config/defaults.php` for all of
them), for example:

```php
'scan' => ['socket' => 'unix:///var/run/clamav/clamd.ctl'],
'log' => ['driver' => 'syslog'],
```

There are two kinds of settings, and each has its own commands:

| Kind | Where it lives | List | Explain | Change |
|------|----------------|------|---------|--------|
| **File configuration:** database login, `app.base_url`, keys, logging, ClamAV, upload limits, `modules.disabled` | `config/local.php`, over `config/defaults.php` | `config:list` | `config:doc KEY` | Edit `config/local.php` |
| **Runtime settings:** sign-in rules, link limits, email service, retention, branding | the database | `settings:list` | `settings:doc KEY` | Administration → Settings, or `settings:set` |

```bash
sudo -u www-data php bin/kneppetelt config:list          # L = local.php, D = default; secrets hidden
sudo -u www-data php bin/kneppetelt config:doc scan.socket
```

`config:list` also warns about keys in `config/local.php` that do not exist, which are
usually typos.

Then run the full check:

```bash
sudo -u www-data php bin/kneppetelt check
```

It tests PHP, the database, clamd, every storage, and **requests private paths such as
`/config/local.php` and `/.git/HEAD` from the public address to prove they cannot be
downloaded**. Fix anything marked `FAIL` before going further. Warnings about email and
cron are expected until sections 11 and 13 are done.

## 11. Cron

One line runs all maintenance (sending email, virus scans of large files, cleaning up
sessions, the trash, and old records):

```bash
echo '* * * * * www-data /usr/bin/php /var/www/kneppetelt/bin/kneppetelt cron' | sudo tee /etc/cron.d/kneppetelt
sudo chmod 644 /etc/cron.d/kneppetelt
```

Check after a couple of minutes: `sudo -u www-data php bin/kneppetelt cron:list`. The
admin overview page also shows when each task last ran.

## 12. First steps in the admin area

Sign in at `https://files.example.com/` with the administrator account, then:

1. **Administration → Storage → Add local folder:** `/srv/kneppetelt/storage`. (Or add an
   Azure Blob container: account name, container, and an access key from the storage
   account's *Access keys* page.)
2. **Administration → Groups:** create a group, e.g. "Accounting", and add staff.
   Make one or two of them group manager, to look after its members and guests.
3. **Administration → Spaces → New space:** choose the storage, a name, standard or
   sensitive, and a quota. Then give the group access on the space's page, and
   choose its role there (manager, contributor, sharer, viewer, own files only).
4. **Administration → Users → New user** for each staff member. They get an invitation
   email (once email is set up) to choose a password.
5. Optional: receiving large files over SFTP straight into a space. See
   [docs/sftp-setup.md](docs/sftp-setup.md).
6. Optional: **Administration → Sign-in** for single sign-on with Microsoft Entra ID, and
   automatic accounts by domain. Follow [docs/entra-id-setup.md](docs/entra-id-setup.md),
   which also covers break-glass accounts and turning off passwords for staff.

## 13. Email

Kneppetelt sends sign-in codes, invitations and notifications through Resend or SendGrid.
Until one is configured, emails are written to `var/log/mail.log` instead (fine for
testing, not for real users).

1. In your provider's dashboard, **verify your sending domain** and add the DNS records it
   gives you: SPF, DKIM, and a DMARC record such as
   `_dmarc.example.com TXT "v=DMARC1; p=quarantine; rua=mailto:dmarc@example.com"`.
2. Create an API key with permission to send only.
3. **Resend:** keep *click tracking* switched **off** for the domain. Tracking rewrites
   links, which would send share-link tokens through the provider. (Kneppetelt switches
   tracking off itself for SendGrid.)
4. In **Administration → Settings → Email**, choose the driver, enter the sender address
   (on the verified domain), the sender name and the API key. Keys are stored encrypted.
5. **Administration → Email → Send me a test email.**

## 14. Logs and log rotation

| Log | Location |
|-----|----------|
| Audit log (who did what) | The database: **Administration → Audit log**, or `bin/kneppetelt audit:tail` |
| Application errors | `/var/www/kneppetelt/var/log/app.log` (or syslog with `'log' => ['driver' => 'syslog']`) |
| Test email log | `/var/www/kneppetelt/var/log/mail.log` (log mail driver only; contains sign-in codes) |
| Apache | `/var/log/apache2/kneppetelt-*.log` (rotated by Ubuntu already) |

Rotate the application logs. Create `/etc/logrotate.d/kneppetelt`:

```
/var/www/kneppetelt/var/log/*.log {
    weekly
    rotate 12
    compress
    delaycompress
    missingok
    notifempty
    create 0640 www-data www-data
}
```

Check the audit log's integrity now and then (or from monitoring, it exits with 1 on
failure): `sudo -u www-data php bin/kneppetelt audit:verify`.

## 15. Backups

Three things must be backed up, and restored together:

| What | How |
|------|-----|
| Database | `mariadb-dump --single-transaction kneppetelt`, daily. Example below. |
| Files | Everything in `/srv/kneppetelt/storage` (or Azure: enable soft delete and versioning on the container). |
| Configuration | `/var/www/kneppetelt/config/local.php`: once, and after any change. **Store it apart from the other backups**: it holds the encryption key. |

A simple daily database dump, kept for 14 days:

```bash
sudo mkdir -p /var/backups/kneppetelt && sudo chmod 700 /var/backups/kneppetelt
sudo tee /etc/cron.d/kneppetelt-backup > /dev/null <<'EOF'
30 2 * * * root mariadb-dump --single-transaction --routines --triggers kneppetelt | gzip > /var/backups/kneppetelt/db-$(date +\%F).sql.gz && find /var/backups/kneppetelt -name 'db-*.sql.gz' -mtime +14 -delete
EOF
```

Copy `/var/backups/kneppetelt` and `/srv/kneppetelt/storage` off the server with your
usual backup tool (restic, borg, a backup agent). **Test a restore** before relying on it.

## 16. Upgrading

```bash
cd /var/www/kneppetelt
sudo git pull                                        # as root: the code is owned by root
sudo -u www-data php bin/kneppetelt upgrade --backup
```

`upgrade` puts the site into maintenance mode, dumps the database to `var/backups/`,
checks the bundled libraries, applies database migrations, clears caches, takes the site
out of maintenance mode and runs `check`. If a step fails, the site stays in maintenance
mode so you can fix it; `bin/kneppetelt maintenance off` ends it manually.

Read `CHANGELOG.md` before upgrading: it lists anything that needs doing by hand. After
`git pull`, the permissions from section 7 still apply; new files arrive owned by root.

> **Upgrading to roles per space (migrations `0013`–`0015`):** a group now has one role in each
> space, instead of one role per member. Nobody's access changes, but groups whose members
> had different roles are split:
> - The group keeps all its members, and gets the weakest of their roles.
> - Members with a stronger role are also added to a new group, such as "Accounting –
>   Managers", which has that role in the same spaces.
> - If a group had both *viewer* and *own files only* members, it loses its own access and
>   each role gets a new group.
>
> Take a backup first (`upgrade --backup`), then look through **Administration → Groups** and
> rename or merge as you like. The audit log lists each change as `group.roles_converted`.

> **Upgrading to file expiry (migration `0012`):** files now expire, 60 days after upload
> by default. Files that already exist get **60 days from the upgrade**, and nothing is
> deleted at once. To keep a space's files forever, for example an archive, run this after
> the upgrade:
>
> ```bash
> sudo -u www-data php bin/kneppetelt space:expiry archive never --existing
> ```
>
> To turn expiry off for the whole site, use `settings:set items.default_expiry_days 0`,
> then the command above for each space whose existing files should stay.

## 17. Security checklist

- [ ] `bin/kneppetelt check` shows no `FAIL`, including the web exposure test.
- [ ] `app.base_url` starts with `https://`.
- [ ] `app.debug` is not set (it shows error details to visitors).
- [ ] `config/local.php` is mode 640, owned by root:www-data, and backed up off the server.
- [ ] Staff know not to store protected health information (PHI) or other regulated data, unless your compliance and security officers have approved it.
- [ ] The code is owned by root; only `var/` and the storage folder are writable by `www-data`.
- [ ] The storage folder is outside `/var/www`.
- [ ] Only ports 22, 80 and 443 are open (`sudo ufw status`).
- [ ] MariaDB listens on `127.0.0.1` only (`sudo ss -tlnp | grep 3306`).
- [ ] `openssl s_client` shows `X25519MLKEM768` (section 9).
- [ ] Email is set up with SPF, DKIM and DMARC, and the test email arrives.
- [ ] Cron runs (`bin/kneppetelt cron:list` shows recent runs).
- [ ] clamd answers and signatures update (`systemctl status clamav-freshclam`).
- [ ] Unattended upgrades are on.
- [ ] Backups run, and a restore has been tested.
- [ ] Every administrator has an authenticator app and stored recovery codes.

## 18. Troubleshooting

| Symptom | Likely cause and fix |
|---------|----------------------|
| `check` fails the web exposure test (a private path returns 200) | `AllowOverride All` is missing, or `mod_rewrite` is off. Check the `<Directory>` block and `sudo a2enmod rewrite`. |
| Every page is 404 or 403 | Same as above, or the vhost's `DocumentRoot` points at the wrong folder. |
| "Temporarily unavailable" on every page | Not installed yet (`config/local.php` missing), or maintenance mode is on: `bin/kneppetelt maintenance status`. |
| 500 errors | `var/log/app.log` and `/var/log/apache2/kneppetelt-error.log`. A common cause is `var/` not writable by `www-data`. |
| Uploads fail at once | `LimitRequestBody` too small, or PHP's `post_max_size` below 16M (section 4). |
| Uploads stay "Being scanned" | clamd is down or unreachable: `sudo systemctl status clamav-daemon` and `bin/kneppetelt check`. Files are released by cron once clamd answers. |
| Uploads over 4 GB refused in a sensitive space | Expected: they cannot be virus-scanned (decision 26). |
| Sign-in codes from the authenticator app are rejected | The server clock is wrong: `timedatectl status`. |
| No emails arrive | **Administration → Email** shows each message's status and error. Check the sender domain is verified. |
| "Settings unreadable (app key changed?)" on a storage | `config/local.php` was regenerated with a new key. Restore the original file, or open the storage and save its settings again. |
| `git pull` says "dubious ownership" | Run the `safe.directory` command in section 7. |

## 19. Installing in a subdirectory

Kneppetelt can also live under a path of an existing site, such as
`https://www.example.com/files/`. Clone it outside that site's document root and add an
`Alias` to the existing HTTPS virtual host:

```apache
Alias /files /var/www/kneppetelt
<Directory /var/www/kneppetelt>
    AllowOverride All
    Options -Indexes +SymLinksIfOwnerMatch
    Require all granted
</Directory>
<DirectoryMatch "^/var/www/kneppetelt/(\.git|src|config|templates|migrations|bin|var|lang|docs|tests|tools|vendor)(/|$)">
    Require all denied
</DirectoryMatch>
```

Use `https://www.example.com/files` as the public URL in the installer. The `.htaccess`
rules work out the subdirectory by themselves; no `RewriteBase` edit is needed. Note that
the other site then shares the host name, its cookies and its security headers with
Kneppetelt; a dedicated host name (`files.example.com`) is the better choice.
