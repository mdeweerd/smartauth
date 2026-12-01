# SmartAuth Security Documentation

This document describes the security mechanisms implemented in the SmartAuth module and the configuration requirements for secure deployment.

## Table of Contents

1. [Configuration Requirements](#configuration-requirements)
2. [JWT Security](#jwt-security)
3. [Token Replay Prevention](#token-replay-prevention)
4. [Device UUID Validation](#device-uuid-validation)
5. [Rate Limiting](#rate-limiting)
6. [Input Sanitization](#input-sanitization)
7. [Logging and Audit](#logging-and-audit)
8. [Accepted Risks](#accepted-risks)
9. [Known Dependency Advisories](#known-dependency-advisories)
10. [Deployment Checklist](#deployment-checklist)

---

## Configuration Requirements

### smartAuthAppKey (CRITICAL)

The `$smartAuthAppKey` global variable is a **mandatory** secret key used in JWT signature generation. This key must be:

- **Defined** before any SmartAuth API call
- **At least 32 characters** long
- **Cryptographically random** (use `bin2hex(random_bytes(32))` to generate)
- **Kept secret** (never commit to version control, use environment variables)

#### How it works

The JWT signing key is constructed as:
```
key = salt (32 chars, per-token, stored in DB)
    + salt2 (16 chars, derived from device UUID)
    + smartAuthAppKey (your secret)
```

This design ensures that even if an attacker gains read access to the database (obtaining `salt`), they cannot forge tokens without knowing `smartAuthAppKey`.

#### Configuration example

```php
// In your application bootstrap (e.g., master.inc.php)
global $smartAuthAppKey;
$smartAuthAppKey = getenv('SMARTAUTH_SECRET_KEY');

// Or from Dolibarr configuration
$smartAuthAppKey = getDolGlobalString('SMARTAUTH_SECRET_KEY');
```

#### What happens if misconfigured

If `$smartAuthAppKey` is empty or less than 32 characters, the module will throw an exception:
```
SmartAuth configuration error: smartAuthAppKey must be defined and at least 32 characters
```

This prevents the application from running with a weak or missing secret.

---

## JWT Security

### Token Structure

SmartAuth uses the `token_id|jwt` format where:
- `token_id`: Database row ID for quick lookup and revocation
- `jwt`: Standard JWT (HS256 algorithm) containing the payload

### Token Types

| Type | Lifetime | Purpose |
|------|----------|---------|
| Access Token | 1 hour | API authentication |
| Refresh Token | 30 days, single use | Obtain new access tokens |
| Token family | 90 days (`SMARTAUTH_TOKEN_FAMILY_MAX_DAYS`, 0 = no bound) | One device session, opened by a login or a QR pairing |

Each refresh rotates the pair: the refresh token is spent and a new pair is
issued. The refresh token lifetime therefore bounds inactivity (a device left
unused for 30 days must log in again), and the family lifetime bounds the
session itself: past 90 days from the login, the next refresh answers 401
`Session expired. Please login again.` and the family is revoked, however
often the device was used.

### Token Payload

```json
{
  "jti": "unique-32-char-hex-id",
  "login": "user@example.com",
  "user_id": 123,
  "entity": 1,
  "token_type": "access|refresh",
  "family_id": 456,
  "device_id": 789,
  "refresh_count": 0,
  "exp": 1234567890
}
```

### Token Family

All tokens from a single login session belong to the same "family". If suspicious activity is detected (e.g., token replay), the entire family is revoked, forcing the user to re-authenticate on all devices.

---

## Token Replay Prevention

### The Problem

Without replay protection, an attacker who intercepts a refresh token could use it simultaneously with the legitimate user, obtaining their own valid token pair.

### Solution: JWT ID (jti)

Each token contains a unique `jti` (JWT ID) - a 32-character random hex string. When a refresh token is used:

1. The `jti` is extracted from the token (without signature verification)
2. An atomic INSERT is attempted into `llx_smartauth_jti_used` table
3. If INSERT succeeds: first use, continue with token validation
4. If INSERT fails (duplicate key): replay attack detected, revoke entire token family

### Why this works

The INSERT operation is **atomic** at the database level. Even if two identical requests arrive simultaneously, only one will succeed - the other will fail due to the PRIMARY KEY constraint.

### Database Schema

```sql
CREATE TABLE llx_smartauth_jti_used (
    jti VARCHAR(32) NOT NULL PRIMARY KEY,
    used_at INTEGER NOT NULL,
    token_id INTEGER DEFAULT NULL,
    INDEX idx_used_at (used_at)
);
```

### Cleanup

Old `jti` entries are automatically cleaned up (entries older than 30 days) with a 1% probability on each refresh request to avoid overhead.

### Backward Compatibility

Tokens created before the `jti` implementation (legacy tokens) will have `jti = null`. These tokens continue to work but do not benefit from replay protection. Users should re-authenticate to obtain new tokens with `jti`.

---

## Device UUID Validation

### Requirements

Every API request must include a valid device identifier in the `X-DeviceId` header. Accepted formats:

| Format | Pattern | Example |
|--------|---------|---------|
| UUID v4 (RFC 4122) | `xxxxxxxx-xxxx-xxxx-xxxx-xxxxxxxxxxxx` | `550e8400-e29b-41d4-a716-446655440000` |
| SHA256 hash | 64 hex characters | `a1b2c3d4...` (64 chars) |
| Hex identifier | 32-64 hex characters | `a1b2c3d4...` (32-64 chars) |

### Rejected Values

The following values are explicitly rejected to prevent client-side bugs from creating invalid devices:

- `undefined` (JavaScript undefined converted to string)
- `null` (JavaScript null converted to string)
- `NaN` (JavaScript NaN converted to string)
- `false`, `true` (JavaScript booleans converted to string)
- `0` (falsy value)
- Empty string

### Validation Flow

```
1. Raw value from X-DeviceId header
2. Check against blacklist (undefined, null, etc.)
3. Validate format via InputSanitizer::sanitizeUUID()
4. If invalid -> Exception thrown, request rejected
5. If valid -> Continue with authentication
```

### Why Device Tracking Matters

- **Security**: Each device has its own token salt (`salt2`), making tokens device-specific
- **Audit**: Track which devices access the account
- **Revocation**: Ability to revoke access for specific devices

---

## Rate Limiting

### Two-Layer Protection

| Layer | Identifier | Limit | Window | Purpose |
|-------|------------|-------|--------|---------|
| IP-based | Client IP | 10 attempts | 5 minutes | Prevent distributed attacks |
| Username-based | Login/email | 5 attempts | 15 minutes | Prevent targeted brute force |

### How it works

1. Before authentication, the attempt is written and counted in the same
   transaction (`RateLimiter::enforceLimit()`): a burst of parallel requests no
   longer reads the count of before the burst and passes all at once
2. If a limit is exceeded, the request is rejected with HTTP 429 and the
   refused attempt is not counted, so a flood does not extend its own window
3. A successful attempt is flagged afterwards (`markSucceeded()`) or released
   (`forgetAttempt()`), depending on the bucket
4. Under MVCC an uncommitted attempt of a concurrent transaction stays
   invisible to the count: requests landing in the same commit window can
   still pass together, the overshoot is bounded by that concurrency

### Configuration

Rate limiting parameters are defined in `RateLimiter.php` and can be adjusted:

```php
$rateLimiter->enforceLimit($identifier, $action, $max_attempts, $window_seconds, $countDenied);
```

`checkLimit()` followed by `recordAttempt()` is the non-atomic form: do not use
it on a new endpoint.

### Mail sending endpoints

Every public endpoint that sends a mail is limited per source address AND per
recipient address, so a sender rotating its addresses cannot flood one
mailbox: password reset (`password_reset` bucket, 3 per 15 minutes), resend of
the registration confirmation (cooldown `SMARTAUTH_REGISTER_RESEND_COOLDOWN`
per account), lookup by email (one mail per cooldown and 5 per day per
address). These limits are silent: the page answered is the same, so they
reveal nothing about the address.

### Client address behind a reverse proxy

The address used by the rate limiter comes from `RouteController::get_client_ip()`.
Without `SMARTAUTH_TRUSTED_PROXIES`, any peer of a loopback or RFC 1918 range
is trusted to set `X-Real-IP` / `X-Forwarded-For`: a client reaching SmartAuth
from the same private network can then choose the address it is counted
under. In production, set `SMARTAUTH_TRUSTED_PROXIES` to the addresses of the
reverse proxies (comma separated), or `SMARTAUTH_TRUST_PROXY_HEADERS=0` when
SmartAuth is exposed directly.

---

## Input Sanitization

### InputSanitizer Class

All user input is sanitized using the `InputSanitizer` class which provides:

| Method | Purpose |
|--------|---------|
| `sanitizeString()` | XSS protection via `htmlspecialchars()` |
| `sanitizeEmail()` | Email validation and normalization |
| `sanitizeUUID()` | UUID/hash format validation |
| `sanitizeIP()` | IP address validation |
| `sanitizeInt()` | Integer casting with bounds |
| `sanitizeBool()` | Boolean normalization |

### Route path parameters

The request body and query string go through `RouteController::sanitizeRequestData()`
(validation schema of the route, or `InputSanitizer::sanitizeAll()`). The
parameters captured in the route path (`{id}`, `{hash}`, `{path}`...) do not:
they are merged into the payload afterwards, raw, and take precedence over the
body. A sanitizer would change legitimate values there (a file name carrying
`&` for instance). Every controller, SmartAuth or a consumer module, must
therefore validate its path parameters itself: `(int)` cast for an id,
`InputSanitizer::sanitizeUUID()` for a UUID, an explicit pattern for a hash or
a file name, never a direct use in SQL or in a file path.

### Document references

The document listings of the API (`object/{type}/{id}/documents`, the batch
listing, the `linked_files` of the mappers and of the sync) return in
`share` a private reference built by `SmartFileRef` (`sa<ecm id>x<HMAC>`,
signed with `SMARTAUTH_JWT_KEY` and the entity). The download routes
(`?q=`, `file/{hash}`, the bundle) resolve it and then check the caller's
rights as for any download.

The `share` column of `llx_ecm_files` is never written by the API: in
Dolibarr it is the public link of a file, `document.php?hashp=<share>` serves
it without login. Older versions filled it for every listed document; those
values stay public until a Dolibarr user removes the share of the file. The
download routes still accept such a value, for the links published on
purpose and the values cached by the clients.

### SQL Injection Protection

All SQL queries use `$db->escape()` for parameter escaping. Example:

```php
$sql .= " WHERE rowid = '" . $db->escape($family_id) . "'";
```

### LogSanitizer Class

Sensitive data is masked before logging:

- IP addresses: `192.168.1.100` -> `192.168.xxx.xxx`
- Emails: `user@example.com` -> `us**@example.com`
- Tokens: `abc123...` -> `abc***`
- Salts: `abcdef12...` -> `abcd****`

---

## Logging and Audit

### What is logged

- All authentication attempts (success/failure)
- Token refresh operations
- Device creation/association
- Rate limiting events
- Security violations (replay attacks, invalid tokens)

### Log Levels

| Level | Usage |
|-------|-------|
| `LOG_DEBUG` | Detailed debugging (disable in production) |
| `LOG_INFO` | Normal operations |
| `LOG_WARNING` | Suspicious activity, rate limiting |
| `LOG_ERR` | Errors, security violations |

### Sensitive Data

All sensitive data is sanitized before logging using `LogSanitizer` to prevent credential leakage in log files.

---

## Accepted Risks

Weaknesses that were reviewed and kept, with the reason. Revisit them when the
reason stops being true.

- **Password reset quota spent by a third party.** The per-address bucket
  (3 requests per 15 minutes) counts every request, so someone sending three
  requests for an address delays the next link of its owner. Kept because
  each of these requests still mails a valid link to the owner, and the
  per-address limit is what stops the address from being flooded.
- **Response time reveals whether an account exists.** Reset and registration
  answer the same page in every case, but the SMTP send only happens when the
  account exists and takes longer. Closing it needs asynchronous mail sending.
  `/lookup-by-email` mails existing accounts by design, so the existence of an
  address is partly public anyway.
- **Scheduled purges run across entities.** `SmartAuth::doScheduledJob()`
  deletes or cancels expired rows of every entity: one cron job serves the
  whole instance, and a per-entity filter would leave the other entities
  unpurged. Only rows already past their expiry are touched.
- **Sync deletions visible by id.** A pull returns the tombstones of the
  caller's entity without the per-user visibility filter: a deleted object can
  no longer be loaded to check who could see it. Only the id and the deletion
  date of the row are returned, never its data.

## Known Dependency Advisories

`composer audit` reports the advisories below on the bundled dependencies. Each
one was analysed against the code that actually calls the package; the result
and the condition that would change it are recorded here.

### CVE-2025-45769 - firebase/php-jwt "weak encryption" (GHSA-2x45-7fc3-mxwq)

**Status: not exploitable in SmartAuth** (analysis of 2026-10-12).

- **Affected:** firebase/php-jwt < 7.0.0. SmartAuth pins `>=6.0 <6.10.1`
  (resolves to v6.10.0), the last line that runs on PHP 7.4, the module's
  minimum. php-jwt 7.x requires PHP 8.0.
- **What the advisory is about:** php-jwt 6.x signs and verifies with any key
  it is given, however short. The fix in 7.0.0 only adds length checks: an
  HMAC key must be at least as long as its hash (256 bits for HS256), an EC key
  at least its curve size (256 bits for ES256), an RSA key at least 2048 bits.
  No algorithm or signature code changed.
- **Why SmartAuth is not exposed:** every key SmartAuth hands to php-jwt already
  passes the 7.0.0 checks.

| Use | Algorithm | Key passed to php-jwt | 7.0.0 minimum |
|-----|-----------|-----------------------|---------------|
| Mobile JWT (`AuthController`) | HS256 | per-token salt (32 chars) + device salt + module key (`<MODULE>_JWT_KEY`, at least 32 chars; 64 hex chars from `random_bytes()` by default, a shorter stored value is replaced by `JwtKeyHelper::getKey()`) | 256 bits |
| VAPID header (`WebPushCrypto`) | ES256 | P-256 key generated by `VapidKeyHelper` | 256 bits |
| OAuth2 / OIDC tokens | RS256 | not signed or verified by php-jwt (`TokenService`, `JwtKeyHelper::verifyRs256()` use openssl directly); 2048-bit keys | 2048 bits |

  Verification always pins the algorithm (`new Key($key, 'HS256')`), so a token
  cannot pick a weaker one.
- **What keeps it true:** `test/phpunit/unit/JwtKeyHelperTest.php` fails if
  `JwtKeyHelper::MIN_KEY_LENGTH` drops below 32 bytes or `RSA_KEY_BITS` below
  2048. A new php-jwt call site must use a key that meets the table above.
- **When to lift it:** when the module's PHP minimum moves to 8.0, require
  `firebase/php-jwt` `^7` (the `JWT::encode()` / `JWT::decode()` / `Key` API
  used here is unchanged) and remove this entry.

---

## Deployment Checklist

### Before Going Live

- [ ] **smartAuthAppKey** is defined and at least 32 characters
- [ ] **smartAuthAppKey** is stored securely (environment variable, not in code)
- [ ] **HTTPS** is enforced (HTTP redirects to HTTPS)
- [ ] **Debug logging** is disabled (`LOG_DEBUG` statements removed or level raised)
- [ ] **Database** has the `llx_smartauth_jti_used` table (run `update_009.sql`)
- [ ] **SMARTAUTH_TRUSTED_PROXIES** lists the reverse proxies (see "Client address behind a reverse proxy")

### Disabling the module is not a revocation

Disabling SmartAuth (`remove()`) revokes nothing: Dolibarr also calls it when a
module is reloaded or upgraded, and revoking there would sign every user out
at each upgrade. The mobile JWTs stop working with the module (the API answers
503), but the OAuth2 access tokens already handed out stay valid at the
resource servers until they expire, and `/oauth/revoked-jti` disappears with
the module. After a compromise, revoke first (token list, or rotate the JWT
and RSA keys), then disable.

### Server Configuration

Add these HTTP headers at the web server level (Apache/Nginx):

```
Strict-Transport-Security: max-age=31536000; includeSubDomains
X-Content-Type-Options: nosniff
X-Frame-Options: DENY
X-XSS-Protection: 1; mode=block
```

### Monitoring

- Monitor `LOG_WARNING` and `LOG_ERR` for security events
- Set up alerts for repeated "REPLAY ATTACK DETECTED" messages
- Review rate limiting logs for brute force patterns

### Regular Maintenance

- Rotate `smartAuthAppKey` periodically (requires all users to re-authenticate)
- Review and purge old entries in `llx_smartauth_jti_used` (automatic cleanup handles this)
- Audit device list per user for suspicious entries

---

## Security Contact

For security vulnerabilities, please contact the maintainers privately before public disclosure.
