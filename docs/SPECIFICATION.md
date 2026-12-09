# SmartAuth specification

Single source of truth for what the project builds and refuses to
build. When the scope changes, update this file in the same commit as
the code, with the functional requirement number in the commit message.

## Purpose and context

SmartAuth is a Dolibarr module. It turns the ERP into the single
authentication point of everything around it. Mobile applications,
third-party services, and server-to-server exchanges authenticate
against the Dolibarr accounts. No separate directory is needed.

Repository layout of this project:

- Cap-Rel develops the module code upstream
  (inligit.fr/cap-rel/dolibarr/plugin-smartauth). The branch `mdeweerd`
  mirrors it here. The mirror carries no code divergence.
- The GitHub-side setup (specification, plan, CI, project skill) lives
  on the same branch. It must stay merge-neutral towards upstream.

## Hard constraints

- Dolibarr 18.0 to 24.x. PHP 7.4 is the module floor.
- The CI runs on PHP 8.2 against the Dolibarr 18 SQLite harness
  (cap-rel/dolibarr-integration-sqlite, installed through Composer).
- The module installs under htdocs/custom/smartauth. It modifies no
  Dolibarr core file. It uses hooks, triggers, and tabs only.
- License: GPLv3 or later for the code (COPYING). GFDL for the
  documentation texts.

## Roles

- Mobile application user. Logs in through the JWT API, pairs a
  device by QR code, receives push notifications.
- External application. Does SSO through OAuth2 / OpenID Connect.
- Machine client. Does server-to-server exchanges through client
  credentials.
- Dolibarr administrator. Uses the dashboard, the token and device
  lists, the OAuth2 clients, and the setup pages.
- Dolibarr user. Uses the SmartAuth tab on the user card,
  self-service registration, and password recovery.

## Functional requirements

FR-1 JWT authentication for mobile applications. One access and
refresh token pair per device. Each refresh succeeds per family.
Revoking one device does not log out the others.
Acceptance: test/phpunit/integration-dolibarr/AuthController*Test.php
and EndToEndAuthFlowTest.php stay green on the Dolibarr 18 harness.

FR-2 OAuth2 / OpenID Connect provider. Dolibarr acts as the identity
provider of third-party applications. Confidential and public clients
(PKCE) are created and managed from the admin pages. Consent codes and
tokens are stored per client. A scope request wider than the client
allowlist is refused with invalid_scope by default; the
SMARTAUTH_OAUTH_DOWNSCOPING option on the OAuth setup page makes the
server grant the intersection instead (RFC 6749 3.3 downscoping).
Acceptance: test/phpunit/integration-dolibarr/OAuth2/ and the OAuth*
test files stay green.

FR-3 Client credentials grant for machine-to-machine exchanges, with
no user interaction.
Acceptance: the OAuth2 suite covers the grant.

FR-4 QR code pairing. An authenticated workstation displays a
short-lived QR code. The mobile scans it and receives its tokens once
the workstation confirms. An admin can pair a device for another user
with a dedicated right, and that user gets a warning on their other
devices.
Acceptance: QrPairControllerTest.php, QrPairForOtherUserTest.php, and
QrPairPwaUrlTest.php stay green.

FR-5 Token and device administration. Tokens and devices are listed,
inspectable, and revocable one by one. Each device forms an isolated
token family.
Acceptance: SmartAuthDevicesClassTest.php and the device page source
contract tests stay green.

FR-6 Authentication logs. Logins and API calls are traced and listed
(logs_list.php, push_logs_list.php), sanitized.
Acceptance: SmartLogs*Test.php and LogSanitizerTest.php stay green.

FR-7 Rate limiting. Brute force protection per IP address and per
user, with token replay detection (jti tracking and revocation).
Acceptance: RateLimiterTest.php, RateLimiterRealTest.php,
RateLimitAtomicityContractTest.php, and RevocationFailureTest.php
stay green.

FR-8 New login alert by email when an account is used from an unknown
IP address or device.
Acceptance: PlainTextMailTest.php and the alert path stay green.

FR-9 Optional GeoIP lookup of the connecting addresses.
Acceptance: GeoHelperTest.php, GeoHelperIntegrationTest.php, and
GeoipPageSourceContractTest.php stay green.

FR-10 SmartAuth tab on the user record. A user reviews and cuts their
own sessions without leaving the page.
Acceptance: UserTabContractTest.php stays green.

FR-11 Self-service registration and password recovery, with email
validation and a password policy.
Acceptance: PasswordPolicyTest.php, PasswordResetControllerTest.php,
and PasswordChangeFlagTest.php stay green.

FR-12 Automatic cleanup of expired tokens and logs through a
scheduled job.
Acceptance: the module descriptor declares the scheduled job, and the
cleanup tests of the mirrored suite stay green.

FR-13 Dashboard of active tokens, connected users, rate limit blocks,
and refresh success rate.
Acceptance: DashboardSourceContractTest.php stays green and index.php
loads in the HTTP suite.

FR-14 Generic mobile object API. REST routes over Dolibarr objects
(crud, documents, lines, payments, media) with field configuration,
input sanitization, and cross-tenant foreign key guards.
Acceptance: the Object*ControllerIntegrationTest.php files,
ForeignKeyCrossTenantTest.php, and InputSanitizerTest.php stay green.

FR-15 Mobile data synchronization. Per-client sync with events,
conflicts, idempotency, and tombstones.
Acceptance: the Sync*Test.php files stay green.

FR-16 Web push notifications. Subscription management, VAPID keys,
payload encryption, push logs.
Acceptance: PushControllerIntegrationTest.php,
PushNotificationServiceTest.php, and WebPushCryptoTest.php stay green.

## Data model

The sql/ files create these tables (prefix llx_smartauth_):

- auth: external authentication records, one row per external account
  or device family (class/smartauth.class.php).
- auth_extrafields, fieldconfig: extra fields and their per-field
  configuration exposed to the API.
- user_devices, token_family: devices and their isolated token
  families.
- oauth: the OAuth2 provider store (clients, codes, consent, tokens;
  class/smartauthoauthclient.class.php and neighbours).
- qr_pairings, qr_pairing_acks: QR pairing sessions and their
  confirmations.
- jti_used, revoked_jti: token replay detection and revocation.
- ratelimit: rate limiting blocks per IP address and per user.
- logs, push_logs: authentication and push logs.
- email_validation, registration_claim: self-service registration and
  password recovery.
- sync_clients, sync_events, sync_conflicts, sync_idempotency,
  sync_tombstones: the mobile sync engine.
- upload_idempotency: idempotent upload handling.

Every sql/ statement replays idempotently on module (re)activation.

## Non-functional requirements

NFR-1 No Dolibarr core modification. Hooks, triggers, and tabs only.
Acceptance: SourceConventionsTest.php and
ModuleIncludesContractTest.php stay green.

NFR-2 Every UI string lives in the langs/ files (fr_FR first, en_US
second, then the other shipped locales). No hardcoded string.
Acceptance: LangFilesTest.php and FrenchAccentsTest.php stay green.

NFR-3 A CSRF token guards every state-changing request, per the
Dolibarr core contract.
Acceptance: the mirrored security suites stay green, and the CI static
analysis stays active with no bulk rule silencing.

NFR-4 The sql/ files are idempotent and replay on module off/on
cycles.
Acceptance: SqlFilesConventionTest.php stays green.

NFR-5 Record-level isolation. Revocation is per device family. Object
routes guard against cross-tenant foreign keys.
Acceptance: ForeignKeyCrossTenantTest.php,
LineProductCrossTenantTest.php, SubscriptionCrossTenantTest.php, and
ObjectFacadeIsolationTest.php stay green.

NFR-6 Input validation and output escaping. A sanitizer covers every
route input, outputs are escaped, and user data is never reflected
raw.
Acceptance: InputSanitizerKeysTest.php, SecurityTest.php, and
SecurityAdvancedTest.php stay green.

NFR-7 Log sanitization. No secret or token value reaches a log line.
Acceptance: LogSanitizerTest.php and JsonReplyLoggingTest.php stay
green.

NFR-8 CI. The GitHub pipeline (lint, pre-commit, phpstan, unit,
integration, http) is green end to end on every run of the mirrored
branch. Legacy analysis findings live only in the committed phpstan
baseline, never in silenced rules for new code.

NFR-9 No secret in code or logs. The CI uses no secret beyond the
default workflow token.

## Acceptance criteria summary

The mirrored test suites are the acceptance criteria of FR-1 to FR-16.
The unit suite (phpunit.xml), the integration suite on real Dolibarr
18 SQLite (phpunit-integration-dolibarr.xml), and the HTTP functional
suite (phpunit-http.xml) run green in the GitHub pipeline on every
push to the mirrored branch.

## Out of scope

- Any divergence of the module code from upstream cap-rel/master. The
  mirror carries the setup files only.
- The GitLab-only release machinery (DoliNews, Dolistore publishing,
  zip build, cap-rel runner jobs).
- A PHP or Dolibarr version matrix on GitHub Actions. The single leg
  is PHP 8.2 with the Dolibarr 18 harness. An extension is a plan
  item, not a promise.
- A coverage reporting job on GitHub.
- New translations beyond the shipped locales.
- Modifications of the Dolibarr core.
