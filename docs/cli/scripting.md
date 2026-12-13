# Scripting and the API

## Personal API tokens

A token (`knp_…`) acts as its owner, with the owner's current rights.

**Where tokens come from:**
- people make their own under **My account → API tokens** on the website
- administrators can make them with `token:create`

**Rules:**
- **Scope:** `write` (read and change) or `read` (only reading; on `/api`, only `GET`).
- **Expiry:** every token expires, after at most 365 days. A person can have at most 20
  live tokens.
- **Shown once:** only a keyed hash is stored. A lost token cannot be recovered; make a new
  one.
- **When tokens stop:** when revoked, when they expire, or when their owner is disabled or
  locked. Guests cannot have tokens.
- **Use and audit:** each token's last use and address are shown on the owner's account
  page. Actions are audited under the owner's name.

Keep tokens out of shell history and process lists: put them in `KNEPPETELT_TOKEN`, for
example from a file readable only by the script's user:

```bash
export KNEPPETELT_TOKEN="$(cat /etc/kneppetelt/export.token)"
php /var/www/kneppetelt/bin/kneppetelt file:upload reports/daily ./daily.csv
```

## JSON output

`list` and `create` actions take `--json`:

```bash
php bin/kneppetelt share:list --json | jq -r '.[] | select(.state == "live") | .id'
link=$(php bin/kneppetelt share:create reports/q4.pdf --mode=public --title=Q4 --json | jq -r .public_url)
```

Errors go to standard error with exit code `1`; usage errors give `2`.

## The HTTP API

Scripts on other machines can call `/api` over HTTPS with a token in an `Authorization`
header:

```
Authorization: Bearer knp_...
```

Rules for API tokens:
- A token works only under `/api/`, and never signs anyone in to the web pages.
- With a token, no session cookie or CSRF token is needed.
- A `read` token can only make `GET` requests.
- An unknown, expired or revoked token gets `401`.

### Upload a file

```bash
TOKEN=knp_...
BASE=https://files.example.com
SPACE=<space ID>      # the space's "id" from `bin/kneppetelt space:list --json`

start=$(curl -s -H "Authorization: Bearer $TOKEN" -H 'Content-Type: application/json' \
  -d "{\"space\":\"$SPACE\",\"parent\":\"\",\"name\":\"report.pdf\",\"size\":$(stat -c %s report.pdf)}" \
  "$BASE/api/uploads")
id=$(echo "$start" | jq -r .upload)
chunk=$(echo "$start" | jq -r .chunkBytes)

offset=0
size=$(stat -c %s report.pdf)
while [ "$offset" -lt "$size" ]; do
  tail -c +$((offset + 1)) report.pdf | head -c "$chunk" > /tmp/part
  offset=$(curl -s -H "Authorization: Bearer $TOKEN" -X PUT --data-binary @/tmp/part \
    "$BASE/api/uploads/$id?offset=$offset" | jq -r .received)
done

curl -s -H "Authorization: Bearer $TOKEN" -X POST "$BASE/api/uploads/$id/complete"
```

| Call | Body | Answer |
|------|------|--------|
| `POST /api/uploads` | JSON `{space, parent, name, size}`; `parent` is a folder ID or empty for the space root | `201 {upload, chunkBytes, received}` |
| `PUT /api/uploads/{id}?offset=N` | Raw bytes of the next chunk, starting at `N` | `{received}`. A wrong offset gives `409` with the offset the server has. |
| `GET /api/uploads/{id}` | none | How much has arrived, to resume |
| `POST /api/uploads/{id}/complete` | none | `201 {item, name, scan}` once the file is stored. `scan` is usually `pending`. |
| `DELETE /api/uploads/{id}` | none | Abandons the upload |

Errors are JSON, `{"error": "...", "code": "..."}`, with status `4xx`.

The `file:upload` command uses the same steps on the server, and is the simpler choice
where a shell is available.

### Apache

Apache with PHP-FPM drops the `Authorization` header unless told otherwise. Kneppetelt's
`.htaccess` passes it on, and the vhost in [INSTALL.md](../../INSTALL.md) also sets
`CGIPassAuth On`. If tokens get `401` from a working setup, check these first.

## Not built yet

- A remote mode for the command-line tool (`--url`), to run commands against another
  server.
- API calls beyond uploads.
