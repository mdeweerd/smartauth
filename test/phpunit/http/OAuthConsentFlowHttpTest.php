<?php

/**
 * HTTP end-to-end test for the OAuth2 consent flow on public/index.php.
 *
 * Regression test for the bug where validating the consent form did not
 * redirect to the client's redirect_uri: the SSO portal sent
 * "Content-Security-Policy: ... form-action 'self'" on the consent page,
 * and browsers apply form-action to the REDIRECT TARGET of a form
 * submission. The 302 to the cross-origin redirect_uri was therefore
 * aborted (net::ERR_ABORTED) and the user stayed on the consent page,
 * while a plain GET (consent already remembered) redirected fine.
 *
 * The test drives the real flow over HTTP against the oauth router:
 *   seed client + user -> GET /login -> POST /login -> GET /oauth/authorize
 *   (consent page) -> POST /oauth/authorize (decision=allow, remember=1)
 *   -> expect 302 to redirect_uri?code=... -> GET again -> direct 302.
 *
 * @requires PHP >= 8.2
 */

namespace SmartAuth\Tests\Http;

class OAuthConsentFlowHttpTest extends ApiHttpTestCase
{
    /** @var string Client id seeded for this test run */
    private static string $clientId;

    /** @var string Redirect URI registered for the seeded client */
    private static string $redirectUri = 'http://127.0.0.1:33389/mcp-oauth-callback';

    /** @var string PKCE code_challenge (S256 of a fixed verifier) */
    private static string $codeChallenge;

    /** @var array<string,string> Cookie jar (name => value), maintained manually */
    private array $cookies = [];

    /**
     * test/http/oauth-router.php: Dolibarr alone, then public/index.php.
     */
    protected static function routerName(): string
    {
        return 'oauth';
    }

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        self::$clientId = 'smartauth_consent_' . substr(bin2hex(random_bytes(4)), 0, 8);
        $verifier = 'consent-flow-verifier-' . bin2hex(random_bytes(8));
        self::$codeChallenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->cookies = [];
    }

    /**
     * Like parent::request() but maintains a manual cookie jar so the PHP
     * session cookie (DOLSESSID_*) and the JWT session cookie survive
     * across requests, exactly like a browser.
     */
    private function requestWithCookies(string $method, string $path, array $body = []): array
    {
        $headers = [];
        if (!empty($this->cookies)) {
            $pairs = [];
            foreach ($this->cookies as $name => $value) {
                $pairs[] = $name . '=' . $value;
            }
            $headers['Cookie'] = implode('; ', $pairs);
        }

        $response = $this->request($method, $path, $body, $headers);

        foreach ((array) ($response['headers']['set-cookie'] ?? []) as $setCookie) {
            if (preg_match('/^([^=]+)=([^;]*)/', $setCookie, $m)) {
                if ($m[2] === '' || strpos($setCookie, 'expires=Thu, 01 Jan 1970') !== false) {
                    unset($this->cookies[$m[1]]);
                } else {
                    $this->cookies[$m[1]] = $m[2];
                }
            }
        }

        return $response;
    }

    private function authorizeUrl(string $scope = 'openid dolibarr_api'): string
    {
        return '/oauth/authorize?response_type=code'
            . '&client_id=' . urlencode(self::$clientId)
            . '&code_challenge=' . self::$codeChallenge
            . '&code_challenge_method=S256'
            . '&redirect_uri=' . urlencode(self::$redirectUri)
            . '&state=consent-flow-state'
            . '&scope=' . urlencode($scope);
    }

    private function extractCsrfToken(string $html): string
    {
        if (!preg_match('/name="csrf_token" value="([^"]+)"/', $html, $m)) {
            $this->fail('No csrf_token found in HTML page');
        }
        return html_entity_decode($m[1], ENT_QUOTES, 'UTF-8');
    }

    /**
     * Seed the OAuth2 client (loopback redirect URI, PKCE required) and an
     * internal user able to log in on the SSO portal, straight into the
     * RAM SQLite database the oauth router serves.
     */
    private function seedClientAndUser(): void
    {
        $pdo = $this->pdo();
        // The SQLite database persists across test methods of this class:
        // remove any rows a previous test seeded with the same identifiers.
        $pdo->exec("DELETE FROM llx_smartauth_oauth_clients WHERE client_id = " . $pdo->quote(self::$clientId));
        $pdo->exec("DELETE FROM llx_user WHERE login = 'consentflow'");
        $pdo->exec("INSERT INTO llx_smartauth_oauth_clients (ref, client_id, name, redirect_uris, allowed_scopes,"
            . " allowed_grants, is_confidential, require_pkce, access_token_lifetime, refresh_token_lifetime,"
            . " status, datec, entity)"
            . " VALUES ('TEST-" . self::$clientId . "', " . $pdo->quote(self::$clientId) . ","
            . " 'Consent flow test client',"
            . " " . $pdo->quote(json_encode([self::$redirectUri])) . ","
            . " " . $pdo->quote(json_encode(['openid', 'dolibarr_api'])) . ","
            . " " . $pdo->quote(json_encode(['authorization_code', 'refresh_token'])) . ","
            . " 0, 1, 3600, 2592000, 1, '2026-01-01 00:00:00', 1)");
        $this->assertGreaterThan(0, (int) $pdo->lastInsertId(), 'could not seed the OAuth2 client');

        $login = 'consentflow';
        $pass = 'ConsentFlow1!';
        $pdo->exec("INSERT INTO llx_user (entity, login, lastname, firstname, email, statut, datec, admin, pass_crypted)"
            . " VALUES (1, 'consentflow', 'Consent', 'Flow', 'consentflow@example.test', 1, '2026-01-01 00:00:00', 0,"
            . " " . $pdo->quote(password_hash($pass, PASSWORD_BCRYPT)) . ")");
        $this->assertGreaterThan(0, (int) $pdo->lastInsertId(), 'could not seed the internal user');
    }

    /**
     * Full consent flow: seed, login, consent page, POST allow.
     * Asserts the POST answers a 302 to the redirect_uri carrying a code,
     * and that a second GET redirects immediately (consent remembered).
     */
    public function testConsentSubmitRedirectsToClientRedirectUri(): void
    {
        $this->seedClientAndUser();

        // GET /login to obtain the login CSRF token (and the session cookie)
        $loginPage = $this->requestWithCookies('GET', '/login');
        $this->assertSame(200, $loginPage['statusCode']);
        $loginCsrf = $this->extractCsrfToken($loginPage['body']);

        // POST /login -> 302
        $loginPost = $this->requestWithCookies('POST', '/login', [
            'username' => 'consentflow',
            'password' => 'ConsentFlow1!',
            'csrf_token' => $loginCsrf,
        ]);
        $this->assertSame(302, $loginPost['statusCode'], 'POST /login not 302. Body: ' . substr($loginPost['body'], 0, 300));

        // GET /oauth/authorize -> consent page (200 HTML)
        $consentPage = $this->requestWithCookies('GET', $this->authorizeUrl());
        $this->assertSame(200, $consentPage['statusCode'], 'Expected consent page 200, got ' . $consentPage['statusCode']);
        $this->assertStringContainsString('Demande d\'autorisation', $consentPage['body']);
        $consentCsrf = $this->extractCsrfToken($consentPage['body']);

        // Regression assertion: the portal CSP must NOT carry
        // "form-action 'self'", otherwise browsers block the cross-origin
        // 302 redirect that follows the consent POST.
        $csp = (string) ($consentPage['headers']['content-security-policy'] ?? '');
        $this->assertStringNotContainsString('form-action', $csp, "Portal CSP still has form-action, which blocks the OAuth2 redirect after the consent POST. CSP: $csp");

        // POST /oauth/authorize with decision=allow + remember -> MUST be a
        // 302 to redirect_uri?code=...&state=...
        $post = $this->requestWithCookies('POST', '/oauth/authorize', [
            'csrf_token' => $consentCsrf,
            'decision' => 'allow',
            'remember' => '1',
        ]);
        $this->assertSame(
            302,
            $post['statusCode'],
            'Consent POST did not redirect (stays on consent page). Body: ' . substr($post['body'], 0, 300)
        );
        $location = (string) ($post['headers']['location'] ?? '');
        $this->assertStringStartsWith(self::$redirectUri . '?', $location, 'Consent POST redirect Location is not the client redirect_uri: ' . $location);
        $this->assertStringContainsString('code=', $location);
        $this->assertStringContainsString('state=consent-flow-state', $location);
        // RFC 9207: the authorization response carries the issuer.
        $this->assertStringContainsString('iss=http', $location, 'RFC 9207 iss missing from the consent redirect: ' . $location);

        // Second GET with consent remembered -> direct 302 (no consent page)
        $again = $this->requestWithCookies('GET', $this->authorizeUrl());
        $this->assertSame(302, $again['statusCode'], 'Second authorize GET should redirect directly (consent remembered)');
        $location2 = (string) ($again['headers']['location'] ?? '');
        $this->assertStringStartsWith(self::$redirectUri . '?', $location2);
        $this->assertStringContainsString('code=', $location2);
        // RFC 9207: same iss on the remembered-consent direct redirect.
        $this->assertStringContainsString('iss=http', $location2, 'RFC 9207 iss missing from the direct redirect: ' . $location2);
    }

    /**
     * RFC 6749 3.4: a request without scope parameter has no default value
     * here, it must fail with invalid_scope. The scope check runs before
     * the session check, so no login is needed.
     */
    public function testAuthorizeWithoutScopeFailsWithInvalidScope(): void
    {
        $this->seedClientAndUser();

        $url = '/oauth/authorize?response_type=code'
            . '&client_id=' . urlencode(self::$clientId)
            . '&code_challenge=' . self::$codeChallenge
            . '&code_challenge_method=S256'
            . '&redirect_uri=' . urlencode(self::$redirectUri)
            . '&state=missing-scope-state';

        $response = $this->request('GET', $url, [], []);
        $this->assertSame(302, $response['statusCode'], 'Missing scope must redirect, not render. Body: ' . substr($response['body'], 0, 300));
        $location = (string) ($response['headers']['location'] ?? '');
        $this->assertStringStartsWith(self::$redirectUri . '?', $location, 'Error must redirect to the client redirect_uri: ' . $location);
        $this->assertStringContainsString('error=invalid_scope', $location);
        $this->assertStringContainsString('state=missing-scope-state', $location);
    }

    /**
     * RFC 6749 3.3: the client_id is known when scopes are validated, so
     * the invalid_scope redirect must list what this client may ask for.
     */
    public function testAuthorizeWithOnlyDisallowedScopesListsAvailableScopes(): void
    {
        $this->seedClientAndUser();

        $url = '/oauth/authorize?response_type=code'
            . '&client_id=' . urlencode(self::$clientId)
            . '&code_challenge=' . self::$codeChallenge
            . '&code_challenge_method=S256'
            . '&redirect_uri=' . urlencode(self::$redirectUri)
            . '&state=disallowed-scope-state'
            . '&scope=' . urlencode('email');

        $response = $this->request('GET', $url, [], []);
        $this->assertSame(302, $response['statusCode'], 'All-disallowed scopes must redirect, not render. Body: ' . substr($response['body'], 0, 300));

        $location = (string) ($response['headers']['location'] ?? '');
        $query = [];
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
        $this->assertSame('invalid_scope', $query['error'] ?? '', 'Location: ' . $location);
        $this->assertStringContainsString(
            'available: openid dolibarr_api',
            (string) ($query['error_description'] ?? ''),
            'invalid_scope description must list the scopes available for this client. Location: ' . $location
        );
        $this->assertSame('disallowed-scope-state', $query['state'] ?? '');
    }
}
