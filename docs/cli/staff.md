# Files, sharing and requests

These commands act as a person, so they always need that person's **personal API token**.
Make one on the website under **My account → API tokens**, then:

```bash
export KNEPPETELT_TOKEN=knp_...
```

Everything follows the same rules as the website: your roles, the virus scan, the
sensitive-file limits. Everything is audited under your name. With a **read-only** token,
only `list` actions work.

Spaces are named by their short name (slug), the part after `/app/spaces/` in the website
address. Paths use `/`, as in `accounting/2026/report.pdf`.

## file

```bash
php bin/kneppetelt file:list accounting
php bin/kneppetelt file:list accounting/2026 --json
php bin/kneppetelt file:upload accounting/2026 ./report.pdf
php bin/kneppetelt file:upload accounting/2026 ./export-tmp.csv --name="Sales 2026-12.csv"
```

`file:list` shows each item's scan state (`clean`, `pending`, `skipped`), size, expiry
date (or `never`) and name; folders end in `/`.

`file:upload` sends the file in parts, the same way as the browser. The new file is
**pending** until the virus scan, which usually takes seconds. Uploading a name that
already exists is refused.

## share

```bash
# Personal links by email
php bin/kneppetelt share:create accounting/2026/report.pdf --mode=token \
    --title="Annual report" --emails="anna@client.example, bob@client.example" \
    --days=14 --max-per-recipient=3 --verify-email --notify

# One link for anyone, with a passphrase
php bin/kneppetelt share:create marketing/brochure.pdf marketing/prices.pdf --mode=public \
    --title="Product info" --passphrase="tell them by phone" --max-total=100 --json

# People who sign in (required for sensitive files)
php bin/kneppetelt share:create board/minutes.pdf --mode=guest --title="Minutes" --users="chair@partner.example"

php bin/kneppetelt share:list [--all] [--json]
php bin/kneppetelt share:revoke 01a2b3c4-...
```

| Option | Meaning |
|--------|---------|
| `--mode` | `token` (personal links, the default), `public` (one link), `guest` (people who sign in) |
| `--title`, `--message` | Shown in the email and on the download page |
| `--emails` | For `token` mode: addresses, separated by commas or spaces |
| `--users` | For `guest` mode: email addresses of existing guest or staff accounts |
| `--days` | Lifetime. The default and maximum come from the settings |
| `--max-total`, `--max-per-recipient` | Download limits; leave out for none |
| `--passphrase` | For `public` mode, at least 8 characters |
| `--verify-email` | For `token` mode: recipients must confirm an emailed code |
| `--notify` | Email you on each completed download |

All files must be in one space and finished scanning. `share:create` prints the link ID and
end date, plus the address for `public` links. `share:list --all` includes the links of
spaces where you are a manager.

## request

```bash
php bin/kneppetelt request:create client-inbox --mode=token --title="Tax documents 2026" \
    --emails="client@example.org" --message="Please send your W-2 and receipts." \
    --days=21 --extensions="pdf,jpg,png" --max-files=30 --max-file-mb=50

php bin/kneppetelt request:create client-inbox --emails="anna@example.com" --title="CV upload" --json
php bin/kneppetelt request:list [--all] [--json]
php bin/kneppetelt request:close 01a2b3c4-...
```

`INBOX` is the short name of an inbox space where you may upload. Add `--verify-email` to make
email recipients confirm an emailed code before uploading. A sensitive inbox only
accepts `--mode=guest` with `--users=…`. Each request gets its own folder in the inbox, and
the files arrive there.
