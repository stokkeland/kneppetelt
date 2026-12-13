# Command line and API tokens

`bin/kneppetelt` runs on the server as the web server user:

```bash
cd /var/www/kneppetelt
sudo -u www-data php bin/kneppetelt help            # all commands
sudo -u www-data php bin/kneppetelt help share      # one command in detail
```

## Who a command acts as

Commands fall into two kinds:

| Kind | Commands | Credential |
|------|----------|------------|
| **System commands** | `install`, `upgrade`, `migrate`, `check`, `maintenance`, `cron`, `audit`, `mail` | Shell access as the web server user. Audited as `cli`. |
| **People's actions** | `file`, `share`, `request` (staff); `user`, `group`, `space`, `module`, `settings`, `token` (admin) | A **personal API token** with `--token=…` or `KNEPPETELT_TOKEN`. |

With a token, a command acts as the token's owner:
- It has exactly the owner's rights, which are checked by the same rules as the web pages.
- The audit log records it under the owner's name.

The rules for each kind of command:
- **Staff actions** (`file`, `share`, `request`) always need a token, because rights belong
  to people.
- **Admin actions** need an admin's token. They also run without a token, as the local
  system. One exception: group managers can manage their own group's members with their
  own token.
- **Server-only actions:** setting passwords and creating break-glass accounts
  (`user:create`, `user:password`) are refused when a token is given. Someone must do them
  at the server.

## Personal API tokens

People make their own tokens on their **Account** page, under **API tokens**. An admin
can also make one from the shell:

```bash
sudo -u www-data php bin/kneppetelt token:create kim@example.com --name="Nightly export" --scope=read --days=90
```

- A token is shown **once**. Only a keyed hash is stored, so a lost token cannot be
  recovered: make a new one.
- **Scopes:** `write` (read and change) or `read` (read only, and on `/api` only `GET`).
- **Expiry:** every token expires, after at most 365 days. A person can have up to 20 live
  tokens.
- **When tokens stop working:** a token stops working at once when it is revoked (on the
  Account page or with `token:revoke`), or when its owner is disabled or locked.
- **Guests** cannot have tokens.
- **Treat a token like a password.** Prefer `KNEPPETELT_TOKEN` to `--token`, because
  command-line arguments can show up in the process list and in shell history.

## Examples

```bash
export KNEPPETELT_TOKEN=knp_...

# Files
php bin/kneppetelt file:list accounting/2026
php bin/kneppetelt file:upload accounting/2026 ./report.pdf

# Share a file by personal links (same rules and limits as the Share page)
php bin/kneppetelt share:create accounting/2026/report.pdf --mode=token \
    --title="Annual report" --emails="anna@client.example, bob@client.example" --days=14
php bin/kneppetelt share:list --json
php bin/kneppetelt share:revoke 01a2...

# Ask a client for files
php bin/kneppetelt request:create client-inbox --mode=token --title="Tax documents" \
    --emails="client@example.org" --extensions="pdf,jpg" --max-files=20

# Admin
php bin/kneppetelt group:add-member Accounting kim@example.com contributor
php bin/kneppetelt space:create projects --name="Projects" --storage="Main disk"
php bin/kneppetelt space:grant projects Accounting
php bin/kneppetelt user:update kim@example.com --type=admin
php bin/kneppetelt module:disable feature.receiving
php bin/kneppetelt settings:set links.default_ttl_days 14
```

Every `list` and `create` action takes `--json` for scripts.

## Calling the API from other machines

Scripts on other machines can call `/api` over HTTPS with a token in an `Authorization`
header:

```bash
curl -H "Authorization: Bearer $KNEPPETELT_TOKEN" ...
```

Rules for API tokens:
- Tokens work only under `/api/`. They never sign anyone in to the web pages.
- With a token, no session or CSRF token is needed.
- `read` tokens can only make `GET` requests.

At present the API covers uploads:

1. `POST /api/uploads` with the JSON body `{"space": "<space id>", "parent": "<folder id or empty>", "name": "file.pdf", "size": 12345}`.
   The answer gives `upload` (an ID) and `chunkBytes`.
2. `PUT /api/uploads/{upload}?offset=N` with the raw bytes of each chunk, in order.
3. `POST /api/uploads/{upload}/complete`.

`bin/kneppetelt file:upload` uses the same steps, so it is the reference.

Apache must pass the `Authorization` header through to PHP-FPM. Kneppetelt's `.htaccess`
does this. The vhost in [INSTALL.md](../INSTALL.md) also sets `CGIPassAuth On`.
