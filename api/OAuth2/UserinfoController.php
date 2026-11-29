<?php

/**
 * UserinfoController.php
 *
 * OAuth2/OIDC Userinfo Endpoint for SmartAuth.
 * Implements OpenID Connect Core 1.0 Section 5.3 (UserInfo Endpoint).
 *
 * Returns claims about the authenticated user based on the scopes
 * granted in the access token.
 *
 * Request: GET or POST with Bearer token in Authorization header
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

require_once DOL_DOCUMENT_ROOT . '/user/class/user.class.php';
dol_include_once('/smartauth/class/smartauthoauthclient.class.php');
dol_include_once('/smartauth/api/OAuth2/TokenSubject.php');
dol_include_once('/smartauth/api/OAuth2/UserGroupClaims.php');
dol_include_once('/smartauth/api/OAuth2/ResponseTrait.php');
dol_include_once('/smartauth/api/OAuth2/ResponseException.php');

class UserinfoController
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
     * Handle userinfo request
     *
     * Accepts GET or POST requests with Bearer token.
     *
     * @return void
     */
    public function handleUserinfo(): void
    {
        // Only GET or POST allowed
        $method = $_SERVER['REQUEST_METHOD'] ?? '';
        if (!in_array($method, ['GET', 'POST'], true)) {
            $this->sendError('invalid_request', 'Method must be GET or POST', 405);
            return;
        }

        // Extract Bearer token
        $token = $this->extractBearerToken();
        if ($token === null) {
            $this->sendBearerError('invalid_token', 'Missing or invalid Bearer token', 401);
            return;
        }

        // Validate access token
        $payload = $this->tokenService->validateAccessToken($token);
        if ($payload === null) {
            $this->sendBearerError('invalid_token', 'Access token is invalid or expired', 401);
            return;
        }

        // Parse the subject from the prefixed sub claim (acc:/usr:).
        $sub = (string) ($payload['sub'] ?? '');
        try {
            $subject = TokenSubject::fromSub($sub);
        } catch (\InvalidArgumentException $e) {
            $this->sendBearerError('invalid_token', 'Token does not contain a valid subject identifier', 401);
            return;
        }

        // The underlying account/user must still be active.
        if (!$subject->isActive($this->db)) {
            $this->sendBearerError('invalid_token', 'Account is disabled', 401);
            return;
        }

        // Get scopes from token
        $scopeString = $payload['scope'] ?? '';
        $scopes = ScopeManager::parseScopes($scopeString);

        // Identity claims (sub/name/email) for the subject kind.
        $claims = $subject->buildClaims($this->db, $scopes);

        // Dolibarr group/role claims apply only to user subjects.
        if ($subject->isUser()) {
            $user = new \User($this->db);
            if ($user->fetch($subject->getId()) > 0) {
                $claims = UserGroupClaims::add($claims, $this->db, $user, $scopes);
                // Scope-gated: expose the user's own Dolibarr REST API key so OAuth
                // clients (e.g. dolibarr-mcp) can call the Dolibarr API with the
                // user's rights instead of a shared service key. User::fetch()
                // decrypts llx_user.api_key. Never log this value.
                if (in_array('dolibarr_api', $scopes, true) && !empty($user->api_key)) {
                    $claims['dolibarr_api_key'] = $user->api_key;
                }
            } else {
                dol_syslog('[SmartAuth] UserinfoController: user ' . $subject->getId() . ' could not be loaded, groups/roles claims skipped', LOG_WARNING);
            }
        }

        // Allow external modules to mutate claims (e.g. ssomanager email override)
        $clientId = isset($payload['client_id']) ? (string) $payload['client_id'] : (isset($payload['aud']) ? (string) $payload['aud'] : '');
        $clientPk = $this->resolveClientPk($clientId);
        $claims = HookHelper::runClaimsHook(
            [
                'user_id' => $subject->isUser() ? $subject->getId() : 0,
                'subject_type' => $subject->getType(),
                'fk_societe_account' => $subject->isAccount() ? $subject->getId() : 0,
                'fk_adherent' => $subject->isMember() ? $subject->getId() : 0,
                'fk_soc' => $subject->getFkSoc(),
                'client_id' => $clientId,
                'client_pk' => $clientPk,
                'scopes' => $scopes,
                'context' => 'userinfo',
            ],
            $claims
        );

        dol_syslog('[SmartAuth] UserinfoController: Returning claims for subject ' . $subject->toSub(), LOG_INFO);

        $this->sendJsonResponse($claims);
    }

    /**
     * Resolve a client primary key (rowid) from its public client_id.
     *
     * Returns null if the client cannot be resolved; the hook will then
     * receive client_pk = null which is fine for read-only contexts.
     *
     * @param string $clientId Public client ID
     * @return int|null Database rowid or null
     */
    private function resolveClientPk(string $clientId): ?int
    {
        if ($clientId === '') {
            return null;
        }

        $client = new \SmartAuthOAuthClient($this->db);
        $result = $client->fetch(0, null, $clientId);
        if ($result <= 0) {
            return null;
        }

        return (int) $client->id;
    }

    /**
     * Extract Bearer token from Authorization header
     *
     * Supports:
     * - Authorization: Bearer {token}
     * - POST body: access_token={token} (fallback for form POST)
     *
     * @return string|null Token or null if not found
     */
    private function extractBearerToken(): ?string
    {
        $authHeader = $_SERVER['HTTP_AUTHORIZATION'] ?? '';

        // Apache may use different variable
        if (empty($authHeader) && !empty($_SERVER['REDIRECT_HTTP_AUTHORIZATION'])) {
            $authHeader = $_SERVER['REDIRECT_HTTP_AUTHORIZATION'];
        }

        if (!empty($authHeader) && stripos($authHeader, 'Bearer ') === 0) {
            $token = trim(substr($authHeader, 7));
            if (!empty($token)) {
                return $token;
            }
        }

        // Fallback: check POST body for access_token (RFC 6750 Section 2.2)
        if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
            $contentType = $_SERVER['CONTENT_TYPE'] ?? '';
            if (strpos($contentType, 'application/x-www-form-urlencoded') !== false) {
                $accessToken = $_POST['access_token'] ?? null;
                if (!empty($accessToken)) {
                    return $accessToken;
                }
            }
        }

        dol_syslog('[SmartAuth] UserinfoController::extractBearerToken - no token found (authorization header ' . ($authHeader === '' ? 'missing' : 'not Bearer') . ')', LOG_WARNING);
        return null;
    }
}
