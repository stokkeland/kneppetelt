# 06: Security and Cryptography

## Post-quantum position

The real quantum threat to a system like this is **harvest-now-decrypt-later** against
**key exchange**: someone records today's TLS traffic and decrypts it once a large quantum
computer exists. Symmetric ciphers and hashes with 256-bit keys or outputs stay secure
against known quantum attacks (Grover's algorithm only halves their effective strength).

The plan therefore makes three choices:

1. **Transport:** use hybrid post-quantum TLS key exchange at Apache.
2. **Application crypto:** use only symmetric algorithms and hashes, at 256-bit strength.
   Kneppetelt itself never uses RSA or elliptic-curve crypto, so it has no public-key
   operations of its own to migrate later.
3. **Third parties:** record honestly what we cannot control (below).

### Transport (Apache / OpenSSL)

The OpenSSL version in Ubuntu 26.04 (3.5 or later) supports **ML-KEM** (FIPS 203) and offers the
hybrid group **`X25519MLKEM768`** by default. Current Chrome, Edge, Firefox and Safari
already negotiate it. The install docs will include:

```apache
SSLProtocol             -all +TLSv1.3 +TLSv1.2
SSLOpenSSLConfCmd       Groups X25519MLKEM768:X25519:secp384r1
SSLHonorCipherOrder     off
Header always set Strict-Transport-Security "max-age=63072000; includeSubDomains"
```

`bin/kneppetelt check` will report which key-exchange group was negotiated with the site.
Certificates stay ECDSA or RSA (from Let's Encrypt or a business CA) until post-quantum
certificates are available on the public web. Certificate signatures are not exposed to
harvest-now attacks, so this is low risk.

### Application crypto choices

| Purpose | Algorithm | Notes |
|---------|-----------|-------|
| Password hashing | **Argon2id** (`password_hash`, m=64 MiB, t=3, p=1, tunable) | Memory-hard; quantum computers give no meaningful speed-up |
| Random tokens (links, sessions, API) | `random_bytes(32)` → 256-bit | Encoded as base64url |
| Token lookup hash | **HMAC-SHA3-256** keyed with a server pepper | A database leak alone does not reveal valid tokens |
| Secrets at rest (TOTP seeds, provider keys, re-viewable link tokens) | **XChaCha20-Poly1305** (libsodium AEAD), 256-bit key | Key comes from `config/local.php`. Key rotation is supported by key ID. |
| File checksums | **SHA-256** (receipts, compatibility) | Stored per item |
| Audit hash chain | **SHA3-256** | |
| TOTP | HMAC-SHA1 (RFC 6238) | Needed by authenticator apps; HMAC-SHA1 is not broken |

### Things outside our control

| Dependency | Crypto we cannot change | Mitigation |
|------------|-------------------------|------------|
| Entra ID tokens | RS256 signatures | They are validated over TLS from Microsoft's JWKS endpoint. Signatures are not exposed to harvest-now attacks. |
| Azure Blob, Resend and SendGrid APIs | Their TLS endpoints may not offer post-quantum key exchange yet | The OpenSSL client prefers hybrid groups and uses them as soon as each endpoint supports them |
| Browser storage, email delivery | Email between mail servers is not end-to-end encrypted | Links in email are bearer secrets, so sensitive files use `guest` mode, which requires login and MFA |

## Link tokens: store or not?

Decided: store `token_hash` (used for lookup) **and** `token_enc` (an encrypted copy).
Staff can then copy or resend a link later without creating a new one. This is acceptable
because every link has a time limit. The encrypted copy is **erased as soon as the link
ends** (expired, revoked, limit reached or items removed), and a cron job re-checks this.
Setting `links.store_retrievable_tokens = false` removes the encrypted copy for stricter
environments. Resending then generates a new token.

## Classification as a security control

Sensitive content can be reached only through authenticated, MFA-protected sessions. It
can never be moved into standard spaces. Its links are short-lived, and its emails do not
reveal file names. The movement and mode rules live in the central policy service, and
tests cover each rule. See [05](05-sharing-and-receiving.md#classification).

## Threat model (summary)

| Threat | Controls |
|--------|----------|
| Guessing or enumerating links | 256-bit tokens, rate limits on `/s/` and `/r/`, no sequential IDs |
| Link forwarded to the wrong person | `guest` mode (forced for sensitive content), or *token + email verify*; per-recipient revocation |
| Sensitive file leaked through a public link | Classification: sensitive content allows only `guest` mode and cannot move into standard spaces |
| Break-glass account abuse | 20+ character password, TOTP only, every login emailed to admins, optional IP allow-list |
| Automatic account creation abused | Rule matches the UPN domain plus the tenant ID, never the editable `email` claim; only staff can be created; admin rights are assigned by hand only; audited |
| Source or config readable over HTTP | `.htaccess` deny-all with an allow-list; `check` command; config can live outside the repo |
| Path traversal | Storage keys built from item IDs and sanitized names; driver refuses `..` and absolute paths |
| Malicious uploads | Size, extension and quota limits, ClamAV scanning (v1), served as attachment with `nosniff`, strict CSP |
| XSS / CSRF | Templates escape output by default, CSP without `unsafe-inline`, CSRF token on every state change |
| Session theft | `__Host-` cookies, session ID changed on login, idle and absolute timeouts |
| Credential stuffing | Argon2id, lockout with back-off, MFA, Entra for corp users |
| Insider tampering with history | Hash-chained audit log, export, an optional remote syslog copy |
| SQL injection | PDO prepared statements only, no string-built SQL |
| Token leak through Referer | `Referrer-Policy: no-referrer`, no third-party resources |

## Audit logging

- Every create, update, delete, share, download, upload, login, failed login, MFA change and
  settings change is logged, with actor, IP and details.
- Rows are append-only. The application DB user has no `UPDATE` or `DELETE` privilege on
  `audit_log` (documented as an optional hardening step), and retention purge runs under a
  separate maintenance user.
- `kneppetelt audit:verify` checks the hash chain.
- Admins can view, filter and export the log (CSV or JSON). Audit rows can also be
  forwarded to syslog or journald.
