# Command-line guide

`bin/kneppetelt` is the command-line tool. It runs on the server, in the application
folder, as the web server user:

```bash
cd /var/www/kneppetelt
sudo -u www-data php bin/kneppetelt help              # all commands
sudo -u www-data php bin/kneppetelt help share        # one command in detail
```

The examples in this guide leave out `sudo -u www-data`. Always run the tool as the web
server user, so the files it creates belong to that user.

The guide for people using the website is in [../help/](../help/README.md). The site shows
those pages under **Help**.

## Guides

| Guide | For | Contents |
|-------|-----|----------|
| [System commands](system.md) | Server operators | install, upgrade, version, migrate, check, config, maintenance, cron, audit, mail |
| [Administration](admin.md) | Administrators | users, groups, spaces, modules, settings, tokens |
| [Files, sharing and requests](staff.md) | Staff, scripts | file, share, request (needs a token) |
| [Scripting and the API](scripting.md) | Developers | tokens, `--json`, environment variables, `/api` with Bearer tokens |

## Who a command acts as

There are two kinds of commands:

| Kind | Commands | Credential | Audited as |
|------|----------|------------|------------|
| **System** | `install`, `upgrade`, `migrate`, `check`, `config`, `maintenance`, `cron`, `audit`, `mail` | Shell access as the web server user | `cli` (with the shell user's name) |
| **People's actions** | `file`, `share`, `request`; `user`, `group`, `space`, `module`, `settings`, `token` | A **personal API token** (`--token=…` or `KNEPPETELT_TOKEN`) | The token's owner |

With a token, a command has exactly its owner's rights. The same rules apply as on the
website, and the audit log records the owner's name.

- **Staff actions** (`file`, `share`, `request`) always need a token.
- **Admin actions** need an admin's token, or no token at all, in which case they run as the
  local system. Group managers can manage their own group's members with their own token.
- **Server-only:** setting passwords and creating break-glass accounts (`user:create`,
  `user:password`) are refused when a token is given.

## Global options

| Option | Meaning |
|--------|---------|
| `--token=knp_…` | Act as the token's owner. `KNEPPETELT_TOKEN` does the same and keeps the token out of the process list and shell history. |
| `--json` | Machine-readable output for list and create actions. |
| `--verbose` | Show the stack trace when something fails. |
| `--help` | Show the help for the command. |

Exit codes: `0` success, `1` the action failed (the message says why), `2` wrong usage.
