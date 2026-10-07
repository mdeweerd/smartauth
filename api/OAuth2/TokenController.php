<?php

/**
 * TokenController.php
 *
 * OAuth2 Token Endpoint for SmartAuth.
 * Implements RFC 6749 Section 4.1.3 (Token Request) and Section 6 (Refresh Token).
 *
 * Supported grant types:
 * - authorization_code: Exchange code for tokens (with PKCE validation)
 * - refresh_token: Refresh access token (with token rotation)
 *
 * Client authentication methods:
 * - client_secret_basic: HTTP Basic auth with client_id:client_secret
 * - client_secret_post: client_id and client_secret in request body
 * - none: Public clients (PKCE required)
 *
 * Request: Content-Type: application/x-www-form-urlencoded
 * Response: Content-Type: application/json
 *
 * Copyright (c) 2025 Eric Seigne <eric.seigne@cap-rel.fr>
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

namespace SmartAuth\Api\OAuth2;

dol_include_once('/smartauth/class/smartauthoauthclient.class.php');
dol_include_once('/smartauth/class/smartauthoauthcode.class.php');
dol_include_once('/smartauth/class/smartauthoauthtoken.class.php');
dol_include_once('/smartauth/api/OAuth2/TokenSubject.php');
dol_include_once('/smartauth/api/OAuth2/ResponseTrait.php');
dol_include_once('/smartauth/api/OAuth2/ResponseException.php');

class TokenController
{
    use ResponseTrait;
    /**
     * Database connection
     * @var \DoliDB
     */
    private $db;

    /**
     * Token service
     * @var TokenService
     */
    private $tokenService;

    /**
     * Authenticated client
     * @var \SmartAuthOAuthClient|null
     */
    private $client = null;

    /**
     * Constructor
     *
     * @param \DoliDB $db Database connection
     */
    public function __construct($db)
    {
        $this->db = $db;
        $this->tokenService = new TokenService($db);
    }

    /**
     * Handle token request
     *
     * @return void
     */
    public function handleToken(): void
    {
        // Must be POST
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            $this->sendError('invalid_request', 'Method must be POST', 405);
            return;
        }

        // Must be form-urlencoded
        $contentType = $_SERVER['CONTENT_TYPE'] ?? '';
        if (strpos($contentType, 'application/x-www-form-urlencoded') === false) {
            $this->sendError('invalid_request', 'Content-Type must be application/x-www-form-urlencoded', 400);
            return;
        }

        // Parse request body
        $params = $this->parseRequestBody();

        // Get grant type
        $grantType = trim($params['grant_type'] ?? '');
        if (empty($grantType)) {
            $this->sendError('invalid_request', 'Missing required parameter: grant_type', 400);
            return;
        }

        // Rate limiting on /oauth/token, in TWO buckets, and the order matters.
        //
        // The bucket used to be keyed on the client_id read from the request
        // body, filled BEFORE authentication. But a client_id is public - it
        // appears in every /oauth/authorize URL. Thirty anonymous POSTs
        // carrying a victim's client_id, with no secret at all, therefore put
        // that client's SSO out of service for the whole window, and repeating
        // it kept the outage going. Denial of service with zero credential.
        //
        // So: an unauthenticated caller may only ever fill ITS OWN IP bucket.
        // The client_id bucket is checked and filled once the client has
        // actually proven who it is, which is what makes it attributable.
        $rateLimiter = class_exists('\\SmartAuth\\Api\\RateLimiter')
            ? new \SmartAuth\Api\RateLimiter($this->db)
            : null;
        $window = getDolGlobalInt('SMARTAUTH_OAUTH_TOKEN_RATELIMIT_WINDOW', 300);

        if ($rateLimiter !== null) {
            $clientIp = \SmartAuth\Api\RouteController::get_client_ip();
            $ipLimit = $rateLimiter->checkLimit(
                $clientIp,
                'oauth_token_ip',
                getDolGlobalInt('SMARTAUTH_OAUTH_TOKEN_RATELIMIT_IP_MAX', 60),
                $window
            );
            if (empty($ipLimit['allowed'])) {
                dol_syslog('[SmartAuth] TokenController: /oauth/token IP rate-limit hit for ' . \SmartAuth\Api\RateLimiter::maskIdentifier($clientIp), LOG_WARNING);
                $this->sendError('temporarily_unavailable', 'Too many requests', 429);
                return;
            }
            // Recorded before authentication on purpose: this is the bucket
            // that bounds secret-guessing, and it can only hurt the caller.
            $rateLimiter->recordAttempt($clientIp, 'oauth_token_ip');
        }

        // Authenticate client
        $this->client = $this->authenticateClient($params);
        if ($this->client === null) {
            $this->sendError('invalid_client', 'Client authentication failed', 401);
            return;
        }

        // Now that the client is authenticated, its own bucket is safe to use:
        // only someone holding the secret can fill it.
        if ($rateLimiter !== null) {
            $clientKey = (string) $this->client->client_id;
            $clientLimit = $rateLimiter->checkLimit(
                $clientKey,
                'oauth_token',
                getDolGlobalInt('SMARTAUTH_OAUTH_TOKEN_RATELIMIT_MAX', 30),
                $window
            );
            if (empty($clientLimit['allowed'])) {
                dol_syslog('[SmartAuth] TokenController: /oauth/token rate-limit hit for client ' . \SmartAuth\Api\RateLimiter::maskIdentifier($clientKey), LOG_WARNING);
                $this->sendError('temporarily_unavailable', 'Too many requests', 429);
                return;
            }
            $rateLimiter->recordAttempt($clientKey, 'oauth_token');
        }

        // Check client is enabled
        if (!$this->client->isEnabled()) {
            $this->sendError('invalid_client', 'Client is disabled', 401);
            return;
        }

        // Check grant type is allowed for this client
        if (!$this->client->isGrantAllowed($grantType)) {
            $this->sendError('unauthorized_client', 'Grant type not allowed for this client', 400);
            return;
        }

        // Route to grant handler
        switch ($grantType) {
            case 'authorization_code':
                $this->handleAuthorizationCode($params);
                break;

            case 'refresh_token':
                $this->handleRefreshToken($params);
                break;

            case 'client_credentials':
                $this->handleClientCredentials($params);
                break;

            default:
                $this->sendError('unsupported_grant_type', 'Grant type not supported: ' . $grantType, 400);
                break;
        }
    }

    /**
     * Revoke every token issued to the code's subject for this client, per
     * RFC 6749 4.1.2 reuse handling. Subject-aware: an external subject
     * (account/member) carries fk_user = 0, so a fk_user-keyed revocation
     * would wrongly hit every external token of the client - route by type.
     *
     * @param \SmartAuthOAuthCode $authCode The reused authorization code
     * @return void
     */
    private function revokeReusedCodeTokens(\SmartAuthOAuthCode $authCode): void
    {
        if ($authCode->subject_type === 'account') {
            $revokeSubjectId = (int) $authCode->fk_societe_account;
        } elseif ($authCode->subject_type === 'member') {
            $revokeSubjectId = (int) $authCode->fk_adherent;
        } else {
            $revokeSubjectId = (int) $authCode->fk_user;
        }
        \SmartAuthOAuthToken::revokeAllForSubjectAndClient(
            $this->db,
            $authCode->subject_type,
            $revokeSubjectId,
            $authCode->fk_client
        );
    }

    /**
     * Handle authorization_code grant
     *
     * @param array $params Request parameters
     * @return void
     */
    private function handleAuthorizationCode(array $params): void
    {
        // Required parameters
        $code = trim($params['code'] ?? '');
        $redirectUri = trim($params['redirect_uri'] ?? '');
        $codeVerifier = $params['code_verifier'] ?? null;

        if (empty($code)) {
            $this->sendError('invalid_request', 'Missing required parameter: code', 400);
            return;
        }

        if (empty($redirectUri)) {
            $this->sendError('invalid_request', 'Missing required parameter: redirect_uri', 400);
            return;
        }

        // Fetch authorization code
        $authCode = new \SmartAuthOAuthCode($this->db);
        $result = $authCode->fetchByCode($code);

        if ($result <= 0) {
            dol_syslog('[SmartAuth] TokenController: Authorization code not found', LOG_WARNING);
            $this->sendError('invalid_grant', 'Invalid or expired authorization code', 400);
            return;
        }

        // Verify code belongs to this client
        if ($authCode->fk_client !== $this->client->id) {
            dol_syslog('[SmartAuth] TokenController: Code client mismatch', LOG_WARNING);
            $this->sendError('invalid_grant', 'Authorization code was not issued to this client', 400);
            return;
        }

        // Check code is not expired
        if ($authCode->isExpired()) {
            dol_syslog('[SmartAuth] TokenController: Authorization code expired', LOG_INFO);
            $this->sendError('invalid_grant', 'Authorization code has expired', 400);
            return;
        }

        // Check code has not been used (one-time use). Fast path for the
        // common sequential-replay case; the authoritative single-use gate is
        // the atomic markAsUsed() below, which also catches concurrent races.
        if ($authCode->isUsed()) {
            dol_syslog('[SmartAuth] TokenController: Authorization code already used', LOG_WARNING);
            $this->revokeReusedCodeTokens($authCode);
            $this->sendError('invalid_grant', 'Authorization code has already been used', 400);
            return;
        }

        // Verify redirect_uri matches exactly
        if ($authCode->redirect_uri !== $redirectUri) {
            dol_syslog('[SmartAuth] TokenController: Redirect URI mismatch', LOG_WARNING);
            // Burn the code - any failed exchange consumes it (M-13)
            $authCode->markAsUsed();
            $this->sendError('invalid_grant', 'Redirect URI does not match', 400);
            return;
        }

        // Validate PKCE if code was issued with a challenge.
        // The stored method must be S256: AuthorizationController only
        // accepts S256 since the CR-3 fix, and a missing method here means
        // the auth code was created before the fix - reject as invalid_grant
        // rather than silently falling back to plain.
        // If any of these checks fail, mark the code as used so the
        // attacker cannot retry with a different verifier
        //.
        if (!empty($authCode->code_challenge)) {
            if (empty($codeVerifier)) {
                dol_syslog('[SmartAuth] TokenController: Missing code_verifier', LOG_WARNING);
                $authCode->markAsUsed();
                $this->sendError('invalid_grant', 'Missing required parameter: code_verifier', 400);
                return;
            }

            $storedMethod = $authCode->code_challenge_method ?? '';
            if (!PKCEHelper::isValidMethod($storedMethod)) {
                dol_syslog('[SmartAuth] TokenController: stored PKCE method is not S256: ' . ($storedMethod ?: '(missing)'), LOG_WARNING);
                $authCode->markAsUsed();
                $this->sendError('invalid_grant', 'Unsupported code_challenge_method on the authorization code', 400);
                return;
            }

            if (!PKCEHelper::validate($codeVerifier, $authCode->code_challenge, $storedMethod)) {
                dol_syslog('[SmartAuth] TokenController: PKCE verification failed', LOG_WARNING);
                $authCode->markAsUsed();
                $this->sendError('invalid_grant', 'Code verifier does not match', 400);
                return;
            }
        }

        // Get scopes from authorization code (before pre_token hook so external modules can inspect them)
        $scopes = $authCode->getScopesArray();

        // Rebuild the authenticated subject (account or user) from the code.
        $subject = TokenSubject::fromRecord(
            $this->db,
            $authCode->subject_type,
            (int) $authCode->fk_user,
            $authCode->fk_societe_account !== null ? (int) $authCode->fk_societe_account : null,
            $authCode->fk_adherent !== null ? (int) $authCode->fk_adherent : null
        );

        // Same re-validation as the refresh grant: an account can be disabled
        // between the authorize step and the exchange, and the code alone says
        // nothing about that. Cheap here, and it keeps the two token-issuing
        // paths under one rule.
        if (!$subject->isActive($this->db)) {
            dol_syslog(
                '[SmartAuth] TokenController: code exchange refused, subject ' . $subject->toSub()
                . ' is no longer active',
                LOG_WARNING
            );
            $this->sendError('invalid_grant', 'Subject is no longer active', 400);
            return;
        }

        // Pre-token hook: external modules may re-evaluate access right
        // and inject extra claims (PERFS.md §3.3).
        $hookResult = $this->runPreTokenHook($subject, $scopes, 'authorization_code');
        if (!$hookResult['allowed']) {
            return;
        }

        // Atomically consume the code (single-use), only after hook approval so
        // a blocked grant does not burn the code. A return <= 0 means another
        // concurrent request already claimed it: treat as reuse (RFC 6749
        // 4.1.2), revoke the issued tokens and refuse rather than double-spend.
        if ($authCode->markAsUsed() <= 0) {
            dol_syslog('[SmartAuth] TokenController: Authorization code consumed concurrently - double-spend prevented', LOG_WARNING);
            $this->revokeReusedCodeTokens($authCode);
            $this->sendError('invalid_grant', 'Authorization code has already been used', 400);
            return;
        }

        // Generate tokens
        $tokens = $this->generateTokens($subject, $scopes, $authCode->nonce, $hookResult['extra_claims']);

        // Send response
        $this->sendTokenResponse($tokens, $scopes);
    }

    /**
     * Handle refresh_token grant
     *
     * @param array $params Request parameters
     * @return void
     */
    private function handleRefreshToken(array $params): void
    {
        // Required parameters
        $refreshToken = trim($params['refresh_token'] ?? '');

        if (empty($refreshToken)) {
            $this->sendError('invalid_request', 'Missing required parameter: refresh_token', 400);
            return;
        }

        // Validate refresh token
        $tokenRecord = $this->tokenService->validateRefreshToken($refreshToken);
        if ($tokenRecord === null) {
            $this->sendError('invalid_grant', 'Invalid or expired refresh token', 400);
            return;
        }

        // Verify token belongs to this client
        if ($tokenRecord->fk_client !== $this->client->id) {
            dol_syslog('[SmartAuth] TokenController: Refresh token client mismatch', LOG_WARNING);
            $this->sendError('invalid_grant', 'Refresh token was not issued to this client', 400);
            return;
        }

        // Get original scopes, INTERSECTED with what the client is still
        // allowed to ask for. A refresh token carries the scopes granted when it
        // was minted; taking them at face value meant an administrator removing
        // a scope from the client had no effect until every live refresh token
        // expired -- which, with rotation, is never. The grant can only ever
        // shrink here, so a client that legitimately gained scopes still has to
        // go through a new authorization to use them.
        $grantedScopes = $tokenRecord->getScopesArray();
        $allowedScopes = $this->client->getAllowedScopesArray();
        $originalScopes = array_values(array_intersect($grantedScopes, $allowedScopes));

        $droppedScopes = array_values(array_diff($grantedScopes, $allowedScopes));
        if (!empty($droppedScopes)) {
            dol_syslog(
                '[SmartAuth] TokenController: refresh dropped scope(s) no longer allowed for client '
                . $this->client->client_id . ': ' . implode(' ', $droppedScopes),
                LOG_WARNING
            );
        }

        if (empty($originalScopes)) {
            dol_syslog(
                '[SmartAuth] TokenController: refresh refused, no granted scope survives the client allow-list ('
                . $this->client->client_id . ')',
                LOG_WARNING
            );
            $this->sendError('invalid_scope', 'No granted scope is still allowed for this client', 400);
            return;
        }

        // Optional: check for scope reduction
        $requestedScope = trim($params['scope'] ?? '');
        if (!empty($requestedScope)) {
            $requestedScopes = ScopeManager::parseScopes($requestedScope);
            // New scopes must be subset of original scopes
            foreach ($requestedScopes as $scope) {
                if (!in_array($scope, $originalScopes, true)) {
                    $this->sendError('invalid_scope', 'Requested scope exceeds original grant', 400);
                    return;
                }
            }
            $scopes = $requestedScopes;
        } else {
            $scopes = $originalScopes;
        }

        // Rebuild the subject from the stored refresh token.
        $subject = TokenSubject::fromRecord(
            $this->db,
            $tokenRecord->subject_type,
            (int) $tokenRecord->fk_user,
            $tokenRecord->fk_societe_account !== null ? (int) $tokenRecord->fk_societe_account : null,
            $tokenRecord->fk_adherent !== null ? (int) $tokenRecord->fk_adherent : null
        );
        $legacyUserId = $subject->isUser() ? $subject->getId() : 0;

        // RE-VALIDATE THE SUBJECT before renewing anything. The refresh token
        // proves what was true at issuance; it says nothing about the account
        // today. Without this, disabling an account (llx_user.statut,
        // societe_account.status, adherent.statut) left every OAuth2 session
        // alive and self-renewing for as long as the client kept refreshing.
        if (!$subject->isActive($this->db)) {
            dol_syslog(
                '[SmartAuth] TokenController: refresh refused, subject ' . $subject->toSub()
                . ' is no longer active - revoking its tokens for client ' . $this->client->client_id,
                LOG_WARNING
            );
            // Revoke this subject's tokens on this client: leaving the refresh
            // token usable would just replay the same refusal at every attempt
            // while the access token already out there keeps working until it
            // expires. Subject-aware on purpose (an external subject carries
            // fk_user = 0, so a fk_user-keyed revocation would hit every
            // external subject of the client).
            \SmartAuthOAuthToken::revokeAllForSubjectAndClient(
                $this->db,
                $subject->getType(),
                $subject->getId(),
                $this->client->id
            );
            $this->sendError('invalid_grant', 'Subject is no longer active', 400);
            return;
        }

        // Pre-token hook: external modules may re-evaluate access right
        // (e.g. contract closed since last refresh) and inject extra claims.
        $hookResult = $this->runPreTokenHook($subject, $scopes, 'refresh_token');
        if (!$hookResult['allowed']) {
            return;
        }

        // Rotate refresh token (revoke old, create new)
        try {
            $newRefreshToken = $this->tokenService->rotateRefreshToken($tokenRecord, $scopes);
        } catch (RefreshTokenReuseException $e) {
            dol_syslog('[SmartAuth] TokenController: refresh token #' . (int) $tokenRecord->id . ' already rotated by a concurrent request', LOG_WARNING);
            $this->sendError('invalid_grant', 'Refresh token already used', 400);
            return;
        }

        // Generate new access token
        $accessToken = $this->tokenService->createAccessToken(
            $legacyUserId,
            $this->client->client_id,
            $scopes,
            $this->client->access_token_lifetime,
            $hookResult['extra_claims'],
            $subject
        );

        // Store access token for revocation tracking
        $this->tokenService->storeAccessToken(
            $accessToken['jti'],
            $this->client->id,
            $legacyUserId,
            $scopes,
            $accessToken['expires_at'],
            $newRefreshToken['token_id'],
            $subject
        );

        // Build response
        $response = [
            'access_token' => $accessToken['token'],
            'token_type' => 'Bearer',
            'expires_in' => $accessToken['expires_in'],
            'refresh_token' => $newRefreshToken['token'],
            'scope' => implode(' ', $scopes),
        ];

        // Generate new ID token if openid scope
        if (in_array('openid', $scopes, true)) {
            // Use original auth_time (we don't re-authenticate on refresh)
            $authTime = is_numeric($tokenRecord->datec) ? (int)$tokenRecord->datec : strtotime($tokenRecord->datec);
            $response['id_token'] = $this->tokenService->createIdToken(
                $legacyUserId,
                $this->client->client_id,
                $scopes,
                null, // No nonce on refresh
                $authTime,
                $accessToken['token'],
                $subject
            );
        }

        dol_syslog('[SmartAuth] TokenController: Tokens refreshed for subject ' . $subject->toSub(), LOG_INFO);

        $this->sendJsonResponse($response);
    }

    /**
     * Handle client_credentials grant (RFC 6749 Section 4.4)
     *
     * Machine-to-machine authentication. No user interaction.
     * Client authenticates with client_id + client_secret.
     * Returns access token only (no refresh token, no ID token).
     *
     * @param array $params Request parameters
     * @return void
     */
    private function handleClientCredentials(array $params): void
    {
        // Client must be confidential (has a secret)
        if (!$this->client->isConfidential()) {
            $this->sendError('unauthorized_client', 'Public clients cannot use client_credentials grant', 400);
            return;
        }

        // Parse requested scopes (optional)
        $requestedScope = trim($params['scope'] ?? '');
        $clientAllowedScopes = $this->client->getAllowedScopesArray();

        if (!empty($requestedScope)) {
            $scopes = ScopeManager::parseScopes($requestedScope);

            // All requested scopes must be in the client's allowed scopes
            if (!ScopeManager::areAllScopesAllowed($scopes, $clientAllowedScopes)) {
                $disallowed = ScopeManager::getDisallowedScopes($scopes, $clientAllowedScopes);
                $this->sendError('invalid_scope', 'Scope not allowed: ' . implode(' ', $disallowed), 400);
                return;
            }
        } else {
            // No scope requested: use all client allowed scopes
            $scopes = $clientAllowedScopes;
        }

        // Resolve service user
        $serviceUserId = $this->resolveServiceUser();
        if ($serviceUserId === null) {
            $this->sendError('server_error', 'No service user configured for this client', 500);
            return;
        }

        // Verify the service user actually exists and is active before
        // minting tokens for it. A disabled or
        // deleted service user must not yield a working access token.
        require_once DOL_DOCUMENT_ROOT . '/user/class/user.class.php';
        $serviceUser = new \User($this->db);
        $fetchResult = $serviceUser->fetch($serviceUserId);
        if ($fetchResult <= 0 || empty($serviceUser->id)) {
            dol_syslog('[SmartAuth] TokenController: client_credentials service user not found (id=' . $serviceUserId . ')', LOG_WARNING);
            $this->sendError('server_error', 'Service user not available', 500);
            return;
        }
        if ((int) $serviceUser->statut !== 1) {
            dol_syslog('[SmartAuth] TokenController: client_credentials service user disabled (id=' . $serviceUserId . ', statut=' . $serviceUser->statut . ')', LOG_WARNING);
            $this->sendError('server_error', 'Service user disabled', 500);
            return;
        }

        // The service user is the token subject (a user subject); carry its
        // societe so capsso can gate it (or skip, per spec).
        $subject = TokenSubject::user($serviceUserId, (int) $serviceUser->socid);

        // Pre-token hook: external modules may block client_credentials too
        // (gating may opt out per spec) and inject extra claims.
        $hookResult = $this->runPreTokenHook($subject, $scopes, 'client_credentials');
        if (!$hookResult['allowed']) {
            return;
        }

        // Create access token. grant_type is a SmartAuth-controlled claim
        // (HookHelper strips it from extra_claims), so the merge below cannot
        // collide with hook-contributed claims.
        $extraClaims = array_merge($hookResult['extra_claims'], ['grant_type' => 'client_credentials']);
        $accessToken = $this->tokenService->createAccessToken(
            $serviceUserId,
            $this->client->client_id,
            $scopes,
            $this->client->access_token_lifetime,
            $extraClaims,
            $subject
        );

        // Store access token for revocation tracking (no parent refresh token)
        $this->tokenService->storeAccessToken(
            $accessToken['jti'],
            $this->client->id,
            $serviceUserId,
            $scopes,
            $accessToken['expires_at'],
            null,
            $subject
        );

        // Build response: no refresh_token, no id_token (RFC 6749 Section 4.4.3)
        $response = [
            'access_token' => $accessToken['token'],
            'token_type' => 'Bearer',
            'expires_in' => $accessToken['expires_in'],
            'scope' => implode(' ', $scopes),
        ];

        dol_syslog('[SmartAuth] TokenController: Client credentials token issued for client ' . $this->client->client_id . ' (service user ' . $serviceUserId . ')', LOG_INFO);

        $this->sendJsonResponse($response);
    }

    /**
     * Resolve the service user for client_credentials grant.
     *
     * The M2M identity MUST be an explicit, dedicated fk_service_user on the
     * client. We deliberately do NOT fall back to SMARTAUTH_DEFAULT_USER:
     * that constant doubles as the audit author for external subjects and is
     * commonly rowid 1 (admin), so using it as the M2M identity would let any
     * client_credentials client without a configured service user mint tokens
     * under a privileged identity (privilege conflation, todo-security.md #4).
     *
     * @return int|null Service user ID, or null when none is explicitly set
     */
    private function resolveServiceUser(): ?int
    {
        if (!empty($this->client->fk_service_user)) {
            return (int) $this->client->fk_service_user;
        }

        return null;
    }

    /**
     * Authenticate client from request
     *
     * Supports:
     * - HTTP Basic authentication (client_secret_basic)
     * - POST body parameters (client_secret_post)
     * - No authentication for public clients (none)
     *
     * @param array $params Request parameters
     * @return \SmartAuthOAuthClient|null Authenticated client or null
     */
    private function authenticateClient(array $params): ?\SmartAuthOAuthClient
    {
        $credentials = $this->getClientCredentials($params);
        $clientId = $credentials['client_id'];
        $clientSecret = $credentials['client_secret'];

        if (empty($clientId)) {
            dol_syslog('[SmartAuth] TokenController: Missing client_id', LOG_DEBUG);
            return null;
        }

        // Fetch client
        $client = new \SmartAuthOAuthClient($this->db);
        $result = $client->fetch(0, null, $clientId);

        if ($result <= 0) {
            dol_syslog('[SmartAuth] TokenController: Client not found: ' . $clientId, LOG_WARNING);
            return null;
        }

        // Verify secret for confidential clients
        if ($client->isConfidential()) {
            if (empty($clientSecret)) {
                dol_syslog('[SmartAuth] TokenController: Missing client_secret for confidential client', LOG_WARNING);
                return null;
            }

            if (!$client->verifySecret($clientSecret)) {
                dol_syslog('[SmartAuth] TokenController: Invalid client_secret', LOG_WARNING);
                return null;
            }
        }

        return $client;
    }

    /**
     * Extract client credentials from request
     *
     * @param array $params POST parameters
     * @return array ['client_id' => string, 'client_secret' => string|null]
     */
    private function getClientCredentials(array $params): array
    {
        $clientId = null;
        $clientSecret = null;

        // Try HTTP Basic Auth first
        if (!empty($_SERVER['PHP_AUTH_USER'])) {
            $clientId = $_SERVER['PHP_AUTH_USER'];
            $clientSecret = $_SERVER['PHP_AUTH_PW'] ?? null;
        } elseif (!empty($_SERVER['HTTP_AUTHORIZATION'])) {
            $auth = $_SERVER['HTTP_AUTHORIZATION'];
            if (strpos($auth, 'Basic ') === 0) {
                $decoded = base64_decode(substr($auth, 6));
                if ($decoded !== false) {
                    $parts = explode(':', $decoded, 2);
                    $clientId = urldecode($parts[0]);
                    $clientSecret = isset($parts[1]) ? urldecode($parts[1]) : null;
                }
            }
        }

        // Fall back to POST body
        if (empty($clientId)) {
            $clientId = $params['client_id'] ?? null;
            $clientSecret = $params['client_secret'] ?? null;
        }

        return [
            'client_id' => $clientId,
            'client_secret' => $clientSecret,
        ];
    }

    /**
     * Generate all tokens for a successful authorization
     *
     * @param TokenSubject $subject Authenticated subject (account or user)
     * @param array $scopes Granted scopes
     * @param string|null $nonce OIDC nonce
     * @param array $extraClaims Sanitized extra claims contributed by
     *                           the pre_token hook (PERFS.md §3.3)
     * @return array Token data
     */
    private function generateTokens(TokenSubject $subject, array $scopes, ?string $nonce, array $extraClaims = []): array
    {
        $legacyUserId = $subject->isUser() ? $subject->getId() : 0;

        // Generate access token
        $accessToken = $this->tokenService->createAccessToken(
            $legacyUserId,
            $this->client->client_id,
            $scopes,
            $this->client->access_token_lifetime,
            $extraClaims,
            $subject
        );

        $tokens = [
            'access_token' => $accessToken['token'],
            'jti' => $accessToken['jti'],
            'expires_in' => $accessToken['expires_in'],
            'expires_at' => $accessToken['expires_at'],
        ];

        // Generate refresh token if offline_access scope
        if (ScopeManager::requiresOfflineAccess($scopes)) {
            $refreshToken = $this->tokenService->createRefreshToken(
                $legacyUserId,
                $this->client->id,
                $scopes,
                $this->client->refresh_token_lifetime,
                null,
                $subject
            );
            $tokens['refresh_token'] = $refreshToken['token'];
            $tokens['refresh_token_id'] = $refreshToken['token_id'];
        }

        // Store access token record for revocation tracking
        $this->tokenService->storeAccessToken(
            $accessToken['jti'],
            $this->client->id,
            $legacyUserId,
            $scopes,
            $accessToken['expires_at'],
            $tokens['refresh_token_id'] ?? null,
            $subject
        );

        // Generate ID token if openid scope
        if (ScopeManager::requiresOpenId($scopes)) {
            $authTime = time();
            $tokens['id_token'] = $this->tokenService->createIdToken(
                $legacyUserId,
                $this->client->client_id,
                $scopes,
                $nonce,
                $authTime,
                $accessToken['token'],
                $subject
            );
        }

        return $tokens;
    }

    /**
     * Send successful token response
     *
     * @param array $tokens Generated tokens
     * @param array $scopes Granted scopes
     * @return void
     */
    private function sendTokenResponse(array $tokens, array $scopes): void
    {
        $response = [
            'access_token' => $tokens['access_token'],
            'token_type' => 'Bearer',
            'expires_in' => $tokens['expires_in'],
        ];

        if (!empty($tokens['refresh_token'])) {
            $response['refresh_token'] = $tokens['refresh_token'];
        }

        $response['scope'] = implode(' ', $scopes);

        if (!empty($tokens['id_token'])) {
            $response['id_token'] = $tokens['id_token'];
        }

        dol_syslog('[SmartAuth] TokenController: Tokens generated successfully', LOG_INFO);

        $this->sendJsonResponse($response);
    }

    /**
     * Invoke smartmaker_oauth_pre_token hook.
     *
     * If a module blocks the request, sends the OAuth2 error response
     * directly and returns false so the caller can stop processing.
     *
     * @param TokenSubject $subject  Authenticated subject (account or user)
     * @param array  $scopes    Scopes that will be granted
     * @param string $grantType Grant type label ('authorization_code', 'refresh_token', 'client_credentials')
     * @return array{allowed:bool, extra_claims:array} 'allowed' is false when the
     *         flow must stop (the error response has already been sent). When
     *         'allowed' is true, 'extra_claims' carries the sanitized claims
     *         the hook injected for inclusion in the access token JWT.
     */
    private function runPreTokenHook(TokenSubject $subject, array $scopes, string $grantType): array
    {
        $result = HookHelper::runBlockingHook(
            'smartmaker_oauth_pre_token',
            [
                'user_id' => $subject->isUser() ? $subject->getId() : 0,
                'subject_type' => $subject->getType(),
                'fk_societe_account' => $subject->isAccount() ? $subject->getId() : 0,
                'fk_adherent' => $subject->isMember() ? $subject->getId() : 0,
                'fk_soc' => $subject->getFkSoc(),
                'client_id' => $this->client->client_id,
                'client_pk' => $this->client->id,
                'scopes' => $scopes,
                'grant_type' => $grantType,
            ],
            $this->client
        );

        if ($result['internal_error']) {
            $this->sendError('server_error', 'Internal error during token authorization', 500);
            return ['allowed' => false, 'extra_claims' => []];
        }

        if ($result['blocked']) {
            $error = $result['error'] ?: 'invalid_grant';
            $description = $result['error_description'] ?: 'Access denied for this grant';
            $this->sendError($error, $description, 400);
            return ['allowed' => false, 'extra_claims' => []];
        }

        return ['allowed' => true, 'extra_claims' => $result['extra_claims']];
    }

    /**
     * Parse form-urlencoded request body
     *
     * @return array Parsed parameters
     */
    private function parseRequestBody(): array
    {
        $input = file_get_contents('php://input');
        if (empty($input)) {
            return $_POST;
        }

        $params = [];
        parse_str($input, $params);

        return array_merge($_POST, $params);
    }
}
