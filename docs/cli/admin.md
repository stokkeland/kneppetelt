# Administration commands

These commands do the same as the **Administration** pages on the website. You can run
them in two ways:
- **without a token:** as the local system, audited as `cli`
- **with an administrator's token:** audited under that admin's name

See [Who a command acts as](README.md#who-a-command-acts-as).

## user

```bash
php bin/kneppetelt user:list [--type=admin|staff|guest] [--json]
php bin/kneppetelt user:create --email=kim@example.com --name="Kim Berg" [--type=admin|staff] [--invite] [--totp]
php bin/kneppetelt user:update kim@example.com [--name="Kim Berg"] [--type=admin|staff]
php bin/kneppetelt user:disable kim@example.com
php bin/kneppetelt user:enable kim@example.com
php bin/kneppetelt user:unlock kim@example.com
php bin/kneppetelt user:password kim@example.com       # asks for the new password
php bin/kneppetelt user:reset-mfa kim@example.com      # removes app and recovery codes; the user is emailed
php bin/kneppetelt user:invite kim@example.com         # sends the invitation again
```

`user:create` without `--invite` asks for a password, and the account is active at once.
With `--invite` the person gets an email to choose one. `--totp` shows a QR code in the
terminal to set up an authenticator app straight away.

**Break-glass (emergency) accounts** are administrators who may still use a password after
staff are required to use Microsoft sign-in:

```bash
php bin/kneppetelt user:create --break-glass --email=emergency@example.com --name="Emergency admin"
```

They need a password of at least 20 characters (setting `auth.break_glass.min_length`) and
an authenticator app. Every sign-in is emailed to all administrators. See
[../entra-id-setup.md](../entra-id-setup.md).

`user:create` and `user:password` only work without a token, at the server.

## group

```bash
php bin/kneppetelt group:list [--json]
php bin/kneppetelt group:create Accounting [--description="Finance team"]
php bin/kneppetelt group:members Accounting [--json]
php bin/kneppetelt group:add-member Accounting kim@example.com
php bin/kneppetelt group:add-member Accounting ana@example.com manager
php bin/kneppetelt group:remove-member Accounting kim@example.com
```

`GROUP` is the name or ID. Add `manager` to make someone a group manager, who looks after the
group's members and guests; the default is `member`. Running `group:add-member` for an
existing member changes this. What the group may do with files is set per space, with
`space:grant`. Group managers can use their own token on their group's members, but only an administrator can
create groups.

## space

```bash
php bin/kneppetelt space:list [--json]
php bin/kneppetelt space:create projects --name="Projects" --storage="Main disk" \
    [--kind=share|inbox] [--classification=standard|sensitive] [--quota-gb=50] [--root=projects]
php bin/kneppetelt space:grant projects Accounting contributor
php bin/kneppetelt space:expiry projects 90                    # new files expire after 90 days
php bin/kneppetelt space:expiry archive never --existing       # and files already there never expire
php bin/kneppetelt space:reindex projects
```

`space:grant` gives a group access with a role: `manager`, `contributor`, `sharer`,
`viewer` or `owned_only`. Run it again to change the role. People in several groups get the strongest
role.

`--storage` takes the storage's name or ID. Add storages on the website (**Administration →
Storage**), where they are tested when saved.

`space:reindex` compares the space with its folder in the storage. It is also how files
delivered over SFTP are picked up; see [../sftp-setup.md](../sftp-setup.md).
- new files are added and scanned
- missing files go to the trash
- files whose size changed are scanned again
- files changed in the last 5 minutes (`spaces.pickup_settle_seconds`), and temporary upload
  names such as `.filepart`, are listed as still arriving and left for the next run
- names Kneppetelt cannot use are listed as skipped

## module

```bash
php bin/kneppetelt module:list [--json]
php bin/kneppetelt module:disable feature.receiving
php bin/kneppetelt module:enable feature.receiving
```

To keep a module off for good, list it under `modules.disabled` in `config/local.php`. The
website and this command then cannot turn it on.

## settings

```bash
php bin/kneppetelt settings:list [--json]
php bin/kneppetelt settings:get links.default_ttl_days
php bin/kneppetelt settings:doc links.default_ttl_days          # same as settings:get KEY --doc
php bin/kneppetelt settings:list --doc [--json]                 # documentation for every setting
php bin/kneppetelt settings:set links.default_ttl_days 14
php bin/kneppetelt settings:set themes.available light,dark      # lists use commas
php bin/kneppetelt settings:set auth.mfa_remember_days 14         # "remember this device" length; 0 = off
php bin/kneppetelt settings:set mail.resend_api_key             # secret: asked for, not echoed
php bin/kneppetelt settings:reset links.default_ttl_days
```

`settings:list` marks where each value comes from:

```
S  links.default_ttl_days                 14
L  mail.driver                            'resend'
D  links.max_ttl_days                     365
```

| Mark | Source |
|------|--------|
| **S** | Set here: on the Settings page or with `settings:set`. Stored in the database, and wins over the files. |
| **L** | `config/local.php`, the server's configuration file. |
| **D** | The built-in default, from `config/defaults.php`. |

`--doc` explains a setting, using the same label and explanation as the Settings page:

```
links.default_ttl_days - Link lifetime, standard files (days)
  Default when creating a link.

  Shown in:  Administration > Settings > Sharing
  Type:      whole number from 1 to 3650
  Current:   14   [S] set here (Administration > Settings or settings:set)
  Default:   30   (config/defaults.php)
  local.php: not set

  Change:  php bin/kneppetelt settings:set links.default_ttl_days VALUE
  Undo:    php bin/kneppetelt settings:reset links.default_ttl_days   (back to the default)
```

Secret values are never shown, only whether one is set. A mistyped key suggests similar
names.

`settings:reset KEY` forgets an **S** value, so the **L** or **D** value applies again.
`settings:get` prints only the value when its output goes to a script, and adds the source
on a terminal. Every change and reset is recorded in the audit log.

Validation is the same as on the website. For example, turning off `local` in
`auth.corp.allowed_providers` is refused until a Microsoft provider is enabled.

## token

```bash
php bin/kneppetelt token:create kim@example.com --name="Nightly export" [--scope=read|write] [--days=90] [--json]
php bin/kneppetelt token:list [kim@example.com] [--json]
php bin/kneppetelt token:revoke 01a2b3c4-...
```

The token is printed once and only its hash is stored. People can also manage their own
tokens on their **My account** page. See [Scripting and the API](scripting.md).
