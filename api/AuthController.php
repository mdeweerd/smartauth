<?php

/**
 * AuthController.php
 *
 * Copyright (c) 2024 Eric Seigne <eric.seigne@cap-rel.fr>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Affero General Public License as
 * published by the Free Software Foundation, either version 3 of the
 * License, or (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU Affero General Public License for more details.
 *
 * You should have received a copy of the GNU Affero General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 */

namespace SmartAuth\Api;

dol_include_once('/smartauth/api/tools.php');
// Loaded explicitly: in production the composer autoloader is not always
// registered, and login() would then fatal with "Class PasswordChangeFlag not
// found" (same reason PasswordResetController includes PasswordPolicy).
dol_include_once('/smartauth/api/PasswordChangeFlag.php');
dol_include_once('/smartauth/class/smartauthdevices.class.php');
dol_include_once('/smartauth/class/smartauthuserdevice.class.php');
dol_include_once('/smartauth/class/smartauthqrpairing.class.php');

use User;
use Exception;
use SmartAuth;
use SmartAuthDevices;
use SmartAuthUserDevice;
use SmartAuthQrPairing;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use SmartAuth\Api\RateLimiter;
use SmartAuth\Api\InputSanitizer;
use SmartAuth\Api\ValidationSchemas;
use SmartAuth\Api\JwtKeyHelper;
use Firebase\JWT\SignatureInvalidException;

class AuthController
{
	// rate limiter
	const SMARTAUTH_RATELIMIT_IP_MAX = 10;
	const SMARTAUTH_RATELIMIT_IP_WINDOW = 300; // 5 min

	// Strict pour username (protéger comptes)
	const SMARTAUTH_RATELIMIT_USER_MAX = 5;
	const SMARTAUTH_RATELIMIT_USER_WINDOW = 900; // 15 min


	const STATUS_DRAFT = 0;
	const STATUS_VALID = 1;
	const STATUS_LOGOUT = 9;

	/**
	 * @api {get} /index List available entities
	 * @apiName GetEntities
	 * @apiGroup Auth
	 * @apiVersion 1.0.0
	 *
	 * @apiDescription Get the list of available Dolibarr entities.
	 * Use this endpoint before login if your Dolibarr uses the MultiCompany module.
	 * This allows the user to select the correct entity before authentication.
	 *
	 * @apiSuccess {Object[]} entities List of available entities
	 * @apiSuccess {Number} entities.id Entity ID
	 * @apiSuccess {String} entities.label Entity name
	 *
	 * @apiSuccessExample {json} Success-Response:
	 * HTTP/1.1 200 OK
	 * {
	 *     "entities": [
	 *         {"id": 1, "label": "Main Company"},
	 *         {"id": 2, "label": "Branch Office"}
	 *     ]
	 * }
	 * @param array $arr Request payload
	 */
	public function index($arr = null)
	{
		global $mysoc;
		dol_syslog("[SmartAuth] AuthController : index");
		$logo = $this->_api_GetMysocLogoDataUri();
		$ret = [
			'entities' => $this->_api_GetListOfEntities(),
			'socname' => $mysoc->name,
			// Company logo inlined as a data: URI so any consumer (PWA login
			// page, etc.) can brand its screen with the Dolibarr mysoc logo
			// without a separate authenticated image route. null when no
			// usable logo file exists.
			'logo' => ($logo !== '' ? $logo : null),
		];
		return ([$ret, 200]);
	}

	/**
	 * Build a data: URI (base64) of the Dolibarr company (mysoc) logo, to be
	 * inlined in the public login response for branding.
	 *
	 * Prefers the small thumbnail (payload stays tiny), then the squarred
	 * small thumbnail, then the full-size logo. Returns '' when no usable
	 * file is found, the file is too large to inline, or the mime type is
	 * not a recognized image.
	 *
	 * @return string data: URI or empty string
	 */
	private function _api_GetMysocLogoDataUri()
	{
		global $mysoc, $conf;

		// Cap the inlined size so an oversized upload cannot bloat the login
		// payload (this endpoint is hit on every login page load).
		$maxBytes = 200 * 1024;

		if (!is_object($mysoc)) {
			return '';
		}

		$baseDir = '';
		if (is_object($conf) && isset($conf->mycompany) && !empty($conf->mycompany->dir_output)) {
			$baseDir = rtrim($conf->mycompany->dir_output, '/');
		} elseif (defined('DOL_DATA_ROOT')) {
			$baseDir = rtrim(DOL_DATA_ROOT, '/') . '/mycompany';
		}
		if ($baseDir === '') {
			dol_syslog('[SmartAuth] AuthController: cannot resolve mycompany dir for branding logo', LOG_DEBUG);
			return '';
		}

		// Preference order mirrors Dolibarr's own login logo logic
		// (security2.lib.php): small thumb, squarred small thumb, full logo.
		$candidates = array();
		if (!empty($mysoc->logo_small)) {
			$candidates[] = $baseDir . '/logos/thumbs/' . $mysoc->logo_small;
		}
		if (!empty($mysoc->logo_squarred_small)) {
			$candidates[] = $baseDir . '/logos/thumbs/' . $mysoc->logo_squarred_small;
		}
		if (!empty($mysoc->logo)) {
			$candidates[] = $baseDir . '/logos/' . $mysoc->logo;
		}

		$logoFile = '';
		foreach ($candidates as $candidate) {
			if (is_file($candidate) && is_readable($candidate)) {
				$logoFile = $candidate;
				break;
			}
		}
		if ($logoFile === '') {
			dol_syslog('[SmartAuth] AuthController: no mysoc logo file found for branding', LOG_DEBUG);
			return '';
		}

		$size = filesize($logoFile);
		if ($size === false || $size > $maxBytes) {
			dol_syslog('[SmartAuth] AuthController: mysoc logo skipped (size ' . var_export($size, true) . ' > ' . $maxBytes . ')', LOG_WARNING);
			return '';
		}

		$mime = '';
		if (function_exists('mime_content_type')) {
			$mime = (string) mime_content_type($logoFile);
		}
		if ($mime === '' || strpos($mime, 'image/') !== 0) {
			// Fallback: derive from extension when mime_content_type is
			// unavailable or returned something nonsensical.
			$ext = strtolower(pathinfo($logoFile, PATHINFO_EXTENSION));
			$extMap = array(
				'png'  => 'image/png',
				'jpg'  => 'image/jpeg',
				'jpeg' => 'image/jpeg',
				'gif'  => 'image/gif',
				'svg'  => 'image/svg+xml',
				'webp' => 'image/webp',
			);
			$mime = isset($extMap[$ext]) ? $extMap[$ext] : '';
		}
		if (strpos($mime, 'image/') !== 0) {
			dol_syslog('[SmartAuth] AuthController: mysoc logo mime not recognized for ' . $logoFile, LOG_WARNING);
			return '';
		}

		$bytes = @file_get_contents($logoFile);
		if ($bytes === false || $bytes === '') {
			dol_syslog('[SmartAuth] AuthController: failed to read mysoc logo file ' . $logoFile, LOG_WARNING);
			return '';
		}

		return 'data:' . $mime . ';base64,' . base64_encode($bytes);
	}

	/**
	 * @api {get} /ping Check token validity
	 * @apiName Ping
	 * @apiGroup Auth
	 * @apiVersion 1.0.0
	 * @apiDeprecated Use (#Auth:Refresh) instead.
	 *
	 * @apiDescription Check if your token is still valid. Redirects to refresh endpoint.
	 *
	 * @apiHeader {String} Authorization Bearer token
	 * @apiHeader {String} X-DeviceId Unique device identifier
	 * @param array $arr Request payload
	 */
	public function ping($arr = null)
	{
		dol_syslog("[SmartAuth] Call on SmartAuth::ping deprecated function");
		return $this->refresh($arr);
	}

	/**
	 * @api {get} /refresh Refresh tokens
	 * @apiName Refresh
	 * @apiGroup Auth
	 * @apiVersion 1.0.0
	 *
	 * @apiDescription Use the refresh token to obtain a new access token and refresh token pair.
	 * The current refresh token is invalidated after use (token rotation).
	 *
	 * @apiHeader {String} Authorization Bearer refresh_token (format: token_id|jwt)
	 * @apiHeader {String} X-DeviceId Unique device identifier
	 *
	 * @apiSuccess {String} access_token New JWT access token
	 * @apiSuccess {String} refresh_token New JWT refresh token
	 * @apiSuccess {Number} expires_in Access token lifetime in seconds
	 * @apiSuccess {String} token_type Token type (Bearer)
	 *
	 * @apiSuccessExample {json} Success-Response:
	 * HTTP/1.1 200 OK
	 * {
	 *     "access_token": "123|eyJ0eXAiOiJKV1Q...",
	 *     "refresh_token": "124|eyJ0eXAiOiJKV1Q...",
	 *     "expires_in": 3600,
	 *     "token_type": "Bearer"
	 * }
	 *
	 * @apiError (401) RefreshTokenRequired Refresh token is missing
	 * @apiError (401) InvalidTokenFormat Token format is invalid
	 * @apiError (401) InvalidTokenPayload Token payload is invalid
	 * @apiError (401) SecurityViolation Token replay attack detected, all sessions revoked
	 * @apiError (401) MaxRefreshExceeded Maximum refresh limit reached, login required
	 * @apiError (409) RefreshInProgress The token was rotated a moment ago (SMARTAUTH_REFRESH_RACE_WINDOW): retry later, the session is kept
	 * @param array $arr Request payload
	 */
	public function refresh($arr = null)
	{
		global $db, $smartAuthAppID;
		SmartAuthLogger::debug("smartauth::AuthController : refresh");

		// IP rate limit: every refresh runs a SELECT on llx_smartauth_auth, a
		// key read, an HMAC verify and possibly a jti INSERT. /login and
		// qr-pair are bucketed; without this one, an anonymous caller could
		// hammer the endpoint and burn CPU/DB for free (the signature stops
		// any leak - this is purely an exhaustion guard). Generous by design:
		// legitimate fleets of devices behind one NAT refresh a few times a
		// day each. Overridable via SMARTAUTH_RATELIMIT_REFRESH_IP_MAX /
		// _WINDOW (0 disables).
		$refreshMax = max(0, getDolGlobalInt('SMARTAUTH_RATELIMIT_REFRESH_IP_MAX', 60));
		$refreshWindow = max(1, getDolGlobalInt('SMARTAUTH_RATELIMIT_REFRESH_IP_WINDOW', 300));
		if ($refreshMax > 0) {
			$rateLimiter = new RateLimiter($db);
			$clientIp = RouteController::get_client_ip();
			// Recorded before counting (no check-then-record race); refused
			// refreshes are not counted, as before.
			$rateCheck = $rateLimiter->enforceLimit($clientIp, 'refresh_ip', $refreshMax, $refreshWindow, false);
			if (empty($rateCheck['allowed'])) {
				dol_syslog("[SmartAuth] refresh rate limit exceeded for ip=" . $clientIp, LOG_WARNING);
				return [
					[
						'error' => 'Too many refresh requests',
						'retry_after' => (int) ($rateCheck['retry_after'] ?? $refreshWindow),
					],
					429
				];
			}
		}

		// Get refresh token from Authorization header
		$refresh_token = self::_getBearerToken();
		if (empty($refresh_token)) {
			dol_syslog("[SmartAuth] refresh rejected: no bearer refresh token in request", LOG_WARNING);
			return [['error' => 'Refresh token required'], 401];
		}

		// Parse token
		if (strpos($refresh_token, '|') === false) {
			dol_syslog("[SmartAuth] refresh rejected: token format invalid (missing pipe separator)", LOG_WARNING);
			return [['error' => 'Invalid token format'], 401];
		}

		// Verify signature, expiration, type and status BEFORE looking at any
		// payload claim. Reading jti from an unverified payload would let an
		// attacker poison llx_smartauth_jti_used with a victim's known jti and
		// force the next legitimate refresh to be classified as a replay,
		// triggering family revocation.
		$decoded = $this->_decodeJWT($refresh_token, SmartTokenConfig::TYPE_REFRESH, true);

		// The token is authenticated from here: a refusal below (a reuse that
		// revokes the family, an expired session) is logged on it and on its
		// user, and shows in the user's SmartAuth tab. A pair issued below
		// replaces it with its access token.
		if (class_exists(RouteController::class)) {
			RouteController::noteIssuedSession((int) ($decoded->token_id ?? 0), (int) ($decoded->user_id ?? 0));
		}

		// A refresh token that already left STATUS_VALID (spent by a
		// rotation, or revoked with its salt kept), authenticated all the
		// same by _decodeJWT(): _answerEndedRefreshToken() decides what it
		// means. Its jti, when spent, is used by construction.
		$ended = isset($decoded->smartauth_spent_at);

		// === REPLAY ATTACK PREVENTION ===
		// jti is now read from the verified payload only.
		$jti = $decoded->jti ?? null;
		if (!empty($jti) && !$ended) {
			// The token id dates the rotation for _revokeFamilyOnRefreshReuse().
			$jtiMarked = $this->_markJtiAsUsed($jti, (int) ($decoded->token_id ?? 0));
			if ($jtiMarked === null) {
				// The single-use guarantee cannot be checked: refuse (fail
				// closed), but this is a server fault, not a replay, so the
				// family is kept and the client may retry.
				dol_syslog("[SmartAuth] refresh refused: jti store unavailable, family kept", LOG_ERR);
				return [['error' => 'Service temporarily unavailable, please retry.'], 503];
			}
			if (!$jtiMarked) {
				// jti already used. Two very different situations land here, and
				// treating them alike is what made the mechanism unusable: a
				// stolen token being replayed, and the SAME client firing twice
				// (a retry on a flaky network, a double tap, two tabs). The
				// second is common and legitimate, and revoking the family for
				// it logs the rightful user out of their own device.
				//
				// The discriminator is time: a race resolves within seconds, a
				// replay comes later. Inside the grace window the request is
				// still refused -- the token IS single-use -- but the family
				// survives.
				if (self::_isConcurrentRefreshRace($jti)) {
					dol_syslog("[SmartAuth] refresh: concurrent use of jti=" . substr($jti, 0, 8) . "... within the race window, refusing without revoking", LOG_WARNING);
					return [['error' => 'Refresh already in progress, please retry.'], 409];
				}

				dol_syslog("[SmartAuth] REPLAY ATTACK DETECTED on refresh token", LOG_ERR);
				$replayFamilyId = $decoded->family_id ?? '';
				if (!empty($replayFamilyId)) {
					self::_revokeTokenFamily($replayFamilyId, 'replay_attack_detected');
				}
				return [['error' => 'Security violation detected. Token reuse is not allowed.'], 401];
			}
		}
		// Note: if jti is null, token is old format (pre-jti) - continue with legacy validation

		// Periodic cleanup of old jti entries (1% chance per request to avoid overhead)
		if (mt_rand(1, 100) === 1) {
			$this->_cleanupOldJti();
		}

		// Extract info from JWT
		$login = $decoded->login ?? '';
		$entity = $decoded->entity ?? 0;
		$family_id = $decoded->family_id ?? '';
		$device_id = $decoded->device_id ?? '';

		if (empty($login) || empty($family_id) || empty($device_id)) {
			dol_syslog("[SmartAuth] refresh rejected: incomplete payload (login/family_id/device_id missing) token_id=" . ($decoded->token_id ?? '?'), LOG_WARNING);
			return [['error' => 'Invalid token payload'], 401];
		}

		// Check token family (detect token replay attacks)
		$family_check = $this->_checkTokenFamily($family_id, $decoded->user_id);
		SmartAuthLogger::debug("_checkTokenFamily returns " . json_encode($family_check));
		if (!$family_check['valid'] && $family_check['reason'] === 'family_expired') {
			dol_syslog("[SmartAuth] refresh refused: token family $family_id reached its maximum lifetime, login required", LOG_NOTICE);
			self::_revokeTokenFamily($family_id, 'family_max_lifetime');
			return [['error' => 'Session expired. Please login again.'], 401];
		}
		if (!$family_check['valid']) {
			dol_syslog("[SmartAuth] Token family check failed: " . $family_check['reason'], LOG_WARNING);
			// SECURITY: Revoke entire token family on suspicious activity
			self::_revokeTokenFamily($family_id, 'suspicious activity');
			return [['error' => 'Security violation detected. All sessions revoked.'], 401];
		}

		// RE-VALIDATE THE SUBJECT. Without this, a disabled account renewed its
		// pair here every time and stayed alive for another full lifetime, over
		// and over: disabling a user never expired their access.
		if (!$this->_refreshSubjectStillActive($decoded->user_id, $login, $entity)) {
			self::_revokeTokenFamily($family_id, 'subject_disabled');
			return [['error' => 'Authentication failed'], 401];
		}

		// if (empty($family_id)) {
		// 	$family_id = $this->_createTokenFamily($decoded->user_id);
		// }

		// === TOKEN ROTATION ===
		if ($ended) {
			$endedAnswer = $this->_answerEndedRefreshToken($decoded, (int) $family_id);
			if ($endedAnswer !== null) {
				return $endedAnswer;
			}
			// Lost response: the pair that rotation issued never reached the
			// device and was just revoked, a new one is issued below.
		} else {
			// Invalidate current refresh token (one-time use), salt kept: see
			// _revokeToken().
			$revoked = $this->_revokeToken($decoded->token_id, null);
			if ($revoked === null) {
				// A database fault (a lock, typically), not a reuse: the jti
				// is released so that the device's retry is not taken for a
				// replay, and the family is kept.
				if (!empty($jti)) {
					self::_unmarkJtiAsUsed($jti);
				}
				return [['error' => 'Service temporarily unavailable, please retry.'], 503];
			}
			if ($revoked === false) {
				// No longer valid: a recovery or a revocation ended it between
				// its check and here. Issuing a pair now would leave two live
				// chains in the family.
				dol_syslog("[SmartAuth] refresh: token_id=" . $decoded->token_id . " ended during its rotation - revoking family $family_id", LOG_ERR);
				self::_revokeTokenFamily($family_id, 'refresh_token_reuse');
				return [['error' => 'Security violation detected. Token reuse is not allowed.'], 401];
			}
		}

		// Generate new token pair
		// Carry the rotation counter forward: the previous count comes from
		// the (signed) refresh token, and the freshly issued pair carries
		// count+1. It no longer bounds anything (the family lifetime does,
		// see _checkTokenFamily()), it tells how much a session was used.
		$next_refresh_count = (int) ($decoded->refresh_count ?? 0) + 1;

		$new_tokens = $this->_generateTokenPair(
			'user',
			$decoded->user_id,
			$decoded->user_id,
			$login,
			$entity,
			$family_id,
			$device_id,
			'',
			$next_refresh_count
		);
		if ($new_tokens === null) {
			return [['error' => 'Token generation failed'], 500];
		}

		// Update token family stats with the accumulated count.
		$this->_updateTokenFamily($family_id, $next_refresh_count);

		SmartAuthLogger::debug("Token refreshed successfully for user $login");

		return [[
			'access_token' => $new_tokens['access_token'],
			'refresh_token' => $new_tokens['refresh_token'],
			'expires_in' => SmartTokenConfig::ACCESS_TOKEN_LIFETIME,
			'token_type' => 'Bearer',
			// Versions are returned on every refresh so the PWA About modal
			// stays accurate even after a long-running session that survived
			// a backend module upgrade. Cf AuthController::login() for the
			// authoritative comment on these fields.
			'app_version' => SmartAuthApp::version(),
			'smartauth_version' => SmartAuthApp::smartauthVersion(),
			'dolibarr_version' => defined('DOL_VERSION') ? (string) DOL_VERSION : '',
		], 200];
	}

	/**
	 * @api {post} /login Login
	 * @apiName PostLogin
	 * @apiGroup Auth
	 * @apiVersion 1.0.0
	 *
	 * @apiDescription Authenticate user with email/password and obtain JWT tokens.
	 * On success, returns both an access token and a refresh token.
	 * Rate limiting is applied per IP and per username.
	 *
	 * @apiHeader {String} X-DeviceId Unique device identifier (UUID or SHA256 hash)
	 * @apiHeader {String} Content-Type Must be application/json
	 *
	 * @apiBody {String} email User email or login
	 * @apiBody {String} password User password
	 * @apiBody {Number} [entity=1] Dolibarr entity ID (for MultiCompany)
	 * @apiBody {Number} [rememberMe=0] Remember me flag
	 *
	 * @apiSuccess {String} user User email or login
	 * @apiSuccess {Number} userid User ID
	 * @apiSuccess {Number} entity Entity ID
	 * @apiSuccess {String} token Access token (legacy, same as access_token)
	 * @apiSuccess {String} access_token JWT access token
	 * @apiSuccess {String} refresh_token JWT refresh token
	 * @apiSuccess {Number} expires_in Access token lifetime in seconds
	 * @apiSuccess {String} token_type Token type (Bearer)
	 * @apiSuccess {Object[]} [devices_choice] List of known devices for this user (if device is new)
	 * @apiSuccess {Number} rememberMe Remember me flag
	 * @apiSuccess {Boolean} must_change_password True if user must change password (first login or temp password)
	 *
	 * @apiSuccessExample {json} Success-Response:
	 * HTTP/1.1 200 OK
	 * {
	 *     "user": "user@example.com",
	 *     "userid": 3,
	 *     "entity": 1,
	 *     "token": "123|eyJ0eXAiOiJKV1Q...",
	 *     "access_token": "123|eyJ0eXAiOiJKV1Q...",
	 *     "refresh_token": "124|eyJ0eXAiOiJKV1Q...",
	 *     "expires_in": 3600,
	 *     "token_type": "Bearer",
	 *     "devices_choice": null,
	 *     "rememberMe": 0,
	 *     "must_change_password": false
	 * }
	 *
	 * @apiError (400) BadRequest X-DeviceId header missing or not a UUID / 32-64 hex string
	 * @apiError (401) AccessDenied Invalid credentials
	 * @apiError (429) TooManyRequests Rate limit exceeded
	 *
	 * @apiErrorExample {json} Rate-Limit-Response:
	 * HTTP/1.1 429 Too Many Requests
	 * {
	 *     "error": "Too many attempts. Please try again later.",
	 *     "retry_after": 180
	 * }
	 * @param array $payload Request payload
	 */
	public function login($payload)
	{
		global $db, $conf, $mysoc;
		SmartAuthLogger::debug("smartauth::AuthController : login");
		// dol_syslog("[SmartAuth] AuthController::login : data is " . json_encode($payload));

		$rateLimiter = new RateLimiter($db);
		$ip = $this->get_client_ip();

		// Extract and validate email/login
		$rawLogin = $payload['email'] ?? '';
		if (empty($rawLogin)) {
			// Try old username field for backwards compatibility
			$rawLogin = $payload['username'] ?? '';
		}

		// Sanitize and validate email format. We also normalise to lowercase
		// so that "Admin", "aDmIn", "ADMIN" share the same rate-limit bucket
		$login = $this->_validateAndSanitizeLogin($rawLogin);
		$rateLimitKey = strtolower($login);

		// Check 1: IP-based rate limit (prevent distributed attacks on same IP).
		// enforceLimit() records the attempt before counting, so concurrent
		// requests cannot all slip under the limit (check-then-record race).
		$ip_limit = $rateLimiter->enforceLimit(
			$ip,
			'login_ip',
			getDolGlobalInt('SMARTAUTH_RATELIMIT_IP_MAX', 10),
			getDolGlobalInt('SMARTAUTH_RATELIMIT_IP_WINDOW', 300) // 5 minutes
		);

		if (!$ip_limit['allowed']) {
			dol_syslog("[SmartAuth] Rate limit: IP $ip blocked", LOG_WARNING);
			return [[
				'error' => 'Too many attempts. Please try again later.',
				'retry_after' => $ip_limit['retry_after']
			], 429]; // HTTP 429 Too Many Requests
		}

		// Reject empty login fast.
		// Without this, a request whose login sanitises to '' would skip the
		// per-user rate limit entirely. Even with the IP limit fixed (H-1),
		// flooding the auth endpoint with empty logins consumes only the IP
		// counter and leaks server resources.
		if (empty($login)) {
			dol_syslog("[SmartAuth] login rejected: empty/invalid login from IP $ip", LOG_WARNING);
			return [['error' => 'Invalid credentials'], 401];
		}

		// A missing or malformed X-DeviceId is a client error: answer 400 before
		// the credentials are checked, so nothing is written for a request that
		// cannot succeed.
		$deviceUuid = InputSanitizer::sanitizeUUID($_SERVER['HTTP_X_DEVICEID'] ?? '');
		if ($deviceUuid === null) {
			dol_syslog("[SmartAuth] login rejected: missing or invalid X-DeviceId from IP $ip", LOG_WARNING);
			return [['error' => 'X-DeviceId header is required and must be a UUID (RFC 4122) or a 32 to 64 character hex string'], 400];
		}

		// Check 2: Username-based rate limit (prevent brute force on specific account)
		$login_limit = $rateLimiter->enforceLimit(
			$rateLimitKey,
			'login_username',
			getDolGlobalInt('SMARTAUTH_RATELIMIT_USER_MAX', 5),
			getDolGlobalInt('SMARTAUTH_RATELIMIT_USER_WINDOW', 900) // 15 minutes
		);

		if (!$login_limit['allowed']) {
			dol_syslog("[SmartAuth] Rate limit: Username $rateLimitKey blocked", LOG_WARNING);

			return [[
				'error' => 'Too many failed attempts for this account. Please try again later.',
				'retry_after' => $login_limit['retry_after']
			], 429];
		}

		// Both attempts are already recorded (enforceLimit), before authentication.


		$entity = (int) ($payload['entity'] ?? 1);
		if (empty($payload['entity'])) {
			if (isModEnabled('multicompany')) {
			//search entity for that user ?
			$entity = $this->_findEntityForUser($login);
			} else {
				$entity = 1;
			}
		}

		//waiting for regis answer
		$_SESSION["dol_entity"] = $entity;
		// force current entity but maybe a TODO with transverse mode or ...
		$conf->entity = $entity;
		// dol_syslog("[SmartAuth] conf avant " . json_encode($conf->multicompany));
		$conf->setValues($db);
		$mysoc->setMysoc($conf);
		// dol_syslog("[SmartAuth] conf apres " . json_encode($conf->multicompany));

		$pass   = $payload['password'] ?? '';

		//check if login / pass is ok
		include_once DOL_DOCUMENT_ROOT . '/core/lib/security2.lib.php';
		$login = checkLoginPassEntity($login, $pass, $entity, ['dolibarr'], 'api');		// Check credentials.
		SmartAuthLogger::debug("smartauth : AuthController::login : checklogin is " . json_encode($login));
		// SECURITY: Use generic error message to prevent user enumeration
		// Detailed reason is logged server-side only
		$genericAuthError = 'Invalid credentials';

		if ($login === '--bad-login-validity--') {
			$login = '';
		}
		if (empty($login)) {
			// Dummy password_verify on the failure path to equalise the
			// response time with the success path - prevents user
			// enumeration via timing.
			password_verify($pass, self::_getDummyBcryptHash());
			dol_syslog("[SmartAuth] AuthController::login : authentication failed (empty login after check)", LOG_WARNING);
			json_reply($genericAuthError, 401);
		}

		// Load the user IN THE ENTITY THE CREDENTIALS WERE CHECKED AGAINST.
		// checkLoginPassEntity() above verified the password inside $entity;
		// fetching without an entity then loaded whichever row matched the login
		// first, so on a multi-entity install two accounts sharing a login meant
		// authenticating against one and issuing a token for the other.
		$tmpuser = new User($db);
		$resuser = $tmpuser->fetch(0, $login, '', 0, (int) $entity);
		if ($resuser <= 0) {
			SmartAuthLogger::debug("smartauth : AuthController::login : fetch by login failed, trying email");
			$resuser = $tmpuser->fetch(0, '', '', 0, (int) $entity, $login);
			if ($resuser <= 0) {
				dol_syslog("[SmartAuth] AuthController::login : fetch by email also failed in entity " . (int) $entity, LOG_WARNING);
			}
		}

		// SUCCESS: clear the bucket of the identity that just proved itself.
		//
		// The IP bucket is deliberately NOT reset. It counts attempts from a
		// source, not from an account: resetting it let anyone holding one valid
		// account wipe the counter between salvos and brute-force every other
		// login from the same address, at full speed, forever.
		$rateLimiter->reset($rateLimitKey, 'login_username');
		// The IP bucket holds failures only: drop the attempt this success made.
		$rateLimiter->forgetAttempt((int) ($ip_limit['attempt_id'] ?? 0));

		// A SUCCESS IS NOT RECORDED IN THE IP BUCKET either, and that is the
		// other half of the same fix. checkLimit() counts rows, not failures:
		// now that the bucket is no longer wiped on success, recording successes
		// in it would lock out a legitimate user after N normal logins from the
		// same address. The IP bucket therefore holds failures only (recorded on
		// the refusal paths above), which is what it is meant to bound.
		$rateLimiter->recordAttempt($rateLimitKey, 'login_username', true);

		if (!is_object($tmpuser) || empty($tmpuser->id)) {
			dol_syslog("[SmartAuth] AuthController::login : authentication failed (user object invalid)", LOG_WARNING);
			json_reply($genericAuthError, 401);
		}

		SmartAuthLogger::debug("SmartAuth login: credentials OK for user_id=" . $tmpuser->id . " login=" . $login . " entity=" . $entity . " -- creating family/device/tokens");

		// Create token family (for tracking refresh chain)
		$family_id = $this->_createTokenFamily($tmpuser->id);
		if ($family_id <= 0) {
			return [['error' => 'Token generation failed'], 500];
		}

		$device_id = $this->_createDeviceIdIfNeeded($tmpuser->id);
		SmartAuthLogger::debug("SmartAuth login: family_id=" . var_export($family_id, true) . " device_id=" . var_export($device_id, true));

		// Single-session-per-app invariant: a fresh login from this device for
		// this app supersedes any previous session of the same (user, device,
		// app, entity) tuple. Other apps and other devices stay untouched.
		$this->_revokePreviousFamiliesForDeviceApp((int) $tmpuser->id, (int) $device_id, (int) $entity);

		// Generate BOTH tokens
		$tokens = $this->_generateTokenPair('user', $tmpuser->id, $tmpuser->id, $login, $entity, $family_id, $device_id);
		if ($tokens === null) {
			return [['error' => 'Token generation failed'], 500];
		}

		// New-login alert (opt-in via SMARTAUTH_NEW_LOGIN_NOTIFY): if the
		// IP or device is unknown for this user, fire an email so the
		// owner of the account can react quickly. Wrapped in a no-throw
		// helper so a mail failure never breaks the login itself.
		$this->_maybeNotifyNewLogin($tmpuser, $device_id);

		// Renew the hash ?
		// Generate token for user
		$result = $tmpuser->call_trigger('USER_LOGIN', $tmpuser);

		$rememberme  = (int) ($payload['rememberMe'] ?? 0);

		SmartAuthLogger::debug("smartauth : AuthController::login : return 200 with user=" . $tmpuser->id); // full debug . ", " . json_encode($tmpuser));
		$userlogin = $tmpuser->email;

		$device_uuid = $deviceUuid;
		$name = $this->getDeviceName(null, $device_uuid, (int) $tmpuser->id);
		$devices_choice = null;
		SmartAuthLogger::debug("SmartAuth AuthController : device name is $name for uuid=$device_uuid");
		if (empty($name)) {
			$devices_choice = $this->_getAllDevicesForUser($tmpuser->id);
		}

		// New logical-device layer. The technical row in smartauth_devices
		// either already points at a smartauth_user_devices parent (the
		// physical phone has been declared on a previous login of any of
		// this user's PWAs) or it does not. If not, surface the picker so
		// the mobile can ask "which of your devices is this?" and call
		// /account/user-devices/{id}/link or POST /account/user-devices.
		$logicalDeviceContext = $this->_resolveLogicalDeviceContext((int) $tmpuser->id, (int) $device_id, (int) $entity);
		if (!empty($logicalDeviceContext['linked_user_device_id'])) {
			$this->_touchUserDeviceLastseen((int) $logicalDeviceContext['linked_user_device_id']);
		}

		if (empty($tmpuser->email)) {
			$userlogin = $tmpuser->login;
		}

		// Check if user must change password
		$mustChangePassword = false;

		// A first login forces a password change, unless the host instance
		// opted out via SMARTAUTH_DISABLE_FORCED_PASSWORD_CHANGE. Default 0
		// keeps the historical behaviour for every other setup.
		//
		// A date alone cannot carry the requirement: it is only refreshed by the
		// Dolibarr WEB interface, so an account used exclusively from a PWA was
		// sent to /change-password at EVERY login, forever. The first login
		// therefore raises a persistent marker, cleared only when the password
		// is actually changed, and the login is now recorded below like the web
		// interface does.
		//
		// "Never logged in" is datelastlogin, NOT datepreviouslogin:
		// update_last_login_date() shifts datelastlogin into datepreviouslogin,
		// so the latter is still NULL right after a first login and would raise
		// the marker again on the second one.
		if (!getDolGlobalInt('SMARTAUTH_DISABLE_FORCED_PASSWORD_CHANGE')) {
			if (empty($tmpuser->datelastlogin)) {
				PasswordChangeFlag::markRequired($db, (int) $tmpuser->id, (int) $entity);
				SmartAuthLogger::debug("smartauth : first login detected for user " . $tmpuser->id . ", password change required");
			}

			$mustChangePassword = PasswordChangeFlag::isRequired($db, (int) $tmpuser->id, (int) $entity);
		}

		// Record this login the way the web interface does. Without it
		// datelastlogin/datepreviouslogin stay empty for API-only accounts, so
		// the user card never shows a connection date.
		if ($tmpuser->update_last_login_date() < 0) {
			dol_syslog("[SmartAuth] AuthController::login - could not record login date for user " . $tmpuser->id . ": " . $tmpuser->error, LOG_ERR);
		}

		$ret = [
			'user' => $userlogin,
			'userid' => $tmpuser->id,
			'entity' => $entity,
			'token' => $tokens['access_token'], // to be compatible with "old" process
			'access_token' => $tokens['access_token'],
			'refresh_token' => $tokens['refresh_token'],
			'expires_in' => SmartTokenConfig::ACCESS_TOKEN_LIFETIME,
			'token_type' => 'Bearer',
			'devices_choice' => $devices_choice,
			// Logical-device picker hints. Mobile clients on the new
			// smartcommon code path consume these two fields and ignore
			// devices_choice; legacy clients keep working unchanged
			// because the legacy field is still populated above.
			'needs_device_pick' => $logicalDeviceContext['needs_device_pick'],
			'existing_user_devices' => $logicalDeviceContext['existing_user_devices'],
			'rememberMe' => $rememberme,
			'must_change_password' => $mustChangePassword,
			// Three versions exposed so the PWA can populate its About modal
			// in one shot, without an extra round-trip per module.
			//   - app_version       : version of the host module (read from
			//                         $smartAuthApp->version when the module
			//                         exposes its DolibarrModules instance)
			//   - smartauth_version : version of smartauth itself
			//   - dolibarr_version  : version of the underlying Dolibarr core
			'app_version' => SmartAuthApp::version(),
			'smartauth_version' => SmartAuthApp::smartauthVersion(),
			'dolibarr_version' => defined('DOL_VERSION') ? (string) DOL_VERSION : '',
		];
		return ([$ret, 200]);
	}

	/**
	 * @api {post} /logout Logout
	 * @apiName PostLogout
	 * @apiGroup Auth
	 * @apiVersion 1.0.0
	 *
	 * @apiDescription Logout the user and revoke all tokens in the current token family.
	 * This invalidates both access and refresh tokens.
	 *
	 * @apiHeader {String} Authorization Bearer access_token
	 * @apiHeader {String} X-DeviceId Unique device identifier
	 *
	 * @apiSuccess {String} user Empty string (logged out)
	 * @apiSuccess {String} token Empty string (revoked)
	 *
	 * @apiSuccessExample {json} Success-Response:
	 * HTTP/1.1 200 OK
	 * {
	 *     "user": "",
	 *     "token": ""
	 * }
	 * @param array $payload Request payload
	 */
	public function logout($payload)
	{
		global $db;
		$user = $payload['user'];
		// dol_syslog("[SmartAuth] AuthController : logout for " . json_encode($payload));
		// RouteController populates the payload with 'jwt_family_id' (and
		// 'jwt_token_id', 'jwt_device_id'), not 'family_id'. The previous
		// code read 'family_id' which is never set, so logout silently
		// revoked nothing.
		$familyId = $payload['jwt_family_id'] ?? $payload['family_id'] ?? '';
		if (!empty($familyId)) {
			dol_syslog("[SmartAuth] AuthController : logout for " . $user->id . ", tokenFamily id=" . $familyId);
			// A failed revocation must NOT be answered with 200: the client
			// would drop its tokens believing the session is dead while the
			// refresh token still works server-side. Surfacing the failure lets
			// the caller retry, which is the only way out of that state.
			if (!self::_revokeTokenFamily($familyId, 'logout')) {
				dol_syslog(
					"[SmartAuth] AuthController::logout: revocation FAILED for family " . $familyId
					. " (user " . $user->id . ") - answering 500 so the client retries",
					LOG_ERR
				);
				return [['error' => 'Logout failed, session may still be active. Please retry.'], 500];
			}
		} else {
			dol_syslog("[SmartAuth] AuthController::logout: no jwt_family_id in payload, nothing revoked", LOG_WARNING);
		}
		// if (!empty($payload['token_id'])) {
		// 	dol_syslog("[SmartAuth] AuthController : logout for " . $user->id . ", token id=" . $payload['token_id']);
		// 	$this->_revokeToken($payload['token_id'], 'logout');
		// }

		$result = $user->call_trigger('USER_LOGOUT', $user);

		$ret = [
			'user' => '',
			'token' => ''
		];
		return ([$ret, 200]);
	}

	/**
	 * @api {post} /device Manage device
	 * @apiName PostDevice
	 * @apiGroup Device
	 * @apiVersion 1.0.0
	 *
	 * @apiDescription Manage device association for the authenticated user.
	 * Two use cases:
	 * 1. Same UUID: Update the device name/label
	 * 2. Different UUID: Switch to an existing device (generates new tokens)
	 *
	 * @apiHeader {String} Authorization Bearer access_token
	 * @apiHeader {String} X-DeviceId Current device UUID
	 *
	 * @apiBody {String} uuid Device UUID to associate
	 * @apiBody {String} [label] Device name/label (for naming the device)
	 * @apiBody {String} [viewport_mode] Persistent UI mode for this logical device.
	 *   One of 'auto' | 'mobile' | 'tablet' | 'desktop'. Applied to the logical
	 *   user_device row that the rename path attaches this technical device to.
	 *   Empty / missing leaves whatever value the row already carries; an
	 *   explicit but unrecognized value yields a 400 invalid_viewport_mode.
	 *
	 * @apiSuccess {String} [message] Status message
	 * @apiSuccess {String} [token] New access token (if device switched)
	 * @apiSuccess {String} [access_token] New access token (if device switched)
	 * @apiSuccess {String} [refresh_token] New refresh token (if device switched)
	 * @apiSuccess {Number} [expires_in] Token lifetime in seconds (if device switched)
	 * @apiSuccess {String} [token_type] Token type (if device switched)
	 *
	 * @apiSuccessExample {json} Success-Response (same device, name updated):
	 * HTTP/1.1 200 OK
	 * {
	 *     "message": "update device name : success"
	 * }
	 *
	 * @apiSuccessExample {json} Success-Response (device switched):
	 * HTTP/1.1 200 OK
	 * {
	 *     "token": "125|eyJ0eXAiOiJKV1Q...",
	 *     "access_token": "125|eyJ0eXAiOiJKV1Q...",
	 *     "refresh_token": "126|eyJ0eXAiOiJKV1Q...",
	 *     "expires_in": 3600,
	 *     "token_type": "Bearer",
	 *     "message": "please use this new token"
	 * }
	 * @param array $payload Request payload
	 */
	public function device($payload = null)
	{
		global $db;
		dol_syslog("[SmartAuth] AuthController : device"); // full debug, payload = " . json_encode($payload));

		$result = "error";

		$token = self::_getBearerToken();
		$decoded = self::_decodeJWT($token, SmartTokenConfig::TYPE_ACCESS);

		$current_uuid = InputSanitizer::sanitizeUUID($_SERVER['HTTP_X_DEVICEID'] ?? '') ?? '';
		$new_uuid = InputSanitizer::sanitizeUUID($payload['uuid'] ?? '') ?? '';
		$new_name = InputSanitizer::sanitizeString($payload['label'] ?? '', 100);

		// Optional viewport_mode (DeviceIdentificationComponent passes it
		// together with the label at first sign-in). Applied to the
		// logical user_device row that the rename path resolves a parent
		// for this technical device. Empty / missing leaves whatever
		// value the row already carries; explicit-but-unknown -> 400 to
		// match the dedicated POST /account/user-devices/{id}/viewport-mode
		// endpoint and avoid a silent fallback.
		$viewport_mode_raw = isset($payload['viewport_mode']) ? (string) $payload['viewport_mode'] : '';
		$viewport_mode = null;
		if ($viewport_mode_raw !== '') {
			$viewport_mode = SmartAuthUserDevice::normaliseViewportMode($viewport_mode_raw);
			if ($viewport_mode === null) {
				dol_syslog("[SmartAuth] AuthController::device rejected invalid viewport_mode='$viewport_mode_raw'", LOG_WARNING);
				return [['error' => 'invalid_viewport_mode'], 400];
			}
		}

		$ret = null;

		// dol_syslog("[SmartAuth] device payload=" . json_encode($payload));
		// dol_syslog("[SmartAuth] device current = $current_uuid and new = $new_uuid");

		//first case : same uuid, update device name
		if ($current_uuid == $new_uuid) {
			if ($new_name != "") {
				$device = new SmartAuthDevices($db);
				$user = $payload['user'];
				if ($device->fetch(null, null, $new_uuid) > 0 && (int) $device->fk_user_creat !== (int) $user->id) {
					// A browser shared by two users carries one uuid: the row
					// belongs to whoever logged in first there, and its label
					// is theirs. The other user must not rename it; the naming
					// popup of the PWA still gets a 200 and closes.
					dol_syslog("[SmartAuth] AuthController::device rename ignored, device " . ((int) $device->id) . " belongs to another user (caller " . ((int) $user->id) . ")", LOG_WARNING);
					return [['message' => 'device belongs to another user, name unchanged'], 200];
				}
				// A device paired for the user by someone else stays a device
				// of its own in his list: giving it the name of another of his
				// active devices would merge it into that one (see
				// _syncLogicalDeviceForRenamedTechnical()). Its own name, given
				// again after a new pairing, is fine.
				$pairingRepo = new SmartAuthQrPairing($db);
				if ($device->id > 0 && $pairingRepo->isDevicePairedBySomeoneElse((int) $device->id, (int) $user->id)) {
					$ownSql = "SELECT fk_user_device, entity FROM " . MAIN_DB_PREFIX . "smartauth_devices WHERE rowid = " . (int) $device->id;
					$ownRes = $db->query($ownSql);
					$ownRow = $ownRes ? $db->fetch_object($ownRes) : null;
					$userDeviceRepo = new SmartAuthUserDevice($db);
					$sameName = $userDeviceRepo->findByLabel((int) $user->id, SmartAuthUserDevice::normaliseLabel($new_name), $ownRow !== null ? (int) $ownRow->entity : (int) ($user->entity ?? 1));
					if ($sameName !== null && (int) $sameName['status'] === SmartAuthUserDevice::STATUS_ACTIVE
						&& (int) $sameName['rowid'] !== (int) ($ownRow->fk_user_device ?? 0)) {
						dol_syslog("[SmartAuth] AuthController::device rename refused, device " . ((int) $device->id) . " paired by someone else would join another device of user " . ((int) $user->id), LOG_WARNING);
						return [['error' => 'device_label_taken'], 409];
					}
				}
				if ($device->id > 0) {
					$device->label = $new_name;
					$result = $device->update($user);
					$message = "update device name : success";
					if ($result) {
						SmartAuthLogger::debug("smartauth::AuthController : device update ok call validate");
						$message = "";
						$device->validate($user);

						// $device->entity is not always hydrated by fetch();
						// pull the canonical entity from the row itself.
						$entSql = "SELECT entity FROM " . MAIN_DB_PREFIX . "smartauth_devices WHERE rowid = " . (int) $device->id;
						$entRes = $db->query($entSql);
						$entRow = $entRes ? $db->fetch_object($entRes) : null;
						$deviceEntity = $entRow !== null ? (int) $entRow->entity : (int) ($user->entity ?? 1);

						// Logical-device sync: the previous behaviour was to
						// collapse every sibling row that shared this label
						// (winner takes all). It killed cross-app sessions
						// every time the user renamed a device. Now the
						// rename is recorded into the new logical layer
						// instead: find or create the matching user_device
						// row and attach this technical device to it. The
						// label on llx_smartauth_devices is kept in sync so
						// legacy queries still see the label.
						$this->_syncLogicalDeviceForRenamedTechnical(
							(int) $user->id,
							(int) $device->id,
							(string) $new_name,
							$deviceEntity,
							$viewport_mode
						);
					}
					$ret = [
						'message' => $message,
					];
				} else {
					SmartAuthLogger::debug("smartauth::AuthController : success but device name is empty");
					$ret = [
						'message' => "success but device name is empty",
					];
				}
			} else {
				SmartAuthLogger::debug("smartauth::AuthController : success same device");
				$ret = [
					'message' => "success, same device",
				];
			}
		} else {
			SmartAuthLogger::debug("smartauth::AuthController : device user choice an existing device current_uuid=$current_uuid and new_uuid=$new_uuid");
			//user choosed an other key ... need to delete current key and make a new one
			$user = $payload['user'];

			// The picker only offers the caller's own devices: an existing
			// uuid owned by someone else would issue tokens on their device.
			$chosen = new SmartAuthDevices($db);
			if ($new_uuid !== '' && $chosen->fetch(null, null, $new_uuid) > 0 && (int) $chosen->fk_user_creat !== (int) $user->id) {
				dol_syslog("[SmartAuth] AuthController::device switch refused, device " . ((int) $chosen->id) . " belongs to another user (caller " . ((int) $user->id) . ")", LOG_WARNING);
				return [['error' => 'device_not_owned'], 403];
			}
			// A device paired for the user by someone else (QR code of his
			// user card) keeps its own identity. Taking over one of his
			// existing devices would hide the notice from that device, and
			// let the new one, held by whoever paired it, acknowledge it.
			$currentDeviceId = (int) ($decoded->device_id ?? 0);
			$pairingRepo = new SmartAuthQrPairing($db);
			if ($pairingRepo->isDevicePairedBySomeoneElse($currentDeviceId, (int) $user->id)) {
				dol_syslog("[SmartAuth] AuthController::device switch refused, device " . $currentDeviceId . " was paired for user " . ((int) $user->id) . " by someone else", LOG_WARNING);
				return [['error' => 'device_paired_by_someone_else'], 403];
			}

			// A family where a lost-response recovery replaced a pair may be
			// held by whoever presented a copy of a spent token: a switch
			// would move that session to a new family, out of reach of the
			// revocation the replaced pair triggers when it shows up
			// (_answerEndedRefreshToken()). The device is chosen right after
			// the login, not in such a family.
			if (self::_familyHadRecovery((int) $decoded->family_id)) {
				dol_syslog("[SmartAuth] AuthController::device switch refused, a lost-response recovery replaced a pair in family " . ((int) $decoded->family_id), LOG_WARNING);
				return [['error' => 'device_switch_refused'], 403];
			}

			//revoke temporary tokens - sorry for them
			self::_revokeTokenFamily($decoded->family_id, 'choice an other existing device');

			// Create token family (for tracking refresh chain)
			$family_id = $this->_createTokenFamily($user->id);
			if ($family_id <= 0) {
				return [['error' => 'Token generation failed'], 500];
			}

			//use uuid user choosed
			$device_id = $this->_createDeviceIdIfNeeded($user->id, $new_uuid);

			// Generate BOTH tokens
			$tokens = $this->_generateTokenPair('user', $user->id, $user->id, $user->login, $payload['entity'], $family_id, $device_id, $new_uuid);
			if ($tokens === null) {
				return [['error' => 'Token generation failed'], 500];
			}

			$ret = [
				'token' => $tokens['access_token'], // to be compatible with "old" process
				'access_token' => $tokens['access_token'],
				'refresh_token' => $tokens['refresh_token'],
				'expires_in' => SmartTokenConfig::ACCESS_TOKEN_LIFETIME,
				'token_type' => 'Bearer',
				'message' => 'please use this new token',
			];
		}

		return ([$ret, 200]);
	}

	/**
	 * Check if token is correct and valid
	 *
	 * Validates JWT token and ensures:
	 * - Token exists and is not revoked
	 * - Token type is 'access' (not 'refresh')
	 * - Token has not expired
	 * - JWT signature is valid
	 *
	 * @return object{
	 *     login: string,
	 *     token_id: int,
	 *     user_id: int,
	 *     entity: int,
	 *     token_type: string,
	 *     family_id: int,
	 *     device_id: int,
	 *     refresh_count: int,
	 *     exp: int,
	 *     jti?: string,
	 *     socid?: int,
	 *     sub?: string
	 * }|null Decoded token payload object with user info, or null on failure (calls json_reply on error)
	 *
	 * The last three are optional: _generateToken() does not emit them. jti
	 * comes with the anti-replay claims, socid with the thirdparty tokens
	 * obapi issues, sub from the OAuth2 side. Every reader guards them.
	 */
	public static function check()
	{
		global $db, $smartAuthAppID, $conf;

		$token = self::_getBearerToken() ?? '';
		$tokenparts = explode('|', $token);
		$token_id = $tokenparts[0];

		$decoded = self::_decodeJWT($token, SmartTokenConfig::TYPE_ACCESS);

		if (!is_object($decoded) || empty($decoded)) {
			dol_syslog("[SmartAuth] decoded token is null", LOG_ERR);
			json_reply('Access denied (invalid token payload)', 401);
		}

		// dol_syslog("[SmartAuth] decoded token is $token :: jwt is " . json_encode($decoded));

		// Verify token contains user identification
		// $decoded->login == user auth
		// $decoded->socid == soc auth (for obapi for example)
		if (empty($decoded->login) && empty($decoded->socid)) {
			dol_syslog("[SmartAuth] login/socid not found in token", LOG_ERR);
			json_reply('Access denied (invalid token payload)', 401);
		}

		if (isset($decoded->token_id) && $decoded->token_id > 0) {
			// * 24 * getDolGlobalInt('SMARTAUTH_TOKEN_EOL_DAYS', 30)
			// Update token last used timestamp and refresh expiry
			$sql = "UPDATE " . MAIN_DB_PREFIX . "smartauth_auth";
			$sql .= " SET date_lastused = '" . $db->idate(dol_now()) . "',";
			$sql .= " date_eol = '" . $db->idate(dol_now() + SmartTokenConfig::ACCESS_TOKEN_LIFETIME) . "',";
			$sql .= " ip = '" . $db->escape(self::get_client_ip()) . "' ";
			$sql .= " WHERE rowid = " . (int) $decoded->token_id;

			SmartAuthLogger::debug("smartauth : update token last used " . $sql);

			// At this point the token is ALREADY fully validated (_decodeJWT has
			// checked the signature, status, type and expiry above). This UPDATE
			// is pure bookkeeping: last-used timestamp, sliding eol and client ip.
			// A write failure -- typically a transient "database is locked" when
			// several authenticated requests hit a SQLite backend concurrently at
			// app boot -- must NOT deny access to an otherwise-valid token.
			// Emitting a 401 here made the client treat a valid session as dead
			// and fire a reactive /refresh, rotating (and under contention,
			// revoking) the whole token family and bouncing the user to /login.
			// Retry a couple of times to absorb a transient lock, then log and
			// carry on returning the decoded token rather than 401.
			$resql = false;
			for ($attempt = 0; $attempt < 3; $attempt++) {
				$resql = $db->query($sql);
				if ($resql) {
					break;
				}
				dol_syslog("[SmartAuth] check(): last-used bookkeeping UPDATE attempt " . ($attempt + 1) . " failed for token_id=" . (int) $decoded->token_id . " (retrying): " . $db->lasterror(), LOG_WARNING);
				usleep(20000); // 20ms backoff before retrying a transient lock
			}
			if (!$resql) {
				// Give up on the bookkeeping write but keep the session alive: the
				// token itself is valid, only the last-used metadata is stale.
				dol_syslog("[SmartAuth] check(): last-used bookkeeping UPDATE gave up for token_id=" . (int) $decoded->token_id . "; token is valid, granting access anyway: " . $db->lasterror(), LOG_WARNING);
			}
		}
		return $decoded;
	}


	private static function _getAuthorizationHeader()
	{
		$headers = null;
		if (isset($_SERVER['Authorization'])) {
			$headers = trim($_SERVER["Authorization"]);
		} elseif (isset($_SERVER['HTTP_AUTHORIZATION'])) {
			$headers = trim($_SERVER["HTTP_AUTHORIZATION"]);
		} elseif (function_exists('apache_request_headers')) {
			$requestHeaders = apache_request_headers();
			$requestHeaders = array_combine(array_map('ucwords', array_keys($requestHeaders)), array_values($requestHeaders));

			if (isset($requestHeaders['Authorization'])) {
				$headers = trim($requestHeaders['Authorization']);
			}
		}

		return $headers;
	}

	private static function _getBearerToken()
	{
		$headers = self::_getAuthorizationHeader();
		SmartAuthLogger::debug("smartauth : _getBearerToken");

		if (!empty($headers)) {
			if (preg_match('/Bearer\s(\S+)/', $headers, $matches)) {
				$token = $matches[1];

				// Validate token format: must be "numeric_id|jwt_base64"
				// JWT format: base64.base64.base64 (header.payload.signature)
				if (!self::_validateBearerTokenFormat($token)) {
					dol_syslog("[SmartAuth] _getBearerToken invalid token format", LOG_WARNING);
					return null;
				}

				SmartAuthLogger::debug("smartauth : _getBearerToken, valid format, return token");
				return $token;
			}
		}

		SmartAuthLogger::debug("smartauth : _getBearerToken empty headers, return null");
		return null;
	}

	/**
	 * Validate Bearer token format
	 *
	 * Expected format: "token_id|jwt_token"
	 * - token_id: numeric identifier (1-20 digits)
	 * - jwt_token: standard JWT format (base64url.base64url.base64url)
	 *
	 * @param string $token Raw token string
	 * @return bool True if format is valid
	 */
	private static function _validateBearerTokenFormat($token)
	{
		if (empty($token) || !is_string($token)) {
			return false;
		}

		// Check max length to prevent DoS (reasonable limit for JWT)
		if (strlen($token) > 2048) {
			dol_syslog("[SmartAuth] token exceeds maximum length", LOG_WARNING);
			return false;
		}

		// Must contain exactly one pipe separator
		if (substr_count($token, '|') !== 1) {
			return false;
		}

		// Split token into parts
		$parts = explode('|', $token);
		if (count($parts) !== 2) {
			return false;
		}

		list($token_id, $jwt) = $parts;

		// Validate token_id: must be numeric (1-20 digits)
		if (!preg_match('/^\d{1,20}$/', $token_id)) {
			dol_syslog("[SmartAuth] invalid token_id format", LOG_WARNING);
			return false;
		}

		// Validate JWT format: three base64url-encoded parts separated by dots
		// Base64url: A-Z, a-z, 0-9, -, _ (no padding = allowed at end)
		$jwtPattern = '/^[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]*$/';
		if (!preg_match($jwtPattern, $jwt)) {
			dol_syslog("[SmartAuth] invalid JWT format", LOG_WARNING);
			return false;
		}

		return true;
	}

	/**
	 * return array with list of entities if multientity is enabled
	 *
	 * @return  [type]  [return description]
	 */
	private function _api_GetListOfEntities()
	{
		global $db;
		$ret = [];

		if (isModEnabled('multicompany')) {
			$sql = "SELECT DISTINCT(rowid), rang, label";
			$sql .= " FROM " . MAIN_DB_PREFIX . "entity";
			$sql .= " WHERE active = 1";
			$sql .= " AND visible = 1";
			$sql .= " ORDER BY rang ASC, rowid ASC";

			$resql = $db->query($sql);
			if ($resql) {
				$i = 0;
				$num_rows = $db->num_rows($resql);
				while ($i < $num_rows) {
					$obj = $db->fetch_object($resql);
					$ret[] = ['id' => $obj->rowid, 'label' => $obj->label];
					$i++;
				}
			}
		}

		//dev time
		// $ret[] = ['id' => 1, 'label' => "CAP-REL"];
		// $ret[] = ['id' => 5, 'label' => "Audit Process"];
		// $ret[] = ['id' => 8, 'label' => "Open-DSI"];
		// $ret[] = ['id' => 9, 'label' => "Vichy"];
		// $ret[] = ['id' => 23, 'label' => "GigaRUN"];

		return $ret;
	}

	/**
	 * return entity for that login
	 *
	 * @return  [type]  [return description]
	 * @param string $login Dolibarr login
	 */
	private function _findEntityForUser($login)
	{
		global $db;
		$def = 0;

		if (isModEnabled('multicompany')) {
			$sql = "SELECT DISTINCT(entity)";
			$sql .= " FROM " . MAIN_DB_PREFIX . "usergroup_user";
			$sql .= " WHERE fk_user in(";
			$sql .= "   SELECT rowid ";
			$sql .= "   FROM " . MAIN_DB_PREFIX . "user";
			$sql .= "   WHERE login='" . $db->escape($login) . "'";
			$sql .= "   OR email ='" . $db->escape($login) . "'";
			$sql .= " )";

			$resql = $db->query($sql);
			if ($resql) {
				$i = 0;
				$num_rows = $db->num_rows($resql);
				while ($i < $num_rows) {
					$array = $db->fetch_array($resql);
					return $array[0];
				}
			}
		}
		return 0;
	}

	/**
	 * Return a valid bcrypt hash to be used as a dummy target for
	 * password_verify() on the auth-failure path.
	 *
	 * Computed once per process and cached so the cost is paid only on
	 * the first failed attempt (subsequent calls reuse the same hash).
	 * Must be a syntactically valid bcrypt string, otherwise
	 * password_verify() short-circuits to false instantly and the timing
	 * equalisation is defeated.
	 *
	 * @return string A pre-computed bcrypt hash that no password matches.
	 */
	private static function _getDummyBcryptHash(): string
	{
		static $dummy = null;
		if ($dummy === null) {
			// bin2hex() so the input never contains a null byte. PHP 8.3+
			// throws ValueError("Bcrypt password must not contain null
			// character") when password_hash() receives raw random_bytes
			// output that happens to include 0x00 (probability ~6% per
			// call). The static cache would never populate, making this
			// failure recur intermittently across requests.
			$dummy = password_hash('SmartAuthDummyTimingHash:' . bin2hex(random_bytes(16)), PASSWORD_BCRYPT);
		}
		return $dummy;
	}

	/**
	 * Resolve the client IP address.
	 *
	 * Delegates to RouteController::get_client_ip(), which honours the
	 * SMARTAUTH_TRUSTED_PROXIES allow-list. The previous local
	 * implementation accepted CF-Connecting-IP / X-Forwarded-For / X-Real-IP
	 * unconditionally, allowing trivial rate-limit bypass (H-1 of
	 * TODO-SECURITY-01). This facade is kept so existing callers and tests
	 * can keep referencing AuthController::get_client_ip().
	 *
	 * @return string Client IP address (validated format), or '0.0.0.0'
	 */
	public static function get_client_ip()
	{
		return RouteController::get_client_ip();
	}

	/**
	 * Get salt2 for device/app identification with fallback
	 *
	 * Priority:
	 * 1. X-App-ID header (best - unique per device)
	 * 2. User-Agent hash (fallback)
	 *
	 * @return string 16-character salt for key derivation
	 * @param string $device_uuid Device UUID, empty when unknown
	 */
	private static function _getSalt2($device_uuid = '')
	{
		// Check for X-DEVICEID header (future-proof for mobile apps)
		if ($device_uuid == '') {
			$device_uuid = InputSanitizer::sanitizeUUID($_SERVER['HTTP_X_DEVICEID'] ?? '') ?? '';
			dol_syslog("[SmartAuth] _getSalt2 debug HTTP_X_DEVICEID : " . $device_uuid);

			if (!empty($device_uuid)) {
				SmartAuthLogger::debug("smartauth : using X-DEVICEID header (hash format) for salt2");
				return substr(hash('sha256', $device_uuid), 0, 16);
			}

			dol_syslog("[SmartAuth] X-DEVICEID empty, falling back to User-Agent", LOG_WARNING);

			// Fallback to User-Agent hash
			$userAgent = $_SERVER['HTTP_USER_AGENT'] ?? 'unknown';
			return substr(hash('sha256', $userAgent), 0, 16);
		} else {
			dol_syslog("[SmartAuth] _getSalt2 debug deviceid is set from function arg value : " . $device_uuid);
			SmartAuthLogger::debug("smartauth : using deviceid from function arg (hash format) for salt2");
			return substr(hash('sha256', $device_uuid), 0, 16);
		}
	}

	/**
	 * Validate and sanitize login/email input
	 *
	 * Uses InputSanitizer for consistent validation across the codebase.
	 * Accepts both email format and plain username (for backwards compatibility)
	 *
	 * @param string $input Raw login/email input
	 * @return string Sanitized login or empty string if invalid
	 */
	private function _validateAndSanitizeLogin($input)
	{
		if (empty($input) || !is_string($input)) {
			return '';
		}

		// Check if it looks like an email
		if (strpos($input, '@') !== false) {
			// Use InputSanitizer for email validation
			$sanitized = InputSanitizer::sanitizeEmail($input);
			if ($sanitized === null) {
				dol_syslog("[SmartAuth] invalid email format for login", LOG_WARNING);
				return '';
			}
			return $sanitized;
		}

		// Plain username: use username sanitization (allows alphanumeric, underscore, hyphen, dot)
		$sanitized = InputSanitizer::sanitizeUsername($input, 255);
		if ($sanitized === null) {
			dol_syslog("[SmartAuth] invalid characters in username", LOG_WARNING);
			return '';
		}

		return $sanitized;
	}


	/**
	 * Create a new token family for tracking refresh chain
	 * @param int $user_id Dolibarr user id
	 */
	private function _createTokenFamily($user_id)
	{
		global $db;

		$sql = "INSERT INTO " . MAIN_DB_PREFIX . "smartauth_token_family";
		$sql .= " (fk_user, created_at, last_refresh_at)";
		$sql .= " VALUES ( ";
		$sql .= (int) $user_id . ", ";
		$sql .= time() . ", " . time() . ")";

		if (!$db->query($sql)) {
			dol_syslog("[SmartAuth] _createTokenFamily: insert failed for user_id=" . (int) $user_id . ": " . $db->lasterror(), LOG_ERR);
			return 0;
		}

		$family_rowid = (int) $db->last_insert_id(MAIN_DB_PREFIX . "smartauth_token_family");
		if ($family_rowid <= 0) {
			dol_syslog("[SmartAuth] _createTokenFamily: no id returned for user_id=" . (int) $user_id, LOG_ERR);
		}

		return $family_rowid;
	}

	/**
	 * Generate access + refresh token pair
	 *
	 * @param   String  $element     dolibarr element (user or societe_account for the moment)
	 * @param   Int  	$element_id  dolibarr id of element
	 * @param   Int  	$user_id     user creator id
	 * @param   String  $login       login to use for that token
	 * @param   Int  	$entity      dolibarr entity
	 * @param   Int     $family_id   token family
	 * @param   Int 	$device_id   device id (foreign key)
	 * @param   String 	$device_uuid device uuid (in case of previous is null and we don't want to use http header value)
	 *
	 * @return  array|null          two token (access & refresh), null when either generation fails
	 * @param int $refresh_count Number of refreshes already done in the family
	 */
	private function _generateTokenPair($element, $element_id, $user_id, $login, $entity, $family_id, $device_id, $device_uuid = '', $refresh_count = 0)
	{
		dol_syslog("[SmartAuth] _generateTokenPair element=$element, element_id=$element_id, user_id=$user_id, login=$login, entity=$entity, family_id=$family_id, device_id=$device_id, device_uuid=$device_uuid, refresh_count=$refresh_count");
		// Generate access token (short-lived)
		$access_token = $this->_generateToken(
			$element,
			$element_id,
			$user_id,
			$login,
			$entity,
			SmartTokenConfig::TYPE_ACCESS,
			SmartTokenConfig::ACCESS_TOKEN_LIFETIME,
			$family_id,
			$device_id,
			$device_uuid,
			$refresh_count
		);

		// Generate refresh token (long-lived)
		$refresh_token = $this->_generateToken(
			$element,
			$element_id,
			$user_id,
			$login,
			$entity,
			SmartTokenConfig::TYPE_REFRESH,
			SmartTokenConfig::REFRESH_TOKEN_LIFETIME,
			$family_id,
			$device_id,
			$device_uuid,
			$refresh_count
		);

		if ($access_token === null || $refresh_token === null) {
			dol_syslog("[SmartAuth] _generateTokenPair: token generation failed for user_id=$user_id (access=" . ($access_token === null ? 'KO' : 'OK') . ", refresh=" . ($refresh_token === null ? 'KO' : 'OK') . ")", LOG_ERR);
			return null;
		}

		// The request issuing this pair (login, refresh, pairing...) is not
		// authenticated: its log line takes the new access token and the user.
		if (class_exists(RouteController::class)) {
			RouteController::noteIssuedSession((int) strtok($access_token, '|'), $element === 'user' ? (int) $element_id : null);
		}

		return [
			'access_token' => $access_token,
			'refresh_token' => $refresh_token
		];
	}

	/**
	 * Generate a JWT token and store it in the database
	 *
	 * Creates an authentication token (access or refresh) for a user/element,
	 * stores it in the smartauth_auth table, and returns the formatted token string.
	 *
	 * @param string      $element      The element type being authenticated ('user', 'societe_account', etc.)
	 * @param int         $element_id   The ID of the element (user ID, societe ID, etc.)
	 * @param int         $user_id      The user ID associated with this token
	 * @param string      $login        The login/username for the token payload
	 * @param int         $entity       The entity ID (for multi-company support)
	 * @param string      $token_type   The type of token ('access' or 'refresh')
	 * @param int         $lifetime     Token lifetime in seconds
	 * @param int         $family_id    The token family ID (parent token ID for token rotation)
	 * @param int         $device_id    The device ID associated with this token
	 * @param string|null $device_uuid  Optional device UUID for additional identification
	 *
	 * @return string|null The generated token in format "rowid|jwt_token", or null on failure
	 * @param int $refresh_count Number of refreshes already done in the family
	 */
	private function _generateToken($element, $element_id, $user_id, $login, $entity, $token_type, $lifetime, $family_id, $device_id,  $device_uuid = null, $refresh_count = 0)
	{
		global $db, $smartAuthAppID;

		dol_syslog("[SmartAuth] _generateToken element=$element, element_id=$element_id, user_id=$user_id, login=$login, entity=$entity, token_type=$token_type, lifetime=$lifetime, family_id=$family_id, device_id=$device_id,  device_uuid=$device_uuid");

		// Validate enum values against whitelist
		$safeElement = ValidationSchemas::validateEnum('auth_element', $element, null);
		if ($safeElement === null) {
			dol_syslog("[SmartAuth] _generateToken invalid element: $element", LOG_ERR);
			return null;
		}

		$safeTokenType = ValidationSchemas::validateEnum('token_type', $token_type, null);
		if ($safeTokenType === null) {
			dol_syslog("[SmartAuth] _generateToken invalid token_type: $token_type", LOG_ERR);
			return null;
		}

		// Sanitize IP address
		$clientIp = InputSanitizer::sanitizeIP($this->get_client_ip()) ?? '0.0.0.0';

		$salt = substr(bin2hex(random_bytes(32)), 0, 32);
		$salt2 = $this->_getSalt2($device_uuid); // same as app_id logic but for device

		// Insert token into database
		$sql = "INSERT INTO " . MAIN_DB_PREFIX . "smartauth_auth";
		$sql .= " (appuid, salt, date_creation, date_eol, fk_user_creat, fk_authid, fk_device_id, ";
		$sql .= " auth_element, token_type, family_id, ip, status, entity, refresh_count)";
		$sql .= " VALUES (";
		$sql .= (int) $smartAuthAppID . ", ";
		$sql .= "'" . $salt . "', ";
		$sql .= "'" . $db->idate(dol_now()) . "', ";
		$sql .= "'" . $db->idate(dol_now() + $lifetime) . "', ";
		$sql .= (int) $user_id . ", ";
		$sql .= (int) $element_id . ", ";
		$sql .= (int) $device_id . ", ";
		$sql .= "'" . $db->escape($safeElement) . "', ";
		$sql .= "'" . $db->escape($safeTokenType) . "', ";
		$sql .= ($family_id ? (int) $family_id : "NULL") . ", ";
		$sql .= "'" . $db->escape($clientIp) . "', ";
		$sql .= self::STATUS_VALID . ", ";
		$sql .= (int) $entity . ", ";
		$sql .= (int) $refresh_count . ")";

		$resql = $db->query($sql);
		if (!$resql) {
			dol_syslog("[SmartAuth] Failed to create token: " . $db->lasterror(), LOG_ERR);
			return null;
		}

		$token_id = $db->last_insert_id(MAIN_DB_PREFIX . "smartauth_auth");
		dol_syslog("[SmartAuth] _generateToken id=$token_id");

		// Generate unique JWT ID to prevent replay attacks
		$jti = bin2hex(random_bytes(16));

		// Build JWT payload. iss/iat/nbf/typ are added as part of H-14
		// (TODO-SECURITY-01) so that _decodeJWT can perform the standard
		// RFC 7519 / RFC 8725 claim checks on every refresh.
		$now = time();
		$payload = [
			"jti" => $jti,
			"iss" => \SmartAuth\Api\OAuth2\OAuthConfig::getIssuer(),
			"iat" => $now,
			"nbf" => $now,
			"login" => $login,
			"user_id" => $user_id,
			"entity" => $entity,
			"token_type" => $token_type,
			"family_id" => $family_id,
			"device_id" => $device_id,
			"refresh_count" => (int) $refresh_count,
			"exp" => $now + $lifetime,
		];

		$key = $salt . $salt2 . JwtKeyHelper::getKey();
		// 'typ' header explicitly set for RFC 8725 §3.11 compliance
		$jwt = JWT::encode($payload, $key, 'HS256', null, ['typ' => 'JWT']);

		// Return token_id|jwt format
		return $token_id . '|' . $jwt;
	}

	/**
	 * Check token family validity (detect replay attacks)
	 * @param int $family_id Token family row id
	 * @param int $user_id Dolibarr user id
	 */
	private function _checkTokenFamily($family_id, $user_id)
	{
		global $db;
		dol_syslog("[SmartAuth] _checkTokenFamily family_id=$family_id, user_id=$user_id");

		$sql = "SELECT revoked, refresh_count, fk_user, created_at";
		$sql .= " FROM " . MAIN_DB_PREFIX . "smartauth_token_family";
		$sql .= " WHERE rowid = " . ((int) $family_id);

		$resql = $db->query($sql);
		if (!$resql || $db->num_rows($resql) == 0) {
			return ['valid' => false, 'reason' => 'family_not_found'];
		}

		$family = $db->fetch_object($resql);

		if ($family->revoked) {
			return ['valid' => false, 'reason' => 'family_revoked'];
		}

		if ($family->fk_user != $user_id) {
			return ['valid' => false, 'reason' => 'user_mismatch'];
		}

		// Bounded lifetime: a session renewed every hour would otherwise
		// never end, and neither would a stolen one the device stopped using.
		$maxDays = getDolGlobalInt('SMARTAUTH_TOKEN_FAMILY_MAX_DAYS', SmartTokenConfig::FAMILY_MAX_LIFETIME_DAYS);
		if ($maxDays > 0 && time() - (int) $family->created_at > $maxDays * 86400) {
			return ['valid' => false, 'reason' => 'family_expired'];
		}

		return ['valid' => true];
	}

	/**
	 * Update token family after successful refresh
	 * @param int $family_id Token family row id
	 * @param int $new_count New refresh counter
	 */
	private function _updateTokenFamily($family_id, $new_count)
	{
		global $db;

		$sql = "UPDATE " . MAIN_DB_PREFIX . "smartauth_token_family";
		$sql .= " SET last_refresh_at = " . time();
		$sql .= ", refresh_count = " . (int) $new_count;
		$sql .= " WHERE rowid = " . ((int) $family_id);

		$db->query($sql);
	}

	/**
	 * Revoke previous active token families for the same (user, device, app, entity)
	 * tuple. Called at login time before issuing a fresh family so that a single
	 * physical device can hold at most one live session per application -- but
	 * remains free to keep concurrent sessions on other SmartMaker apps or on
	 * other physical devices.
	 *
	 * Scope rationale: the scoping key is (fk_user_creat, fk_device_id, appuid,
	 * entity). Filtering on appuid is what keeps capTodo from killing capCRM,
	 * filtering on fk_device_id is what keeps the mobile from killing the web,
	 * and filtering on entity respects Dolibarr multi-company isolation.
	 *
	 * @param   int $user_id    Authenticated user (must match fk_user_creat)
	 * @param   int $device_id  smartauth_devices.rowid resolved from the device UUID
	 * @param   int $entity     Dolibarr entity (multi-company isolation)
	 *
	 * @return  int             Number of families revoked (>=0)
	 */
	private function _revokePreviousFamiliesForDeviceApp($user_id, $device_id, $entity)
	{
		global $db, $smartAuthAppID;

		$user_id = (int) $user_id;
		$device_id = (int) $device_id;
		$entity = (int) $entity;
		$appuid = (int) ($smartAuthAppID ?? 0);

		if ($user_id <= 0 || $device_id <= 0) {
			dol_syslog("[SmartAuth] _revokePreviousFamiliesForDeviceApp skipped: user_id=$user_id device_id=$device_id", LOG_WARNING);
			return 0;
		}
		// Without an app id we cannot scope the revocation. Bail out rather
		// than risk killing every session of the user on this device.
		if ($appuid <= 0) {
			dol_syslog("[SmartAuth] _revokePreviousFamiliesForDeviceApp skipped: empty smartAuthAppID", LOG_WARNING);
			return 0;
		}

		$sql = "SELECT DISTINCT family_id FROM " . MAIN_DB_PREFIX . "smartauth_auth";
		$sql .= " WHERE fk_user_creat = " . $user_id;
		$sql .= " AND fk_device_id = " . $device_id;
		$sql .= " AND appuid = " . $appuid;
		$sql .= " AND entity = " . $entity;
		$sql .= " AND status = " . self::STATUS_VALID;
		$sql .= " AND family_id IS NOT NULL";

		$resql = $db->query($sql);
		if (!$resql) {
			dol_syslog("[SmartAuth] _revokePreviousFamiliesForDeviceApp select failed: " . $db->lasterror(), LOG_ERR);
			return 0;
		}

		$families = [];
		while ($obj = $db->fetch_object($resql)) {
			$families[] = (int) $obj->family_id;
		}

		foreach ($families as $fid) {
			self::_revokeTokenFamily($fid, 'replaced_by_new_session');
		}

		if (count($families) > 0) {
			dol_syslog("[SmartAuth] _revokePreviousFamiliesForDeviceApp revoked " . count($families) . " families for user=$user_id device=$device_id app=$appuid entity=$entity", LOG_INFO);
		}

		return count($families);
	}

	/**
	 * Revoke entire token family, example of reason: security breach detected)
	 *
	 * Both UPDATE results are tested and the outcome is returned. This is not
	 * defensive style: every caller here is a security decision (replay
	 * detected, suspicious family, logout, disabled subject). Logging an
	 * unconditional success while an UPDATE failed on a lock timeout meant a
	 * revocation that never happened was traced as done, /logout answered 200,
	 * and the token kept passing until its own expiry.
	 *
	 * @param   string|int  $family_id  id of family token
	 * @param   string      $reason     reason of revocation
	 * @return  bool                    true when BOTH updates went through
	 */
	/**
	 * Was this jti consumed just now, i.e. is this a concurrent use rather than
	 * a replay?
	 *
	 * Window configurable through SMARTAUTH_REFRESH_RACE_WINDOW (seconds,
	 * default 10). Short on purpose: it must cover a client retry, not a token
	 * that resurfaces later. Unknown or unreadable jti -> false, so anything the
	 * database cannot vouch for is treated as a replay (fail-closed).
	 *
	 * @param  string $jti
	 * @return bool
	 */
	private static function _isConcurrentRefreshRace($jti)
	{
		global $db;

		$window = getDolGlobalInt('SMARTAUTH_REFRESH_RACE_WINDOW', 10);
		if ($window <= 0) {
			return false;
		}

		$sql = "SELECT used_at FROM " . MAIN_DB_PREFIX . "smartauth_jti_used";
		$sql .= " WHERE jti = '" . $db->escape($jti) . "'";
		$resql = $db->query($sql);
		if (!$resql) {
			dol_syslog("[SmartAuth] _isConcurrentRefreshRace: lookup failed: " . $db->lasterror(), LOG_ERR);
			return false;
		}
		$row = $db->fetch_object($resql);
		if (!is_object($row)) {
			return false;
		}

		return (time() - (int) $row->used_at) <= $window;
	}

	/**
	 * Is the subject behind a refresh still allowed to hold a session?
	 *
	 * The refresh path only ever verified the TOKEN (signature, status, family,
	 * counter), never the account behind it. So disabling a user in Dolibarr
	 * had no effect on a live session: every rotation minted a fresh pair and
	 * pushed the expiry another full lifetime away, forever. The check runs on
	 * the account as it stands NOW, which is the whole point.
	 *
	 * Resolution by id first (the signed payload carries user_id), falling back
	 * to the login when the payload predates it.
	 *
	 * @param  int|string $userId  user id from the refresh payload
	 * @param  string     $login   login from the refresh payload
	 * @param  int|string $entity  entity from the refresh payload
	 * @return bool                false when the session must not be renewed
	 */
	private static function _refreshSubjectStillActive($userId, $login, $entity)
	{
		global $db;

		$user = new User($db);
		$res = 0;
		if ((int) $userId > 0) {
			$res = $user->fetch((int) $userId);
		}
		if ($res <= 0 && $login !== '') {
			$res = $user->fetch(0, $login, 0, 0, (int) $entity);
		}

		if ($res <= 0) {
			dol_syslog(
				"[SmartAuth] refresh rejected: subject no longer exists (user_id=" . (int) $userId
				. ", login=" . $login . ", entity=" . (int) $entity . ")",
				LOG_WARNING
			);
			return false;
		}

		if ((int) ($user->statut ?? 0) !== 1) {
			dol_syslog(
				"[SmartAuth] refresh rejected: subject disabled (user_id=" . $user->id
				. ", login=" . $login . ", statut=" . var_export($user->statut ?? null, true) . ")",
				LOG_WARNING
			);
			return false;
		}

		if (method_exists($user, 'isNotIntoValidityDateRange') && $user->isNotIntoValidityDateRange()) {
			dol_syslog(
				"[SmartAuth] refresh rejected: subject outside its validity window (user_id=" . $user->id
				. ", login=" . $login . ")",
				LOG_WARNING
			);
			return false;
		}

		return true;
	}

	/**
	 * Detect the reuse of an already-rotated refresh token and revoke its
	 * whole family.
	 *
	 * Called from the one place that can see it: the lookup that filters on
	 * status = VALID and finds nothing. Re-reading the row WITHOUT that filter
	 * tells the two cases apart:
	 *   - status LOGOUT + salt 'refresh_used' -> the token was spent by a
	 *     legitimate rotation and is being presented again: reuse, revoke.
	 *   - anything else (unknown id, cancelled, expired, already revoked by an
	 *     admin) -> nothing to conclude, leave the family alone.
	 *
	 * Deliberately narrow: revoking on any unknown token id would let anyone
	 * kill a session by guessing an integer.
	 *
	 * Rotations no longer write 'refresh_used': they keep the salt, and a
	 * token presented again is authenticated first (_endedRefreshTokenRow(),
	 * _answerEndedRefreshToken()). This covers the tokens rotated before,
	 * which cannot be authenticated any more: the decision still rests on the
	 * token id alone, so it is limited to those that have not expired.
	 *
	 * @param  int $token_id
	 * @return bool  true when a reuse was detected AND the family revoked
	 */
	private static function _revokeFamilyOnRefreshReuse($token_id)
	{
		global $db;

		if ($token_id <= 0) {
			return false;
		}

		$sql = "SELECT status, salt, family_id, date_eol FROM " . MAIN_DB_PREFIX . "smartauth_auth";
		$sql .= " WHERE rowid = " . (int) $token_id;
		$resql = $db->query($sql);
		if (!$resql) {
			dol_syslog("[SmartAuth] _revokeFamilyOnRefreshReuse: lookup failed for token_id=$token_id: " . $db->lasterror(), LOG_ERR);
			return false;
		}
		$row = $db->fetch_object($resql);
		if (!is_object($row)) {
			return false;
		}

		if ((int) $row->status !== self::STATUS_LOGOUT || $row->salt !== 'refresh_used') {
			return false;
		}
		if (empty($row->date_eol) || $db->jdate($row->date_eol) < dol_now()) {
			return false;
		}

		// Same grace window as the jti path: the row was flipped to
		// 'refresh_used' by the rotation itself, so a client that fired twice
		// arrives here a fraction of a second later. Revoking then would log the
		// rightful user out for retrying a request.
		// The rotation time is the used_at the rotation wrote for this token
		// in llx_smartauth_jti_used, a Unix time like dol_now(). It used to
		// be the tms of the row: a TIMESTAMP the database fills in its own
		// time zone, read back by jdate() in PHP's. With PHP in Europe/Paris
		// and the database in UTC, a rotation done a second ago looked an
		// hour old, the window never applied and a retry revoked the family.
		$window = getDolGlobalInt('SMARTAUTH_REFRESH_RACE_WINDOW', 10);
		$rotatedAt = self::_refreshRotationTime((int) $token_id);
		if ($window > 0 && $rotatedAt > 0 && (dol_now() - $rotatedAt) <= $window) {
			dol_syslog(
				"[SmartAuth] _revokeFamilyOnRefreshReuse: token_id=$token_id was rotated " . (dol_now() - $rotatedAt)
				. "s ago, treating as a concurrent refresh - family kept",
				LOG_WARNING
			);
			return false;
		}

		$familyId = (int) ($row->family_id ?? 0);
		if ($familyId <= 0) {
			dol_syslog("[SmartAuth] REFRESH TOKEN REUSE detected on token_id=$token_id but the row carries no family - nothing to revoke", LOG_WARNING);
			return false;
		}

		dol_syslog("[SmartAuth] REFRESH TOKEN REUSE detected on token_id=$token_id - revoking family $familyId", LOG_ERR);
		return self::_revokeTokenFamily($familyId, 'refresh_token_reuse');
	}

	/**
	 * Revoke every token of a family, for a caller outside this class (a
	 * session issued but not handed out, see QrPairController::poll()).
	 *
	 * @param int $family_id Token family row id
	 * @param string $reason Revocation reason stored on the tokens
	 * @return bool
	 */
	public static function revokeTokenFamily($family_id, $reason = 'family_revoked')
	{
		return self::_revokeTokenFamily($family_id, $reason);
	}

	/**
	 * rowid of the existing llx_smartauth_devices row a token issued by
	 * generateTokenForAuthenticatedUser() for $device_uuid would go to, 0 when
	 * there is none yet.
	 *
	 * @param string $device_uuid X-DeviceId of the device, or its User-Agent when it sent none
	 * @return int
	 */
	public static function findDeviceIdForUuid($device_uuid)
	{
		// The hash only squeezes the User-Agent fallback into the 64-char
		// column (see generateTokenForAuthenticatedUser()).
		$isRealUuid = InputSanitizer::sanitizeUUID($device_uuid) !== null;
		$device_id = (int) self::getDeviceIDFromUUID($isRealUuid ? $device_uuid : hash('sha256', $device_uuid));
		if ($device_id <= 0 && $isRealUuid) {
			// Backward compatibility: rows written before the unification carry
			// the hash. Reuse them instead of creating a duplicate.
			$device_id = (int) self::getDeviceIDFromUUID(hash('sha256', $device_uuid));
			if ($device_id > 0) {
				dol_syslog('[SmartAuth] findDeviceIdForUuid: reusing the legacy hashed device row for this UUID', LOG_INFO);
			}
		}
		return max(0, $device_id);
	}

	/**
	 * Whether $userId still has a session on the device $deviceId: a refresh
	 * token neither revoked nor expired. A failed lookup answers true, so
	 * that a security check relying on it refuses rather than lets through.
	 *
	 * @param int $userId   User
	 * @param int $deviceId rowid of the llx_smartauth_devices row
	 * @return bool
	 */
	public static function hasValidSessionOnDevice($userId, $deviceId)
	{
		global $db;

		if ((int) $userId <= 0 || (int) $deviceId <= 0) {
			return false;
		}
		$sql = "SELECT rowid FROM " . MAIN_DB_PREFIX . "smartauth_auth";
		$sql .= " WHERE fk_user_creat = " . ((int) $userId);
		$sql .= " AND fk_device_id = " . ((int) $deviceId);
		$sql .= " AND token_type = '" . $db->escape(SmartTokenConfig::TYPE_REFRESH) . "'";
		$sql .= " AND status = " . self::STATUS_VALID;
		$sql .= " AND date_eol > '" . $db->idate(dol_now()) . "'";
		$resql = $db->query($sql . $db->plimit(1));
		if (!$resql) {
			dol_syslog("[SmartAuth] hasValidSessionOnDevice failed: " . $db->lasterror(), LOG_ERR);
			return true;
		}
		return (bool) $db->fetch_object($resql);
	}

	/**
	 * When a refresh token was spent by a rotation: the used_at (Unix time) the
	 * rotation recorded with its jti and its token id.
	 *
	 * @param  int $token_id  Refresh token row id
	 * @return int            Unix time, 0 when the rotation left no record (unknown, fail-closed)
	 */
	private static function _refreshRotationTime($token_id)
	{
		global $db;

		$sql = "SELECT MAX(used_at) as used_at FROM " . MAIN_DB_PREFIX . "smartauth_jti_used";
		$sql .= " WHERE token_id = " . (int) $token_id;
		$resql = $db->query($sql);
		if (!$resql) {
			dol_syslog("[SmartAuth] _refreshRotationTime: lookup failed for token_id=$token_id: " . $db->lasterror(), LOG_ERR);
			return 0;
		}
		$row = $db->fetch_object($resql);

		return is_object($row) ? (int) $row->used_at : 0;
	}

	/**
	 * Release a jti marked by a rotation that could not be completed (the
	 * database refused to spend the token), so that the retry of the device
	 * is not taken for a replay.
	 *
	 * @param  string $jti  JWT ID marked by _markJtiAsUsed()
	 * @return void
	 */
	private static function _unmarkJtiAsUsed($jti)
	{
		global $db;

		$sql = "DELETE FROM " . MAIN_DB_PREFIX . "smartauth_jti_used";
		$sql .= " WHERE jti = '" . $db->escape((string) $jti) . "'";
		if (!$db->query($sql)) {
			dol_syslog("[SmartAuth] _unmarkJtiAsUsed: jti=" . substr((string) $jti, 0, 8) . "... not released: " . $db->lasterror(), LOG_ERR);
		}
	}

	/**
	 * Whether a lost-response recovery replaced a pair in this family: a
	 * refresh token revoked with its salt kept and never spent by a rotation
	 * (see _revokeUnusedPairAfter()).
	 *
	 * @param  int  $family_id  Token family
	 * @return bool
	 */
	private static function _familyHadRecovery($family_id)
	{
		global $db;

		$sql = "SELECT rowid, salt FROM " . MAIN_DB_PREFIX . "smartauth_auth";
		$sql .= " WHERE family_id = " . (int) $family_id;
		$sql .= " AND token_type = '" . $db->escape(SmartTokenConfig::TYPE_REFRESH) . "'";
		$sql .= " AND status = " . self::STATUS_LOGOUT;
		$resql = $db->query($sql);
		if (!$resql) {
			dol_syslog("[SmartAuth] _familyHadRecovery: lookup failed for family $family_id: " . $db->lasterror(), LOG_ERR);
			// Cannot tell: refuse what depends on it (fail closed).
			return true;
		}
		while ($row = $db->fetch_object($resql)) {
			if (preg_match('/^[0-9a-f]{32}$/', (string) $row->salt) && self::_refreshRotationTime((int) $row->rowid) <= 0) {
				return true;
			}
		}

		return false;
	}

	/**
	 * @param int $family_id Token family row id
	 * @param string $reason Revocation reason stored on the tokens
	 */
	private static function _revokeTokenFamily($family_id, $reason = 'family_revoked')
	{
		global $db;

		$ok = true;

		// Mark family as revoked
		$sql = "UPDATE " . MAIN_DB_PREFIX . "smartauth_token_family";
		$sql .= " SET revoked = 1";
		$sql .= " WHERE rowid = " . ((int) $family_id);
		if (!$db->query($sql)) {
			dol_syslog(
				"[SmartAuth] _revokeTokenFamily: family flag UPDATE failed for family $family_id"
				. " (reason=$reason): " . $db->lasterror(),
				LOG_ERR
			);
			$ok = false;
		}

		// Revoke all tokens in this family
		$sql = "UPDATE " . MAIN_DB_PREFIX . "smartauth_auth";
		$sql .= " SET status = " . self::STATUS_LOGOUT;
		$sql .= ", salt = '" . $db->escape($reason) . "'";
		$sql .= " WHERE family_id = " . (int) $family_id;
		if (!$db->query($sql)) {
			dol_syslog(
				"[SmartAuth] _revokeTokenFamily: token UPDATE failed for family $family_id"
				. " (reason=$reason): " . $db->lasterror(),
				LOG_ERR
			);
			$ok = false;
		}

		if ($ok) {
			dol_syslog("[SmartAuth] Token family $family_id revoked (reason=$reason)", LOG_INFO);
		} else {
			dol_syslog("[SmartAuth] Token family $family_id NOT fully revoked (reason=$reason)", LOG_ERR);
		}

		return $ok;
	}

	/**
	 * Revoke single token
	 *
	 * The reason is written over the salt, which also makes the token
	 * impossible to authenticate again. Without a reason (null) the row
	 * leaves STATUS_VALID but keeps its salt, so a later presentation can
	 * still be verified as the genuine token from the same device: that is
	 * what tells a retry, a lost response and a stolen copy apart
	 * (_answerEndedRefreshToken()). The rotation revokes so: it used to write
	 * 'refresh_used' there, it is recorded in llx_smartauth_jti_used now.
	 *
	 * Only a VALID row is revoked, false tells that something else ended
	 * the token in between; null that the database refused the update.
	 *
	 * @param int         $token_id Token row id
	 * @param string|null $reason   Revocation reason stored on the token, null to keep the salt
	 * @return bool|null            True when this call revoked the token, false when it was no longer valid, null on a database failure
	 */
	private function _revokeToken($token_id, $reason = 'manual')
	{
		global $db;

		$sql = "UPDATE " . MAIN_DB_PREFIX . "smartauth_auth";
		$sql .= " SET status = " . self::STATUS_LOGOUT;
		if ($reason !== null) {
			$sql .= ", salt = '" . $db->escape($reason) . "'";
		}
		$sql .= " WHERE rowid = " . (int) $token_id;
		$sql .= " AND status = " . self::STATUS_VALID;

		$resql = $db->query($sql);
		if (!$resql) {
			dol_syslog("[SmartAuth] revokeToken error: " . $db->lasterror(), LOG_ERR);
			return null;
		}
		if ((int) $db->affected_rows($resql) !== 1) {
			dol_syslog("[SmartAuth] revokeToken: token $token_id was no longer valid", LOG_WARNING);
			return false;
		}
		dol_syslog("[SmartAuth] revokeToken success");
		return true;
	}

	/**
	 * The row of a refresh token that left STATUS_VALID with its salt kept,
	 * so that it can still be authenticated:
	 *   - spent by a rotation: spent_at is the time of that rotation,
	 *     recorded in llx_smartauth_jti_used;
	 *   - revoked without being spent (the pair a lost-response recovery
	 *     replaced, or a revocation that only sets the status): spent_at 0.
	 * Unknown ids and tokens revoked with a reason written over the salt
	 * (logout, admin, reuse) are null and stay refused as before.
	 *
	 * @param  int         $token_id  Refresh token row id
	 * @return object|null            Row as _decodeJWT() loads it, with spent_at
	 */
	private static function _endedRefreshTokenRow($token_id)
	{
		global $db;

		$sql = "SELECT rowid as token_id, salt, token_type, fk_authid, entity, date_eol, status, family_id, refresh_count";
		$sql .= " FROM " . MAIN_DB_PREFIX . "smartauth_auth";
		$sql .= " WHERE rowid = " . (int) $token_id;
		$sql .= " AND status = " . self::STATUS_LOGOUT;
		$sql .= " AND token_type = '" . $db->escape(SmartTokenConfig::TYPE_REFRESH) . "'";
		$resql = $db->query($sql);
		if (!$resql) {
			dol_syslog("[SmartAuth] _endedRefreshTokenRow: lookup failed for token_id=$token_id: " . $db->lasterror(), LOG_ERR);
			return null;
		}
		$row = $db->fetch_object($resql);
		// A salt is 32 hex characters (_generateToken()), a revocation reason never is.
		if (!is_object($row) || !preg_match('/^[0-9a-f]{32}$/', (string) $row->salt)) {
			return null;
		}
		$row->spent_at = self::_refreshRotationTime((int) $token_id);

		return $row;
	}

	/**
	 * Answer a refresh token that already left STATUS_VALID, once
	 * _decodeJWT() authenticated it (genuine token, same device).
	 *
	 *   - Revoked without being spent: the pair a lost-response recovery
	 *     replaced never reached the device that asked for the recovery, so
	 *     whoever presents it holds a copy (or the session was ended). The
	 *     whole family is revoked.
	 *   - Spent within SMARTAUTH_REFRESH_RACE_WINDOW (10 s): the same device
	 *     fired twice, or another tab of the app refreshed with the same
	 *     token. 409, the caller retries. It used to be a 401, which the app
	 *     reads as the end of the session.
	 *   - Spent within SMARTAUTH_REFRESH_RECOVERY_WINDOW (seconds, 300 by
	 *     default, 0 disables) and the pair that rotation issued is complete
	 *     and was never used: the response was lost on the way (network
	 *     switch, VPN, a dropped connection). Without this, the device had
	 *     only the spent token left and its session ended at once, although
	 *     nobody else had used it. That pair is revoked (salt kept, so that
	 *     it betrays a copy if it ever shows up) and null tells refresh() to
	 *     issue a new one. Once per spent token.
	 *   - Otherwise a reuse: the whole family is revoked.
	 *
	 * @param  object  $decoded    Payload of the refresh token, with smartauth_spent_at
	 * @param  int     $family_id  Its token family
	 * @return array|null          Response to send, null to issue a new pair
	 */
	private function _answerEndedRefreshToken($decoded, $family_id)
	{
		$tokenId = (int) $decoded->token_id;
		$spentAt = (int) $decoded->smartauth_spent_at;

		if ($spentAt > 0) {
			$elapsed = dol_now() - $spentAt;

			$raceWindow = getDolGlobalInt('SMARTAUTH_REFRESH_RACE_WINDOW', 10);
			if ($raceWindow > 0 && $elapsed <= $raceWindow) {
				dol_syslog("[SmartAuth] refresh: token_id=$tokenId was rotated {$elapsed}s ago, concurrent refresh, asked to retry - family kept", LOG_WARNING);
				return [['error' => 'Refresh already in progress, please retry.'], 409];
			}

			$recoveryWindow = getDolGlobalInt('SMARTAUTH_REFRESH_RECOVERY_WINDOW', 300);
			if ($recoveryWindow > 0 && $elapsed <= $recoveryWindow
				&& self::_revokeUnusedPairAfter($family_id, (int) ($decoded->refresh_count ?? 0))) {
				dol_syslog("[SmartAuth] refresh: token_id=$tokenId was rotated {$elapsed}s ago and the pair it gave was never used: lost response, new pair issued for family $family_id", LOG_WARNING);
				return null;
			}
		}

		dol_syslog("[SmartAuth] REFRESH TOKEN REUSE detected on token_id=$tokenId (" . ($spentAt > 0 ? "spent" : "revoked, never spent") . ") - revoking family $family_id", LOG_ERR);
		self::_revokeTokenFamily($family_id, 'refresh_token_reuse');
		return [['error' => 'Security violation detected. Token reuse is not allowed.'], 401];
	}

	/**
	 * Revoke the pair a rotation issued, provided it is exactly that pair
	 * (one access token, one refresh token, nothing else issued since) and
	 * neither token was ever used: the access token never presented
	 * (date_lastused, set by check()), the refresh token still valid. The
	 * salts are kept: presented later with a genuine signature, a token of
	 * this pair betrays a copy (_answerEndedRefreshToken()).
	 *
	 * @param  int  $family_id      Token family
	 * @param  int  $refresh_count  Rotation counter of the spent refresh token
	 * @return bool                 True when the pair was unused and is now revoked; false otherwise, the caller then revokes the whole family (a token the conditional update may have revoked meanwhile goes with it)
	 */
	private static function _revokeUnusedPairAfter($family_id, $refresh_count)
	{
		global $db;

		if ($family_id <= 0) {
			return false;
		}
		$sql = "SELECT rowid, token_type, status, date_lastused FROM " . MAIN_DB_PREFIX . "smartauth_auth";
		$sql .= " WHERE family_id = " . (int) $family_id;
		$sql .= " AND refresh_count > " . (int) $refresh_count;
		$resql = $db->query($sql);
		if (!$resql) {
			dol_syslog("[SmartAuth] _revokeUnusedPairAfter: lookup failed for family $family_id: " . $db->lasterror(), LOG_ERR);
			return false;
		}
		$pair = array();
		while ($row = $db->fetch_object($resql)) {
			// Spent, revoked or already replaced by a recovery: used, or a
			// second recovery for the same spent token.
			if ((int) $row->status !== self::STATUS_VALID) {
				return false;
			}
			if ($row->token_type === SmartTokenConfig::TYPE_ACCESS && !empty($row->date_lastused)) {
				return false;
			}
			$pair[(string) $row->token_type][] = (int) $row->rowid;
		}
		// Exactly the pair of that rotation: a missing token (deleted by an
		// admin, a generation that failed) is not a lost response.
		if (count($pair) !== 2 || count($pair[SmartTokenConfig::TYPE_ACCESS] ?? array()) !== 1 || count($pair[SmartTokenConfig::TYPE_REFRESH] ?? array()) !== 1) {
			return false;
		}
		$ids = array($pair[SmartTokenConfig::TYPE_ACCESS][0], $pair[SmartTokenConfig::TYPE_REFRESH][0]);

		// The same conditions in the UPDATE: a token used meanwhile is not
		// revoked, and the count tells it apart.
		$sql = "UPDATE " . MAIN_DB_PREFIX . "smartauth_auth";
		$sql .= " SET status = " . self::STATUS_LOGOUT;
		$sql .= " WHERE rowid IN (" . implode(',', $ids) . ")";
		$sql .= " AND status = " . self::STATUS_VALID . " AND date_lastused IS NULL";
		$resupdate = $db->query($sql);
		if (!$resupdate) {
			dol_syslog("[SmartAuth] _revokeUnusedPairAfter: revocation failed for family $family_id: " . $db->lasterror(), LOG_ERR);
			return false;
		}
		if ((int) $db->affected_rows($resupdate) !== 2) {
			dol_syslog("[SmartAuth] _revokeUnusedPairAfter: a token of family $family_id changed meanwhile, not a lost response", LOG_WARNING);
			return false;
		}

		return true;
	}

	/**
	 * Mark a JWT ID (jti) as used to prevent replay attacks
	 * This operation is atomic - if the jti already exists, returns false
	 *
	 * A failed INSERT is only a replay when the jti row is really there. Any
	 * other failure (missing table, locked or full database) returns null:
	 * the caller still refuses the refresh, but must not revoke the family
	 * of a legitimate user for a storage fault. The row is read back rather
	 * than trusting lasterrno(), whose duplicate-key code differs per driver
	 * (SQLite reports DB_ERROR_19).
	 *
	 * @param string $jti The JWT ID to mark as used
	 * @param int|null $token_id Optional token ID for reference
	 * @return bool|null True if marked (first use), false if already used or malformed, null if the store failed
	 */
	private function _markJtiAsUsed($jti, $token_id = null)
	{
		global $db;

		// Validate jti format (32 hex characters)
		if (empty($jti) || !preg_match('/^[a-f0-9]{32}$/i', $jti)) {
			dol_syslog("[SmartAuth] _markJtiAsUsed invalid jti format", LOG_ERR);
			return false;
		}

		// Atomic insert - will fail if jti already exists (PRIMARY KEY constraint)
		$sql = "INSERT INTO " . MAIN_DB_PREFIX . "smartauth_jti_used";
		$sql .= " (jti, used_at, token_id)";
		$sql .= " VALUES (";
		$sql .= "'" . $db->escape($jti) . "', ";
		$sql .= time() . ", ";
		$sql .= ($token_id ? (int) $token_id : "NULL") . ")";

		$resql = $db->query($sql);

		if (!$resql) {
			$insertError = $db->lasterror();
			$check = $db->query("SELECT jti FROM " . MAIN_DB_PREFIX . "smartauth_jti_used WHERE jti = '" . $db->escape($jti) . "'");
			if ($check && is_object($db->fetch_object($check))) {
				dol_syslog("[SmartAuth] _markJtiAsUsed REPLAY DETECTED for jti=" . substr($jti, 0, 8) . "...", LOG_WARNING);
				return false;
			}
			dol_syslog("[SmartAuth] _markJtiAsUsed cannot record jti=" . substr($jti, 0, 8) . "...: " . $insertError . ($check ? '' : ' / lookup: ' . $db->lasterror()), LOG_ERR);
			return null;
		}

		dol_syslog("[SmartAuth] _markJtiAsUsed success for jti=" . substr($jti, 0, 8) . "...");
		return true;
	}

	/**
	 * Cleanup old jti entries to prevent table bloat
	 * Should be called periodically (e.g., via cron or on each refresh)
	 *
	 * @param int $max_age_seconds Maximum age of jti entries to keep (default: 30 days)
	 * @return int Number of entries deleted
	 */
	private function _cleanupOldJti($max_age_seconds = 2592000)
	{
		global $db;

		$cutoff = time() - $max_age_seconds;

		$sql = "DELETE FROM " . MAIN_DB_PREFIX . "smartauth_jti_used";
		$sql .= " WHERE used_at < " . $cutoff;

		$resql = $db->query($sql);

		if ($resql) {
			$deleted = $db->affected_rows($resql);
			if ($deleted > 0) {
				dol_syslog("[SmartAuth] _cleanupOldJti deleted $deleted old entries");
			}
			return $deleted;
		}

		return 0;
	}



	/**
	 * search the rowid of a device thanks to its uuid
	 *
	 * @param   String  $uuid  string of unique id identifier for the device
	 *
	 * @return  int     <= 0 in error, > 0 : rowid on success
	 */
	public static function getDeviceIDFromUUID($uuid)
	{
		global $db, $conf;

		$cache_key = 'device-' . $uuid;
		if (!isset($conf->cache['smartmakers'][$cache_key])) {
			$sql = "SELECT rowid FROM " . MAIN_DB_PREFIX . "smartauth_devices";
			$sql .= " WHERE uuid = '" . $db->escape($uuid) . "'";

			$resql = $db->query($sql);
			$res = -1;
			if ($resql && $obj = $db->fetch_object($resql)) {
				$res = $obj->rowid;
			}
			$conf->cache['smartmakers'][$cache_key] = $res;
		}
		return $conf->cache['smartmakers'][$cache_key];
	}

	/**
	 * search the name of a device
	 *
	 * @return  int     <= 0 in error, > 0 : rowid on success
	 * @param int|null $id Device row id
	 * @param string|null $uuid Device UUID
	 * @param int|null $userId Owning user id
	 */
	public static function getDeviceName($id = null, $uuid = null, $userId = null)
	{
		global $db, $conf;

		$sql = "SELECT label FROM " . MAIN_DB_PREFIX . "smartauth_devices";
		if (null !== $id) {
			$sql .= " WHERE rowid='" . (int) $id . "'";
		} elseif (null !== $uuid) {
			$sql .= " WHERE uuid='" . $db->escape($uuid) . "'";
			// Scope to the user when known (todo l.12/l.19): a browser is a
			// single technical uuid, so two users on the SAME browser share it.
			// Without this filter, user B would inherit user A's device name
			// ("smartphone eric") at login -- a cross-user leak.
			if (null !== $userId) {
				$sql .= " AND fk_user_creat = " . (int) $userId;
			}
		} else {
			return '';
		}

		$resql = $db->query($sql);
		if ($resql && $obj = $db->fetch_object($resql)) {
			return $obj->label;
		}
		return '';
	}


	/**
	 * get all devices for a user, then user can choose his device or
	 * give a name to the new one
	 *
	 * @param   int  $user_id  dolibarr user the devices belong to
	 *
	 * @return  array          one entry per known device of that user
	 */
	private function _getAllDevicesForUser($user_id)
	{
		global $db;

		$current_uuid = InputSanitizer::sanitizeUUID($_SERVER['HTTP_X_DEVICEID'] ?? '') ?? '';

		$ret = [];
		$sql = "SELECT label, uuid FROM " . MAIN_DB_PREFIX . "smartauth_devices";
		// fk_user_creat is a MANDATORY scope (todo l.12/l.19): on a shared
		// browser two users carry the same technical uuid, so the current-device
		// branch below must stay INSIDE the user filter -- otherwise it leaks the
		// other user's named device. The OR only relaxes status/entity for the
		// current device, never the owner.
		$sql .= " WHERE fk_user_creat = " . (int) $user_id;
		$sql .= " AND label != ''";
		$sql .= " AND (";
		$sql .= " (status = 1 AND entity IN (" . getEntity('user') . "))";
		if ($current_uuid != "") {
			$sql .= " OR uuid = '" . $db->escape($current_uuid) . "'";
		}
		$sql .= " )";
		$sql .= " GROUP BY uuid,label";
		$resql = $db->query($sql);
		if ($resql) {
			while ($obj = $db->fetch_object($resql)) {
				// $ret[] = ['label' => $obj->label, 'uuid' => $obj->uuid];
				$ret[] = $obj;
			}
		}

		// Filtrage (todo l.12/l.19): on ne masque la popup que si l'UNIQUE
		// appareil nomme est l'appareil COURANT (deja nomme -> aucun choix a
		// proposer). Sans la verification de l'uuid, le cas "1er login navigateur
		// A -> nomme 'smartphone eric', re-login navigateur B sur le meme
		// telephone (uuid different)" vidait la liste et n'affichait jamais
		// 'smartphone eric' dans le picker. On garde donc l'appareil existant
		// quand l'appareil courant est nouveau, pour qu'il soit proposable.
		if (count($ret) == 1 && trim($ret[0]->label) != "" && (string) $ret[0]->uuid === (string) $current_uuid) {
			$ret = [];
		}

		SmartAuthLogger::debug('_getAllDevicesForUser returns ' . json_encode($ret));
		return $ret;
	}


	/**
	 * @param int $user_id Dolibarr user id
	 * @param string $device_uuid Device UUID, empty when unknown
	 */
	private function _createDeviceIdIfNeeded($user_id, $device_uuid = '')
	{
		global $db, $user, $conf;

		$deviceid = '';

		// Get device UUID from parameter or HTTP header
		if ($device_uuid == '') {
			$raw_uuid = $_SERVER['HTTP_X_DEVICEID'] ?? '';

			// Reject invalid JavaScript values explicitly
			$invalid_values = ['undefined', 'null', 'NaN', 'false', 'true', '0', ''];
			if (in_array($raw_uuid, $invalid_values, true)) {
				dol_syslog("[SmartAuth] invalid device UUID value: '$raw_uuid'", LOG_ERR);
				throw new Exception("SmartAuth: invalid device UUID. Please provide a valid UUID or SHA256 hash.");
			}

			// Sanitize and validate UUID format
			$device_uuid = InputSanitizer::sanitizeUUID($raw_uuid);
		} else {
			// Validate UUID passed as parameter
			$device_uuid = InputSanitizer::sanitizeUUID($device_uuid);
		}

		// Reject if UUID is invalid or empty after sanitization
		if (empty($device_uuid)) {
			dol_syslog("[SmartAuth] device UUID is missing or invalid format", LOG_ERR);
			throw new Exception("SmartAuth: X-DeviceId header is required and must be a valid UUID (RFC 4122) or SHA256 hash.");
		}

		if ($device_uuid != '') {
			$deviceid = self::getDeviceIDFromUUID($device_uuid);
		}

		if ($deviceid <= 0) {
			// Stamp the device with the active Dolibarr entity. Without this
			// the column took DEFAULT 1 and any login from entity != 1 ended
			// up cross-leaking through every "WHERE entity = X" filter
			// downstream (token issuance, label collapse, picker, etc.).
			$insertEntity = (int) ($conf->entity ?? 1);
			$sql = "INSERT INTO " . MAIN_DB_PREFIX . "smartauth_devices";
			$sql .= " (uuid, fk_user_creat, date_creation, status, entity)";
			$sql .= " VALUES ('" . substr($db->escape($device_uuid), 0, 64) . "', ";
			$sql .= (int) $user_id . ", ";
			$sql .= "'" . $db->idate(time()) . "', " . self::STATUS_DRAFT . ", ";
			$sql .= $insertEntity . ")";

			$resql = $db->query($sql);
			if (!$resql) {
				dol_syslog("[SmartAuth] Failed to create device: " . $db->lasterror(), LOG_ERR);
				throw new Exception("Failed to create device: " . $db->lasterror());
			}

			$rowid = $db->last_insert_id(MAIN_DB_PREFIX . "smartauth_devices");
			if ($rowid > 0) {
				// Invalidate cache for this UUID
				$cache_key = 'device-' . $device_uuid;
				$conf->cache['smartmakers'][$cache_key] = $rowid;
				return $rowid;
			}
		}

		return $deviceid;
	}




	/**
	 * Decode and validate a JWT token
	 *
	 * Decodes the JWT token, validates its signature and expiration,
	 * verifies it exists in the database with valid status, and updates
	 * usage statistics (last used date, IP address, EOL).
	 *
	 * @param string $token     The JWT token to decode (format: "rowid|jwt_token")
	 * @param string $checktype The expected token type to validate ('access' or 'refresh')
	 * @param bool   $allowEnded Accept a refresh token that left STATUS_VALID with its salt kept (refresh() only)
	 *
	 * @return object{
	 *     login: string,
	 *     token_id: int,
	 *     user_id: int,
	 *     entity: int,
	 *     token_type: string,
	 *     family_id: int,
	 *     device_id: int,
	 *     refresh_count: int,
	 *     exp: int,
	 *     jti?: string,
	 *     socid?: int,
	 *     sub?: string,
	 *     smartauth_spent_at?: int
	 * }|null Decoded token payload object with user info, or null on failure (calls json_reply on error)
	 *
	 * jti, socid and sub are optional: _generateToken() does not emit them. jti
	 * comes with the anti-replay claims, socid with the thirdparty tokens
	 * obapi issues, sub from the OAuth2 side. Every reader guards them.
	 * smartauth_spent_at is not a claim: with $allowEnded (refresh() only), it
	 * is set on a refresh token that left STATUS_VALID with its salt kept, to
	 * the time of its rotation (0 when it was revoked without being spent).
	 */
	private static function _decodeJWT($token, $checktype, $allowEnded = false)
	{
		global $db, $smartAuthAppID, $conf;

		$token = $token ?? '';
		if (empty($token)) {
			dol_syslog("[SmartAuth] access denied: empty/absent bearer token on protected route", LOG_WARNING);
			json_reply('Access denied (protected route)', 401);
		}

		// Parse token format: token_id|jwt
		// token_id|jwt: the separator must be there, after a non-empty id
		$separator = strpos($token, '|');
		if ($separator === false || $separator === 0) {
			dol_syslog("[SmartAuth] access denied token not found, missing | ", LOG_ERR);
			json_reply('Access denied (token not found)', 401);
		}

		$token_id = substr($token, 0, strpos($token, '|'));
		if (trim($token_id) == '') {
			dol_syslog("[SmartAuth] access denied token not found, missing token id", LOG_ERR);
			json_reply('Access denied (token not found)', 401);
		}
		if (!is_numeric($token_id)) {
			dol_syslog("[SmartAuth] Access denied, token not numeric", LOG_ERR);
			json_reply('Access denied (invalid token)', 401);
			//or ??? return [['error' => 'Invalid token ID'], 401];
		}

		$jwt = substr($token, strpos($token, '|') + 1);

		// Check cache first for performance
		$cache_key = 'token-' . $token_id;
		if (!isset($conf->cache['smartmakers'][$cache_key])) {
			// Load token data from database
			$sql = "SELECT rowid as token_id, salt, token_type, fk_authid, entity, date_eol, status, family_id, refresh_count";
			$sql .= " FROM " . MAIN_DB_PREFIX . "smartauth_auth";
			$sql .= " WHERE rowid = " . (int) $token_id;
			$sql .= " AND status = " . self::STATUS_VALID;

			SmartAuthLogger::debug("smartauth : get token data from db " . $sql);
			$resql = $db->query($sql);

			$token_data = ($resql && $db->num_rows($resql) > 0) ? $db->fetch_object($resql) : null;

			// A refresh token that left STATUS_VALID with its salt kept (spent
			// by its rotation, or replaced by a lost-response recovery) is
			// authenticated below like a valid one (signature, device,
			// expiry), for refresh() only: it tells a retry, a lost response
			// and a copy apart (_answerEndedRefreshToken()).
			if ($token_data === null && $checktype === SmartTokenConfig::TYPE_REFRESH && $allowEnded) {
				$token_data = self::_endedRefreshTokenRow((int) $token_id);
			}

			if ($token_data === null) {
				dol_syslog("[SmartAuth] token rejected: no VALID row for token_id=$token_id (unknown, cancelled or revoked)", LOG_WARNING);
				// REFRESH TOKEN REUSE. A pair that rotated left its old row in
				// STATUS_LOGOUT with salt='refresh_used'. Seeing it come back is
				// the textbook signal that a refresh token leaked: the rightful
				// device already spent it, so whoever presents it now holds a
				// copy. The jti check further down never got the chance to say
				// so -- this very query rejected the token first -- which left
				// the family untouched and the thief free to keep using the
				// pair they may have obtained in parallel.
				// Rotations no longer write that marker (_revokeToken() with no
				// reason): this covers the tokens rotated before.
				if ($checktype === SmartTokenConfig::TYPE_REFRESH) {
					self::_revokeFamilyOnRefreshReuse((int) $token_id);
				}
				json_reply('Invalid or revoked token', 401);
			}

			// Cache token data. Not an ended refresh token: only refresh()
			// accepts one, another caller of the same request must not find
			// it in the cache.
			if (!isset($token_data->spent_at)) {
				$conf->cache['smartmakers'][$cache_key] = $token_data;
			}
		} else {
			$token_data = $conf->cache['smartmakers'][$cache_key];
		}

		// Verify token type
		if ($token_data->token_type !== $checktype) {
			dol_syslog("[SmartAuth] token rejected: wrong token_type for token_id=$token_id (got '" . $token_data->token_type . "', expected '$checktype')", LOG_WARNING);
			json_reply(['error' => 'Invalid token type.'], 401);
		}

		// Verify token status (an ended refresh token is answered by refresh())
		if ($token_data->status != self::STATUS_VALID && !isset($token_data->spent_at)) {
			dol_syslog("[SmartAuth] token rejected: status != VALID for token_id=$token_id (status=" . $token_data->status . ")", LOG_WARNING);
			json_reply(['error' => 'Token revoked'], 401);
		}

		// Verify expiration
		SmartAuthLogger::debug("SmartAuth Refresh token check eol : db=" . $db->jdate($token_data->date_eol) . ", now=" . dol_now());
		if ($db->jdate($token_data->date_eol) < dol_now()) {
			dol_syslog("[SmartAuth] token rejected: expired token_id=$token_id (date_eol=" . $db->jdate($token_data->date_eol) . " < now=" . dol_now() . ")", LOG_WARNING);
			json_reply(['error' => 'Token expired. Please login again.'], 401);
		}

		// Verify JWT signature
		$salt2 = self::_getSalt2();
		$key = $token_data->salt . $salt2 . JwtKeyHelper::getKey();

		// Debug logging for signature verification. Keep it to a single concise
		// line on the happy path: salt2 is derived symmetrically (here and at
		// emission) from the X-DEVICEID header, so on a successful decode there
		// is nothing to compare. The previous "expected salt2 from UA=..." line
		// printed on EVERY request and read like a mismatch even when the token
		// validated fine -- pure noise that derailed diagnosis. The UA-vs-used
		// salt2 comparison only carries signal when the decode actually fails,
		// so it now lives in the SignatureInvalidException branch below.
		$httpDeviceId = $_SERVER['HTTP_X_DEVICEID'] ?? '';
		SmartAuthLogger::debug("smartauth : _decodeJWT DEBUG: token_id=$token_id, salt=" . substr($token_data->salt, 0, 8) . "..., salt2=$salt2, X-DEVICEID=" . ($httpDeviceId ?: '(empty)'));

		$decoded = null;
		try {
			$decoded = JWT::decode($jwt, new Key($key, 'HS256'));
		} catch (SignatureInvalidException $e) {
			// Signature mismatch: surface the salt2 actually used vs the one the
			// User-Agent would have produced, so a real X-DEVICEID/UA divergence
			// (token emitted with one salt2 source, verified with another) is
			// diagnosable. Logged here only, never on the happy path.
			$userAgent = $_SERVER['HTTP_USER_AGENT'] ?? 'unknown';
			dol_syslog("[SmartAuth] jwt signature error : reset token please (salt2 used: $salt2, salt2 from UA: " . substr(hash('sha256', $userAgent), 0, 16) . ", X-DEVICEID: " . ($httpDeviceId ?: '(empty)') . ")", LOG_ERR);
			json_reply('Invalid token signature, please login', 401);
		} catch (Exception $e) {
			dol_syslog("[SmartAuth] jwt error : " . $e->getMessage(), LOG_ERR);
			json_reply('Invalid token, please login', 401);
		}

		// RFC 7519 / RFC 8725 claim checks.
		// firebase/php-jwt validates 'exp', 'nbf' and 'iat' itself when those
		// claims are present, but it does NOT validate 'iss' or the header
		// 'typ' value. We add those checks here, plus a 30s clock-skew
		// tolerance for nbf/iat just in case the upstream lib was permissive.
		// Tokens issued before the H-14 fix will not carry these claims; we
		// remain backward-compatible by only enforcing the constraints when
		// the claim is present.
		if (is_object($decoded)) {
			$now = time();
			$skew = 30;

			$expectedIss = \SmartAuth\Api\OAuth2\OAuthConfig::getIssuer();
			if (isset($decoded->iss) && $decoded->iss !== $expectedIss) {
				dol_syslog("[SmartAuth] _decodeJWT iss mismatch: got " . substr((string) $decoded->iss, 0, 80), LOG_WARNING);
				json_reply('Invalid token issuer, please login', 401);
			}
			if (isset($decoded->nbf) && (int) $decoded->nbf > $now + $skew) {
				dol_syslog("[SmartAuth] _decodeJWT nbf in the future", LOG_WARNING);
				json_reply('Token not yet valid, please login', 401);
			}
			if (isset($decoded->iat) && (int) $decoded->iat > $now + $skew) {
				dol_syslog("[SmartAuth] _decodeJWT iat in the future", LOG_WARNING);
				json_reply('Token issued in the future, please login', 401);
			}

			// Verify header.typ (cheap parse of the unsigned middle is OK
			// here because the signature was already verified by JWT::decode).
			$parts = explode('.', $jwt);
			if (count($parts) === 3) {
				$header = json_decode(base64_decode(strtr($parts[0], '-_', '+/')), true);
				if (is_array($header) && isset($header['typ'])) {
					$typ = strtoupper((string) $header['typ']);
					if ($typ !== 'JWT') {
						dol_syslog("[SmartAuth] _decodeJWT unexpected typ: " . $header['typ'], LOG_WARNING);
						json_reply('Invalid token type, please login', 401);
					}
				}
			}

			$decoded->token_id = $token_id;
			// Never taken from the payload: only set here, for refresh(), on
			// an ended refresh token (see _answerEndedRefreshToken()).
			unset($decoded->smartauth_spent_at);
			if (isset($token_data->spent_at)) {
				$decoded->smartauth_spent_at = (int) $token_data->spent_at;
			}
		}
		return $decoded;
	}


	/**
	 * Generate tokens for an already authenticated Dolibarr user
	 *
	 * Use this when user is already logged in Dolibarr (session-based)
	 * and needs a JWT token for API calls (e.g., from embedded React apps)
	 *
	 * @param User $user Dolibarr User object (already authenticated)
	 * @param int $entity Entity ID
	 * @param string $device_label Optional device label (default: 'Dolibarr Web')
	 * @param string $device_uuid Optional device UUID. If not provided, uses User-Agent hash for consistency with _getSalt2 fallback
	 * @return array ['access_token' => string, 'refresh_token' => string, 'expires_in' => int, 'device_uuid' => string]
	 */
	public function generateTokenForAuthenticatedUser($user, $entity = 1, $device_label = 'Dolibarr Web', $device_uuid = '')
	{
		global $db;

		if (!is_object($user) || empty($user->id) || empty($user->login)) {
			throw new \Exception('Invalid user object');
		}

		// Generate device_uuid from User-Agent if not provided
		// IMPORTANT: Must match exactly the fallback behavior in _getSalt2()
		// which uses: substr(hash('sha256', $userAgent), 0, 16)
		// So we use the raw User-Agent hash (not prefixed) to ensure
		// token verification will produce the same salt2
		if (empty($device_uuid)) {
			$userAgent = $_SERVER['HTTP_USER_AGENT'] ?? 'unknown';
			$device_uuid = $userAgent; // Will be hashed by _getSalt2()
			SmartAuthLogger::debug("smartauth : generateTokenForAuthenticatedUser: using User-Agent as device_uuid: " . substr($userAgent, 0, 50) . "...");
			SmartAuthLogger::debug("smartauth : generateTokenForAuthenticatedUser: salt2 will be: " . substr(hash('sha256', $userAgent), 0, 16));
		}

		// Create token family
		$family_id = $this->_createTokenFamily($user->id);
		if ($family_id <= 0) {
			throw new \RuntimeException('Token family creation failed for user ' . (int) $user->id);
		}

		// SAME DEVICE IDENTITY AS /login. This path used to store
		// sha256($device_uuid) unconditionally while _createDeviceIdIfNeeded
		// stores the raw UUID, so one physical device ended up with TWO rows in
		// llx_smartauth_devices depending on how it signed in: it showed twice
		// in the device list, revoking it killed only half its sessions, and the
		// new-login alert fired on a device the user had already approved.
		//
		// The hash only ever existed to squeeze the User-Agent fallback into the
		// 64-char column, so it is now applied to that fallback alone.
		$isRealUuid = InputSanitizer::sanitizeUUID($device_uuid) !== null;
		$device_uuid_for_db = $isRealUuid ? $device_uuid : hash('sha256', $device_uuid);

		// Create/get device directly (bypass _createDeviceIdIfNeeded which requires HTTP_X_DEVICEID)
		$device_id = self::findDeviceIdForUuid($device_uuid);
		if ($device_id <= 0) {
			$sql = "INSERT INTO " . MAIN_DB_PREFIX . "smartauth_devices";
			$sql .= " (uuid, fk_user_creat, label, date_creation, status, entity)";
			$sql .= " VALUES ('" . $db->escape($device_uuid_for_db) . "', ";
			$sql .= (int) $user->id . ", ";
			$sql .= "'" . $db->escape($device_label) . "', ";
			$sql .= "'" . $db->idate(time()) . "', 1, " . (int) $entity . ")";

			$db->query($sql);
			$device_id = $db->last_insert_id(MAIN_DB_PREFIX . "smartauth_devices");
		}

		// Same single-session-per-app invariant as the regular /login path.
		// QR-pair issuance must not coexist with a previous JWT for the same
		// user/device/app -- otherwise scanning the QR twice leaves the older
		// JWT alive in the wild.
		$this->_revokePreviousFamiliesForDeviceApp((int) $user->id, (int) $device_id, (int) $entity);

		// Generate token pair with original device_uuid (will be hashed by _getSalt2)
		$tokens = $this->_generateTokenPair(
			'user',
			$user->id,
			$user->id,
			$user->login,
			$entity,
			$family_id,
			$device_id,
			$device_uuid
		);
		if ($tokens === null) {
			throw new \RuntimeException('Token generation failed for user ' . (int) $user->id);
		}

		// New-login alert. Same opt-in switch as the regular /login
		// path; covers QR-pair issuance and any other server-side
		// caller that bypasses the user-driven login flow.
		$this->_maybeNotifyNewLogin($user, $device_id);

		$logicalDeviceContext = $this->_resolveLogicalDeviceContext((int) $user->id, (int) $device_id, (int) $entity);
		if (!empty($logicalDeviceContext['linked_user_device_id'])) {
			$this->_touchUserDeviceLastseen((int) $logicalDeviceContext['linked_user_device_id']);
		}

		return [
			'access_token' => $tokens['access_token'],
			'refresh_token' => $tokens['refresh_token'],
			'expires_in' => SmartTokenConfig::ACCESS_TOKEN_LIFETIME,
			'device_uuid' => $device_uuid_for_db,
			'device_id' => (int) $device_id,
			'family_id' => (int) $family_id,
			'devices_choice' => $this->_getAllDevicesForUser($user->id),
			'needs_device_pick' => $logicalDeviceContext['needs_device_pick'],
			'existing_user_devices' => $logicalDeviceContext['existing_user_devices'],
		];
	}

	/**
	 * Resolve the logical-device context for a freshly-issued JWT.
	 *
	 * Inspects the technical smartauth_devices row to see whether it
	 * already points at a logical smartauth_user_devices parent. If it
	 * does, returns the parent id so the caller can update its
	 * date_lastseen. If it does not, returns the list of active logical
	 * devices the user already owns so the mobile can render a picker
	 * and call /account/user-devices/{id}/link or POST /account/user-devices.
	 *
	 * @return array{needs_device_pick: bool, existing_user_devices: array<int,array<string,mixed>>, linked_user_device_id: int}
	 */
	private function _resolveLogicalDeviceContext(int $userId, int $technicalDeviceId, int $entity): array
	{
		global $db;

		$linked = 0;
		if ($technicalDeviceId > 0) {
			$sql = "SELECT fk_user_device FROM " . MAIN_DB_PREFIX . "smartauth_devices";
			$sql .= " WHERE rowid = " . $technicalDeviceId;
			$resql = $db->query($sql);
			if ($resql) {
				$obj = $db->fetch_object($resql);
				if ($obj && $obj->fk_user_device !== null && $obj->fk_user_device !== '') {
					$linked = (int) $obj->fk_user_device;
				}
			}
		}

		if ($linked > 0) {
			return [
				'needs_device_pick' => false,
				'existing_user_devices' => [],
				'linked_user_device_id' => $linked,
			];
		}

		$repo = new SmartAuthUserDevice($db);
		$rows = $repo->listForUser($userId, $entity);

		$existing = [];
		foreach ($rows as $row) {
			$existing[] = [
				'id' => (int) $row['rowid'],
				'label' => (string) $row['label'],
				'icon' => (string) $row['icon'],
				'viewport_mode' => $row['viewport_mode'] ?? null,
				'date_creation' => $row['date_creation'],
				'date_lastseen' => $row['date_lastseen'],
				'session_count' => (int) ($row['session_count'] ?? 0),
			];
		}

		return [
			'needs_device_pick' => true,
			'existing_user_devices' => $existing,
			'linked_user_device_id' => 0,
		];
	}

	/**
	 * Bump date_lastseen on a logical user_device. Cheap UPDATE used at
	 * every login that targets a device already attached to a parent.
	 */
	private function _touchUserDeviceLastseen(int $userDeviceId): void
	{
		global $db;
		if ($userDeviceId <= 0) {
			return;
		}
		$repo = new SmartAuthUserDevice($db);
		$repo->touchLastseen($userDeviceId);
	}

	/**
	 * Replacement for _collapseDuplicateLabelDevices in the /device
	 * rename path: instead of revoking siblings that share the same
	 * label, attach this technical device to the matching logical
	 * user_device row (creating one if necessary). Other PWAs of the
	 * same physical device that were never tagged stay alive; once
	 * they hit /device themselves with the same label, they'll converge
	 * onto the same parent.
	 */
	private function _syncLogicalDeviceForRenamedTechnical(int $userId, int $technicalDeviceId, string $label, int $entity, ?string $viewportMode = null): void
	{
		global $db;
		$label = SmartAuthUserDevice::normaliseLabel($label);
		if ($userId <= 0 || $technicalDeviceId <= 0 || $label === '') {
			return;
		}

		// Caller is expected to have validated $viewportMode (the
		// controller raises 400 for explicit-but-invalid input); we
		// still pass through normaliseViewportMode here to defend
		// against a future caller that forgets to validate.
		$normalisedViewport = SmartAuthUserDevice::normaliseViewportMode($viewportMode);

		$repo = new SmartAuthUserDevice($db);
		$existing = $repo->findByLabel($userId, $label, $entity);
		if ($existing === null) {
			$rowid = $repo->create($userId, $label, SmartAuthUserDevice::ICON_PHONE, $entity, $normalisedViewport);
			if ($rowid <= 0) {
				dol_syslog("[SmartAuth] _syncLogicalDeviceForRenamedTechnical: create returned $rowid for user=$userId label='$label'", LOG_WARNING);
				return;
			}
			$userDeviceId = $rowid;
		} else {
			$userDeviceId = (int) $existing['rowid'];
			if ((int) $existing['status'] !== SmartAuthUserDevice::STATUS_ACTIVE) {
				dol_syslog("[SmartAuth] _syncLogicalDeviceForRenamedTechnical: existing user_device $userDeviceId is revoked, skipping link", LOG_WARNING);
				return;
			}
			// Only overwrite the existing viewport_mode when the caller
			// actually supplied a value; an empty / missing field on the
			// /device call must not clear a previously stored choice.
			if ($normalisedViewport !== null) {
				if (!$repo->setViewportMode($userDeviceId, $userId, $normalisedViewport, $entity)) {
					dol_syslog("[SmartAuth] _syncLogicalDeviceForRenamedTechnical: setViewportMode failed user_device=$userDeviceId mode='$normalisedViewport'", LOG_WARNING);
				}
			}
		}

		if (!$repo->linkTechnicalDevice($userDeviceId, $technicalDeviceId, $userId, $entity)) {
			dol_syslog("[SmartAuth] _syncLogicalDeviceForRenamedTechnical: link failed user_device=$userDeviceId tech=$technicalDeviceId", LOG_WARNING);
		}
	}

	/**
	 * Fire a "new login from unknown IP / device" alert email when the
	 * SMARTAUTH_NEW_LOGIN_NOTIFY constant is set. Errors are swallowed
	 * inside NewLoginNotifier::notifyIfNewLogin so they cannot abort
	 * the login.
	 *
	 * @param object $user
	 * @param int    $deviceId
	 * @return void
	 */
	private function _maybeNotifyNewLogin($user, $deviceId)
	{
		global $db;
		if (!getDolGlobalString('SMARTAUTH_NEW_LOGIN_NOTIFY')) {
			return;
		}
		try {
			dol_include_once('/smartauth/api/Account/NewLoginNotifier.php');
			$ip = self::get_client_ip();
			$notifier = new \SmartAuth\Api\Account\NewLoginNotifier($db);
			$notifier->notifyIfNewLogin($user, (string) $ip, (int) $deviceId);
		} catch (\Throwable $e) {
			dol_syslog('[SmartAuth] _maybeNotifyNewLogin failed: ' . $e->getMessage(), LOG_ERR);
		}
	}
}
