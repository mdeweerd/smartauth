<?php

/**
 * AuthorizationController.php
 *
 * OAuth2 Authorization Endpoint for SmartAuth.
 * Implements RFC 6749 Section 4.1 (Authorization Code Grant).
 *
 * Flow:
 * 1. Validate client_id and redirect_uri
 * 2. Check user session (redirect to /login if missing)
 * 3. Validate response_type, scopes, PKCE
 * 4. Check existing consent
 * 5. Show consent page if needed
 * 6. Generate authorization code and redirect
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

dol_include_once('/smartauth/api/OAuth2/SecureContext.php');
dol_include_once('/smartauth/class/smartauthoauthclient.class.php');
dol_include_once('/smartauth/class/smartauthoauthconsent.class.php');
dol_include_once('/smartauth/class/smartauthoauthcode.class.php');
dol_include_once('/smartauth/api/OAuth2/TokenSubject.php');

class AuthorizationController
{
    /**
     * Session key for storing authorization request during consent
     */
    const SESSION_AUTH_REQUEST = 'smartauth_auth_request';

    /**
     * CSRF token session key for consent form
     */
    const SESSION_CSRF_TOKEN = 'smartauth_consent_csrf';

    /**
     * Database connection
     * @var \DoliDB
     */
    private $db;

    /**
     * Session manager
     * @var SessionManager
     */
    private $sessionManager;

    /**
     * Validated client object
     * @var \SmartAuthOAuthClient|null
     */
    private $client = null;

    /**
     * Authenticated subject (account or user)
     * @var TokenSubject|null
     */
    private $subject = null;

    /**
     * Constructor
     *
     * @param \DoliDB $db Database connection
     */
    public function __construct($db)
    {
        $this->db = $db;
        $this->sessionManager = new SessionManager($db);
    }

    /**
     * Handle authorization request (GET and POST)
     *
     * GET: Initial authorization request or consent page display
     * POST: Consent form submission
     *
     * @return void
     */
    public function handleAuthorize(): void
    {
        $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

        if ($method === 'POST') {
            $this->handleConsentSubmission();
            return;
        }

        // GET request - process authorization
        $this->processAuthorizationRequest();
    }

    /**
     * Process the initial authorization request
     *
     * @return void
     */
    private function processAuthorizationRequest(): void
    {
        // Gather parameters (query string for GET)
        $params = $this->getRequestParams();

        // Extract required parameters
        $clientId = trim($params['client_id'] ?? '');
        $redirectUri = trim($params['redirect_uri'] ?? '');
        $responseType = trim($params['response_type'] ?? '');
        $scope = trim($params['scope'] ?? '');
        $state = $params['state'] ?? null;
        $codeChallenge = $params['code_challenge'] ?? null;
        $codeChallengeMethod = $params['code_challenge_method'] ?? null;
        $prompt = $params['prompt'] ?? null;
        $nonce = $params['nonce'] ?? null;

        // M-14 of TODO-SECURITY-01: state must be present (CSRF defence
        // for the redirect flow) and length-limited to keep the redirect
        // URL bounded.
        if (!is_string($state) || $state === '' || strlen($state) > 512) {
            // Cannot reliably redirect yet (the redirect_uri may itself
            // be invalid) - show an error page.
            $this->showErrorPage(
                'invalid_request',
                'Paramètre state requis (512 caractères au plus) pour protéger contre le CSRF.'
            );
            return;
        }

        // Step 1: Validate client_id (before any redirect is possible)
        $this->client = $this->validateClient($clientId);
        if ($this->client === null) {
            // Cannot redirect - show error page
            $this->showErrorPage('invalid_request', 'Client invalide ou inconnu.');
            return;
        }

        // Step 2: Validate redirect_uri
        if (!$this->validateRedirectUri($this->client, $redirectUri)) {
            // Cannot redirect - show error page
            $this->showErrorPage('invalid_request', 'URI de redirection non autorisée.');
            return;
        }

        // From here, we can redirect errors to the client
        // Step 3: Validate response_type
        if (!$this->validateResponseType($responseType)) {
            $this->redirectWithError($redirectUri, 'unsupported_response_type', 'Only response_type=code is supported.', $state);
            return;
        }

        // Step 4: Parse and validate scopes
        $scopes = ScopeManager::parseScopes($scope);
        if (empty($scopes)) {
            $this->redirectWithError($redirectUri, 'invalid_scope', $this->scopeHint('scope is required, none was provided'), $state);
            return;
        }

        $validatedScopes = $this->validateScopes($this->client, $scopes);
        if ($validatedScopes === null) {
            $this->redirectWithError($redirectUri, 'invalid_scope', $this->scopeHint('none of the requested scopes is allowed for this client'), $state);
            return;
        }

        // Step 5: Validate PKCE if required
        if (!$this->validatePKCE($this->client, $codeChallenge, $codeChallengeMethod)) {
            $this->redirectWithError($redirectUri, 'invalid_request', 'PKCE is required for this client.', $state);
            return;
        }

        // Validate PKCE format if provided.
        // S256 is mandatory; we no longer fall back to 'plain' (RFC 7636
        // permits plain but it offers no real protection - OAuth 2.1
        // requires S256). A missing method when a challenge is present is
        // also an explicit invalid_request (no silent default).
        if ($codeChallenge !== null) {
            $method = $codeChallengeMethod ?? '';
            if (!PKCEHelper::isValidMethod($method)) {
                dol_syslog('[SmartAuth] AuthorizationController: PKCE method must be S256, got: ' . ($method ?: '(missing)'), LOG_WARNING);
                $this->redirectWithError($redirectUri, 'invalid_request', 'Unsupported code_challenge_method (S256 required).', $state);
                return;
            }
            if (!PKCEHelper::isValidChallenge($codeChallenge, $method)) {
                $this->redirectWithError($redirectUri, 'invalid_request', 'Invalid code_challenge format.', $state);
                return;
            }
        }

        // Step 6: Check user session
        $this->subject = $this->sessionManager->validateSession();
        if ($this->subject === null) {
            // Redirect to login with continue URL
            $this->redirectToLogin();
            return;
        }

        // Handle prompt=login (force re-authentication). The login page sends
        // the user back to the continue URL: without prompt, or the new session
        // would be cleared again and the user would loop forever.
        if ($prompt === 'login') {
            $this->sessionManager->clearSession();
            $this->redirectToLogin(true);
            return;
        }

        // Step 6.5: Allow external modules (e.g. ssomanager) to block authorization
        $hookResult = HookHelper::runBlockingHook(
            'smartmaker_oauth_pre_authorize',
            [
                'user_id' => $this->subject->isUser() ? $this->subject->getId() : 0,
                'subject_type' => $this->subject->getType(),
                'fk_societe_account' => $this->subject->isAccount() ? $this->subject->getId() : 0,
                'fk_adherent' => $this->subject->isMember() ? $this->subject->getId() : 0,
                'fk_soc' => $this->subject->getFkSoc(),
                'client_id' => $this->client->client_id,
                'client_pk' => $this->client->id,
                'scopes' => $validatedScopes,
                'redirect_uri' => $redirectUri,
            ],
            $this->client
        );
        if ($hookResult['internal_error']) {
            $this->showErrorPage('server_error', 'Erreur interne lors de la vérification d\'autorisation.');
            return;
        }
        if ($hookResult['blocked']) {
            $error = $hookResult['error'] ?: 'access_denied';
            $description = $hookResult['error_description'] ?: 'Access denied.';
            $this->redirectWithError($redirectUri, $error, $description, $state);
            return;
        }

        // Step 7: Check existing consent
        $hasConsent = $this->checkExistingConsent($this->subject, $this->client->id, $validatedScopes);

        // Handle prompt=none (no interaction allowed)
        if ($prompt === 'none') {
            if (!$hasConsent) {
                $this->redirectWithError($redirectUri, 'consent_required', 'Consent required but prompt=none.', $state);
                return;
            }
            // Has consent, generate code
            $this->generateCodeAndRedirect($redirectUri, $validatedScopes, $state, $codeChallenge, $codeChallengeMethod, $nonce);
            return;
        }

        // Handle prompt=consent (force consent page)
        if ($prompt === 'consent') {
            $hasConsent = false;
        }

        // Step 8: Show consent page or generate code
        if (!$hasConsent) {
            $this->showConsentPage($redirectUri, $validatedScopes, $state, $codeChallenge, $codeChallengeMethod, $nonce);
            return;
        }

        // Has consent - generate code and redirect
        $this->generateCodeAndRedirect($redirectUri, $validatedScopes, $state, $codeChallenge, $codeChallengeMethod, $nonce);
    }

    /**
     * Handle consent form submission (POST)
     *
     * @return void
     */
    private function handleConsentSubmission(): void
    {
        // Start session to retrieve stored request
        $this->ensureSession();

        // Retrieve stored authorization request
        $storedRequest = $_SESSION[self::SESSION_AUTH_REQUEST] ?? null;
        if ($storedRequest === null) {
            $this->showErrorPage('invalid_request', 'Session expirée. Veuillez recommencer.');
            return;
        }

        // Validate CSRF token
        $csrfToken = $_POST['csrf_token'] ?? '';
        $storedCsrf = $_SESSION[self::SESSION_CSRF_TOKEN] ?? '';
        if (empty($csrfToken) || !hash_equals($storedCsrf, $csrfToken)) {
            $this->showErrorPage('invalid_request', 'Token CSRF invalide. Veuillez recommencer.');
            return;
        }

        // Clear stored data
        unset($_SESSION[self::SESSION_AUTH_REQUEST]);
        unset($_SESSION[self::SESSION_CSRF_TOKEN]);

        // Extract stored parameters
        $redirectUri = $storedRequest['redirect_uri'];
        $scopes = $storedRequest['scopes'];
        $state = $storedRequest['state'];
        $codeChallenge = $storedRequest['code_challenge'];
        $codeChallengeMethod = $storedRequest['code_challenge_method'];
        $nonce = $storedRequest['nonce'];
        $clientId = $storedRequest['client_id'];

        // Validate client still exists and is enabled
        $this->client = $this->validateClient($clientId);
        if ($this->client === null) {
            $this->showErrorPage('invalid_request', 'Client invalide.');
            return;
        }

        // Check user session is still valid
        $this->subject = $this->sessionManager->validateSession();
        if ($this->subject === null) {
            $this->redirectToLogin();
            return;
        }

        // Check user decision
        $decision = $_POST['decision'] ?? '';

        if ($decision === 'deny') {
            $this->redirectWithError($redirectUri, 'access_denied', 'The user denied the authorization.', $state);
            return;
        }

        if ($decision !== 'allow') {
            $this->showErrorPage('invalid_request', 'Décision invalide.');
            return;
        }

        // User allowed - save consent if remember checkbox is checked
        $remember = !empty($_POST['remember']);
        if ($remember && OAuthConfig::rememberConsent()) {
            $this->saveConsent($this->subject, $this->client->id, $scopes);
        }

        // Generate code and redirect
        $this->generateCodeAndRedirect($redirectUri, $scopes, $state, $codeChallenge, $codeChallengeMethod, $nonce);
    }

    /**
     * Validate client exists and is enabled
     *
     * @param string $clientId Client ID
     * @return \SmartAuthOAuthClient|null Client object or null if invalid
     */
    private function validateClient(string $clientId): ?\SmartAuthOAuthClient
    {
        if (empty($clientId)) {
            return null;
        }

        $client = new \SmartAuthOAuthClient($this->db);
        $result = $client->fetch(0, null, $clientId);

        if ($result <= 0) {
            dol_syslog('[SmartAuth] AuthorizationController: Client not found: ' . $clientId, LOG_WARNING);
            return null;
        }

        if (!$client->isEnabled()) {
            dol_syslog('[SmartAuth] AuthorizationController: Client disabled: ' . $clientId, LOG_WARNING);
            return null;
        }

        return $client;
    }

    /**
     * Validate redirect URI against client configuration
     *
     * @param \SmartAuthOAuthClient $client Client object
     * @param string $uri Redirect URI to validate
     * @return bool True if valid
     */
    private function validateRedirectUri(\SmartAuthOAuthClient $client, string $uri): bool
    {
        if (empty($uri)) {
            return false;
        }

        // Validate URI format
        $parsed = parse_url($uri);
        if ($parsed === false || !isset($parsed['scheme']) || !isset($parsed['host'])) {
            return false;
        }

        // M-21 of TODO-SECURITY-01: in production, only HTTPS is acceptable
        // for redirect_uri. Loopback addresses keep their HTTP exception
        // (RFC 8252 §7.3) but only when SMARTAUTH_OAUTH_ALLOW_LOOPBACK_HTTP
        // is on. Custom schemes (e.g. mobile app deeplinks like myapp://)
        // are still accepted - they are out-of-scope for the HTTPS rule.
        $scheme = strtolower($parsed['scheme']);
        $allowLoopback = (int) getDolGlobalInt('SMARTAUTH_OAUTH_ALLOW_LOOPBACK_HTTP', 1) === 1;
        $isLoopbackHost = in_array(strtolower($parsed['host']), ['localhost', '127.0.0.1', '::1'], true);

        if ($scheme === 'http') {
            if (!$isLoopbackHost || !$allowLoopback) {
                dol_syslog('[SmartAuth] AuthorizationController: Non-HTTPS redirect URI rejected: ' . $uri, LOG_WARNING);
                return false;
            }
        } elseif ($scheme !== 'https' && strpos($scheme, '.') === false && strpos($scheme, '-') === false && strlen($scheme) > 1) {
            // Reject scheme-less / suspicious schemes like 'javascript', 'data', 'file', 'gopher'.
            $blocked = ['javascript', 'data', 'file', 'gopher', 'ftp'];
            if (in_array($scheme, $blocked, true)) {
                dol_syslog('[SmartAuth] AuthorizationController: Blocked scheme in redirect URI: ' . $uri, LOG_WARNING);
                return false;
            }
            // Other custom schemes (myapp://...) are allowed - the next
            // line still gates on the client's registered list.
        }

        // Check against registered URIs (exact match required)
        return $client->isRedirectUriAllowed($uri);
    }

    /**
     * Validate response_type parameter
     *
     * @param string $type Response type
     * @return bool True if valid
     */
    private function validateResponseType(string $type): bool
    {
        // Only authorization_code flow supported
        return $type === 'code';
    }

    /**
     * Validate scopes against client configuration
     *
     * Two modes, selected by the SMARTAUTH_OAUTH_DOWNSCOPING option:
     * - off (default): fail closed. Any valid scope outside the client
     *   allowlist refuses the authorization (invalid_scope). RFC 6749 3.3
     *   leaves the choice to the AS; refusing surfaces allowlist mistakes
     *   to the operator instead of silently granting less than asked.
     * - on: downscoping. Valid scopes outside the allowlist are ignored,
     *   not fatal (RFC 6749 3.3: the AS may fully or partially ignore the
     *   requested scope): the flow continues with the intersection so a
     *   client asking for more than its allowlist still connects. The
     *   ignored scopes are logged for the operator.
     *
     * @param \SmartAuthOAuthClient $client Client object
     * @param array $scopes Requested scopes
     * @return array|null Allowed scopes or null if none remain
     */
    private function validateScopes(\SmartAuthOAuthClient $client, array $scopes): ?array
    {
        // Filter to only valid scopes
        $validScopes = ScopeManager::filterValidScopes($scopes);
        if (empty($validScopes)) {
            return null;
        }

        $allowedScopes = $client->getAllowedScopesArray();
        $ignored = ScopeManager::getDisallowedScopes($validScopes, $allowedScopes);

        if (!OAuthConfig::downscopingEnabled()) {
            if (!empty($ignored)) {
                dol_syslog('[SmartAuth] AuthorizationController: Refused scopes (not allowed for this client): ' . implode(', ', $ignored), LOG_NOTICE);
                return null;
            }
            return $validScopes;
        }

        if (!empty($ignored)) {
            dol_syslog('[SmartAuth] AuthorizationController: Ignored scopes (not allowed for this client): ' . implode(', ', $ignored), LOG_NOTICE);
        }

        $granted = ScopeManager::filterAllowedScopes($validScopes, $allowedScopes);
        return empty($granted) ? null : $granted;
    }

    /**
     * RFC 6749 3.3: the client_id is known when scopes are validated, so
     * the invalid_scope error_description tells the operator what this
     * client may actually ask for instead of leaving them to guess. Scope
     * names are public (scopes_supported lists them in discovery), so
     * naming them discloses nothing the client_id does not already imply.
     *
     * @param string $reason Plain-ASCII reason prefix
     * @return string Description for the invalid_scope redirect
     */
    private function scopeHint(string $reason): string
    {
        $available = $this->client !== null ? $this->client->getAllowedScopesArray() : [];
        if (empty($available)) {
            return $reason . ' (no scope is allowed for this client)';
        }
        return $reason . ' (available: ' . implode(' ', $available) . ')';
    }

    /**
     * Validate PKCE requirements
     *
     * @param \SmartAuthOAuthClient $client Client object
     * @param string|null $challenge Code challenge
     * @param string|null $method Challenge method
     * @return bool True if PKCE requirements are met
     */
    private function validatePKCE(\SmartAuthOAuthClient $client, ?string $challenge, ?string $method): bool
    {
        // PKCE is required when the client asks for it OR when the instance
        // enforces it globally (SMARTAUTH_OAUTH_REQUIRE_PKCE). The global
        // toggle used to be written by the admin screen but never read
        // here, so checking the box enforced nothing (audit S-10).
        if ($client->requiresPkce() || OAuthConfig::requirePkce()) {
            // PKCE is required - challenge must be provided
            if (empty($challenge)) {
                dol_syslog('[SmartAuth] AuthorizationController: PKCE required but not provided', LOG_WARNING);
                return false;
            }
        }

        return true;
    }

    /**
     * Redirect to login page
     *
     * @return void
     */
    private function redirectToLogin(bool $afterPromptLogin = false): void
    {
        header('Location: ' . $this->loginUrl($afterPromptLogin));
        exit;
    }

    /**
     * Login URL returning to the current authorization request.
     *
     * @param bool $afterPromptLogin Drop prompt from the request to return to
     * @return string
     */
    private function loginUrl(bool $afterPromptLogin): string
    {
        $currentUrl = $this->getCurrentUrl();
        if ($afterPromptLogin) {
            $parts = explode('?', $currentUrl, 2);
            if (isset($parts[1])) {
                parse_str($parts[1], $query);
                unset($query['prompt']);
                $currentUrl = $parts[0] . (empty($query) ? '' : '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986));
            }
        }
        return '/login?continue=' . urlencode($currentUrl);
    }

    /**
     * Check if the subject has existing valid consent for the requested scopes.
     *
     * Consent persistence (llx_smartauth_oauth_consents) is keyed on fk_user, so
     * only `user` subjects can have stored consent. An `account` subject (portal
     * account) has no llx_user row: it always re-confirms consent for now (no
     * persisted consent). See SPEC_SMARTAUTH_SUBJECT.md.
     *
     * @param TokenSubject $subject  Authenticated subject
     * @param int $clientId Client ID
     * @param array $scopes Requested scopes
     * @return bool True if consent exists for all scopes
     */
    private function checkExistingConsent(TokenSubject $subject, int $clientId, array $scopes): bool
    {
        if (!OAuthConfig::rememberConsent()) {
            return false;
        }
        if (!$subject->isUser()) {
            return false;
        }

        $consent = new \SmartAuthOAuthConsent($this->db);
        $result = $consent->fetchByClientAndUser($clientId, $subject->getId());

        if ($result <= 0) {
            return false;
        }

        // Check if all requested scopes are already consented
        return $consent->hasAllScopes($scopes);
    }

    /**
     * Save subject consent. No-op for `account` subjects (see checkExistingConsent).
     *
     * @param TokenSubject $subject  Authenticated subject
     * @param int $clientId Client ID
     * @param array $scopes Consented scopes
     * @return void
     */
    private function saveConsent(TokenSubject $subject, int $clientId, array $scopes): void
    {
        if (!$subject->isUser()) {
            dol_syslog('[SmartAuth] AuthorizationController: consent not persisted for account subject ' . $subject->toSub(), LOG_DEBUG);
            return;
        }

        $user = new \User($this->db);
        $user->fetch($subject->getId());

        $consent = new \SmartAuthOAuthConsent($this->db);
        $result = $consent->findOrCreate($clientId, $subject->getId(), $scopes, $user);

        if ($result < 0) {
            dol_syslog('[SmartAuth] AuthorizationController: Failed to save consent: ' . implode(', ', $consent->errors), LOG_ERR);
        }
    }

    /**
     * Resolve a \User to act as the create() audit author (fk_user_creat).
     *
     * For a `user` subject this is the user itself. For an `account` subject
     * there is no llx_user, so SMARTAUTH_DEFAULT_USER (fallback rowid 1) is used
     * purely as the audit author of the code/token row.
     *
     * @return \User
     */
    private function authorUser(): \User
    {
        $user = new \User($this->db);
        if ($this->subject !== null && $this->subject->isUser()) {
            $user->fetch($this->subject->getId());
            return $user;
        }
        $defaultId = (int) getDolGlobalInt('SMARTAUTH_DEFAULT_USER', 1);
        $user->fetch($defaultId > 0 ? $defaultId : 1);
        return $user;
    }

    /**
     * Display name and login to show on the consent screen for the current
     * subject. For a user: full name + login. For an account: the owning
     * societe raison sociale (falling back to the login) + the portal login.
     *
     * @return array{0: string, 1: string} [displayName, displayLogin]
     */
    private function subjectDisplay(): array
    {
        if ($this->subject !== null && $this->subject->isUser()) {
            $user = new \User($this->db);
            $user->fetch($this->subject->getId());
            return [$user->getFullName($GLOBALS['langs']), (string) $user->login];
        }

        // member subject: llx_adherent, never llx_societe_account (same ids,
        // different people).
        if ($this->subject !== null && $this->subject->isMember()) {
            $sql = 'SELECT login, firstname, lastname, societe FROM ' . MAIN_DB_PREFIX . 'adherent WHERE rowid = ' . (int) $this->subject->getId();
            $resql = $this->db->query($sql);
            $obj = $resql ? $this->db->fetch_object($resql) : null;
            if (!is_object($obj)) {
                dol_syslog('[SmartAuth] AuthorizationController::subjectDisplay member ' . (int) $this->subject->getId() . ' not found: ' . $this->db->lasterror(), LOG_WARNING);
                return ['', ''];
            }
            $memberName = trim((string) $obj->firstname . ' ' . (string) $obj->lastname);
            if ($memberName === '') {
                $memberName = (string) $obj->societe;
            }
            return [$memberName !== '' ? $memberName : (string) $obj->login, (string) $obj->login];
        }

        // account subject
        $login = '';
        $socName = '';
        if ($this->subject !== null) {
            $sql = 'SELECT login, fk_soc FROM ' . MAIN_DB_PREFIX . 'societe_account WHERE rowid = ' . $this->subject->getId();
            $resql = $this->db->query($sql);
            if ($resql) {
                $obj = $this->db->fetch_object($resql);
                $this->db->free($resql);
                if (is_object($obj)) {
                    $login = (string) $obj->login;
                    if ((int) $obj->fk_soc > 0) {
                        $r2 = $this->db->query('SELECT nom FROM ' . MAIN_DB_PREFIX . 'societe WHERE rowid = ' . (int) $obj->fk_soc);
                        if ($r2) {
                            $o2 = $this->db->fetch_object($r2);
                            $this->db->free($r2);
                            if (is_object($o2)) {
                                $socName = (string) $o2->nom;
                            }
                        }
                    }
                }
            }
        }
        $displayName = $socName !== '' ? $socName : $login;
        return [$displayName, $login];
    }

    /**
     * Display the consent page
     *
     * @param string $redirectUri Redirect URI
     * @param array $scopes Requested scopes
     * @param string|null $state State parameter
     * @param string|null $codeChallenge PKCE challenge
     * @param string|null $codeChallengeMethod PKCE method
     * @param string|null $nonce OIDC nonce
     * @return void
     */
    private function showConsentPage(
        string $redirectUri,
        array $scopes,
        ?string $state,
        ?string $codeChallenge,
        ?string $codeChallengeMethod,
        ?string $nonce
    ): void {
        // Start session to store authorization request
        $this->ensureSession();

        // Generate CSRF token
        $csrfToken = bin2hex(random_bytes(32));
        $_SESSION[self::SESSION_CSRF_TOKEN] = $csrfToken;

        // Store authorization request in session
        $_SESSION[self::SESSION_AUTH_REQUEST] = [
            'client_id' => $this->client->client_id,
            'redirect_uri' => $redirectUri,
            'scopes' => $scopes,
            'state' => $state,
            'code_challenge' => $codeChallenge,
            'code_challenge_method' => $codeChallengeMethod,
            'nonce' => $nonce,
            'timestamp' => time(),
        ];

        // Resolve display identity for the consent screen (account or user)
        list($displayName, $displayLogin) = $this->subjectDisplay();

        // Prepare template variables
        $templateVars = [
            'csrfToken' => $csrfToken,
            'client' => $this->client,
            'clientName' => $this->client->name,
            'clientLogo' => $this->client->logo_url,
            'scopes' => $scopes,
            'scopeInfo' => ScopeManager::getScopeInfoForConsent($scopes),
            'userName' => $displayName,
            'userLogin' => $displayLogin,
            'rememberConsent' => OAuthConfig::rememberConsent(),
            'issuer' => OAuthConfig::getIssuer(),
        ];

        $this->renderTemplate('consent', $templateVars);
    }

    /**
     * Generate authorization code and redirect to client
     *
     * @param string $redirectUri Redirect URI
     * @param array $scopes Granted scopes
     * @param string|null $state State parameter
     * @param string|null $codeChallenge PKCE challenge
     * @param string|null $codeChallengeMethod PKCE method
     * @param string|null $nonce OIDC nonce
     * @return void
     */
    private function generateCodeAndRedirect(
        string $redirectUri,
        array $scopes,
        ?string $state,
        ?string $codeChallenge,
        ?string $codeChallengeMethod,
        ?string $nonce
    ): void {
        // Generate authorization code
        $plainCode = \SmartAuthOAuthCode::generateCode();
        $codeHash = \SmartAuthOAuthCode::hashCode($plainCode);

        // Author user for the create() audit (fk_user_creat). For an account
        // subject there is no llx_user, so a default author is used.
        $author = $this->authorUser();

        // Create code record, carrying the subject identity.
        $oauthCode = new \SmartAuthOAuthCode($this->db);
        $oauthCode->code_hash = $codeHash;
        $oauthCode->fk_client = $this->client->id;
        $oauthCode->subject_type = $this->subject->getType();
        $oauthCode->fk_user = $this->subject->isUser() ? $this->subject->getId() : 0;
        $oauthCode->fk_societe_account = $this->subject->isAccount() ? $this->subject->getId() : null;
        $oauthCode->fk_adherent = $this->subject->isMember() ? $this->subject->getId() : null;
        $oauthCode->redirect_uri = $redirectUri;
        $oauthCode->setScopesArray($scopes);
        $oauthCode->state = $state;
        $oauthCode->nonce = $nonce;
        $oauthCode->code_challenge = $codeChallenge;
        $oauthCode->code_challenge_method = $codeChallengeMethod;
        $oauthCode->expires_at = dol_now() + OAuthConfig::getCodeTTL();

        $result = $oauthCode->create($author);
        if ($result < 0) {
            dol_syslog('[SmartAuth] AuthorizationController: Failed to create code: ' . implode(', ', $oauthCode->errors), LOG_ERR);
            $this->redirectWithError($redirectUri, 'server_error', 'Failed to issue the authorization code.', $state);
            return;
        }

        dol_syslog('[SmartAuth] AuthorizationController: Code generated for subject ' . $this->subject->toSub() . ' client ' . $this->client->client_id, LOG_INFO);

        // Build redirect URL
        $params = ['code' => $plainCode];
        if ($state !== null) {
            $params['state'] = $state;
        }
        // RFC 9207: identify the issuer so MCP clients (ChatGPT
        // connectors) can pin their stable redirect URI.
        $params['iss'] = OAuthConfig::getIssuer();

        $separator = strpos($redirectUri, '?') !== false ? '&' : '?';
        $redirectUrl = $redirectUri . $separator . http_build_query($params);

        header('Location: ' . $redirectUrl);
        exit;
    }

    /**
     * Redirect with OAuth error
     *
     * @param string $redirectUri Redirect URI
     * @param string $error Error code
     * @param string $description Error description
     * @param string|null $state State parameter
     * @return void
     */
    private function redirectWithError(string $redirectUri, string $error, string $description, ?string $state): void
    {
        // RFC 6749 4.1.2.1: error_description is printable ASCII without the
        // double quote and the backslash. A hook may supply any text:
        // transliterate, then filter.
        $description = preg_replace('/[^\x20-\x21\x23-\x5B\x5D-\x7E]/', '', dol_string_unaccent($description));
        $params = [
            'error' => $error,
            'error_description' => $description,
        ];

        if ($state !== null) {
            $params['state'] = $state;
        }
        // RFC 9207: iss is added to error responses too.
        $params['iss'] = OAuthConfig::getIssuer();

        $separator = strpos($redirectUri, '?') !== false ? '&' : '?';
        $redirectUrl = $redirectUri . $separator . http_build_query($params);

        dol_syslog('[SmartAuth] AuthorizationController: Redirecting with error ' . $error . ': ' . $description, LOG_INFO);

        header('Location: ' . $redirectUrl);
        exit;
    }

    /**
     * Show error page (when redirect is not possible)
     *
     * @param string $error Error code
     * @param string $description Error description
     * @return void
     */
    private function showErrorPage(string $error, string $description): void
    {
        $templateVars = [
            'error' => $error,
            'errorDescription' => $description,
            'issuer' => OAuthConfig::getIssuer(),
        ];

        $this->renderTemplate('error', $templateVars);
    }

    /**
     * Get request parameters (GET or POST depending on method)
     *
     * @return array Parameters
     */
    private function getRequestParams(): array
    {
        $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

        if ($method === 'POST') {
            return array_merge($_GET, $_POST);
        }

        return $_GET;
    }

    /**
     * Get current full URL
     *
     * @return string Current URL
     */
    private function getCurrentUrl(): string
    {
        // Same TLS rule as the cookies; the forwarded scheme used to be taken
        // as is, whatever the client wrote in the header.
        $protocol = SecureContext::isSecure() ? 'https' : 'http';

        $host = $_SERVER['HTTP_HOST'] ?? $_SERVER['SERVER_NAME'] ?? 'localhost';
        $uri = $_SERVER['REQUEST_URI'] ?? '/';

        return $protocol . '://' . $host . $uri;
    }

    /**
     * Ensure PHP session is started
     *
     * @return void
     */
    private function ensureSession(): void
    {
        if (session_status() === PHP_SESSION_NONE) {
            session_set_cookie_params([
                'lifetime' => 0,
                'path' => '/',
                'domain' => OAuthConfig::getCookieDomain(),
                'secure' => SecureContext::isSecure(),
                'httponly' => true,
                'samesite' => 'Lax',
            ]);
            session_start();
        }
    }

    /**
     * Render template with variables
     *
     * @param string $templateName Template name (without .tpl.php)
     * @param array $vars Variables to pass to template
     * @return void
     */
    private function renderTemplate(string $templateName, array $vars): void
    {
        // Extract variables for template
        extract($vars);

        // Set content type
        header('Content-Type: text/html; charset=utf-8');

        // Calculate template path
        $templatePath = dirname(__DIR__, 2) . '/tpl/' . $templateName . '.tpl.php';

        if (!file_exists($templatePath)) {
            dol_syslog('[SmartAuth] AuthorizationController: Template not found: ' . $templatePath, LOG_ERR);
            http_response_code(500);
            echo 'Template not found';
            exit;
        }

        // Include template
        include $templatePath;
        exit;
    }
}
