<?php

/**
 * HTTP smoke tests for public/index.php (the OAuth2 front controller).
 *
 * These tests exist to catch a bug class the integration-dolibarr PHPUnit
 * suite cannot see: a controller file that declares `use SomeTrait;`
 * inside its class body WITHOUT also `dol_include_once`-ing the trait
 * file at the top.
 *
 * Background:
 *   The integration suite scans test/phpunit/integration-dolibarr/ before
 *   running anything. Some test files require_once the trait files at
 *   file top-level for their own setup (TokenControllerIntegrationTest,
 *   UserinfoControllerIntegrationTest, RevocationControllerIntegrationTest).
 *   That warms the traits in memory before any single test runs. So if
 *   DiscoveryController forgets to require its trait, the trait is
 *   already there at load time -> no error. In production the same
 *   controller is loaded by public/index.php with NO test-side preload,
 *   and PHP fatals on `class X { use ResponseTrait; }`.
 *
 * The server runs test/http/oauth-router.php, which
 * bootstraps Dolibarr ONLY and then `require`s public/index.php. Each
 * test hits a route handled by public/index.php; if the include chain
 * has a missing piece, the very first request fatals and the test fails
 * with a 500 + a "Fatal" string in the body.
 *
 * What this catches (non-exhaustive):
 *   - missing dol_include_once of a trait inside an OAuth2 controller
 *   - missing dol_include_once of a class referenced as a `use ... as ...`
 *     alias or instantiated with `new`
 *   - syntax error introduced in any file public/index.php loads
 *   - composer autoload mis-config that breaks a Bearer extraction helper
 *
 * What this does NOT catch:
 *   - business-logic regressions (covered by the integration suite)
 *   - bugs in the Dolibarr SQLite bootstrap (covered by the api router tests)
 *
 * @requires PHP >= 8.2
 */

namespace SmartAuth\Tests\Http;

class OAuthFrontControllerSmokeTest extends ApiHttpTestCase
{
    /**
     * test/http/oauth-router.php: Dolibarr alone, then public/index.php.
     */
    protected static function routerName(): string
    {
        return 'oauth';
    }

    /**
     * Common assertion: the response body must not contain any PHP fatal
     * marker. We deliberately accept any HTTP status here -- the smoke
     * is about LOAD-TIME health, not endpoint semantics. A 4xx response
     * with a clean JSON body is perfectly valid; a 500 with "Trait X
     * not found" in the body is the failure we want to detect.
     */
    private function assertNoPhpFatal(array $response, string $context): void
    {
        $body = $response['body'];
        $fatalMarkers = [
            'Fatal error',
            'Parse error',
            'Trait ',          // "Trait XXX not found"
            'Class ',          // "Class XXX not found" (false positives on legit text are unlikely on JSON OAuth responses)
            'Uncaught Error',
            'Uncaught TypeError',
        ];
        foreach ($fatalMarkers as $marker) {
            $this->assertStringNotContainsString(
                $marker,
                $body,
                "$context: response body contains '$marker' which suggests a PHP load-time failure. Body excerpt: "
                    . substr($body, 0, 500)
            );
        }
    }

    public function testDiscoveryOpenidConfigurationLoadsCleanly(): void
    {
        $response = $this->get('/.well-known/openid-configuration');
        $this->assertNoPhpFatal($response, '/.well-known/openid-configuration');
        $this->assertNotSame(500, $response['statusCode'], 'Unexpected 500 on openid-configuration. Body: ' . substr($response['body'], 0, 500));
        $this->assertJsonResponse($response);
        $this->assertJsonHasKey('issuer', $response);
    }

    /**
     * RFC 8414 authorization server metadata: same document as OIDC
     * discovery, on the path MCP clients (ChatGPT, ...) fetch first.
     * A 404 here is the exact bug that broke the ChatGPT connector.
     */
    public function testDiscoveryRfc8414MetadataLoadsCleanly(): void
    {
        $response = $this->get('/.well-known/oauth-authorization-server');
        $this->assertNoPhpFatal($response, '/.well-known/oauth-authorization-server');
        $this->assertNotSame(500, $response['statusCode'], 'Unexpected 500 on RFC 8414 metadata. Body: ' . substr($response['body'], 0, 500));
        $this->assertJsonResponse($response);
        $this->assertJsonHasKey('issuer', $response);
    }

    public function testDiscoveryJwksLoadsCleanly(): void
    {
        $response = $this->get('/.well-known/jwks.json');
        $this->assertNoPhpFatal($response, '/.well-known/jwks.json');
        $this->assertNotSame(500, $response['statusCode'], 'Unexpected 500 on jwks.json. Body: ' . substr($response['body'], 0, 500));
        $this->assertJsonResponse($response);
        $this->assertJsonHasKey('keys', $response);
    }

    /**
     * /oauth/token without credentials must respond with a 4xx JSON error
     * (invalid_request / unsupported_grant_type / invalid_client). The
     * exact status depends on parameter parsing order; we only care that
     * the controller LOADED and reached its body.
     */
    public function testOauthTokenEndpointReachableWithoutFatal(): void
    {
        $response = $this->post('/oauth/token', []);
        $this->assertNoPhpFatal($response, '/oauth/token');
        $this->assertGreaterThanOrEqual(400, $response['statusCode']);
        $this->assertLessThan(500, $response['statusCode'], 'Unexpected 5xx on /oauth/token. Body: ' . substr($response['body'], 0, 500));
    }

    /**
     * /oauth/userinfo without a Bearer must respond 401. Catches a
     * missing include in UserinfoController.
     */
    public function testOauthUserinfoReachableWithoutFatal(): void
    {
        $response = $this->get('/oauth/userinfo');
        $this->assertNoPhpFatal($response, '/oauth/userinfo');
        $this->assertNotSame(500, $response['statusCode'], 'Unexpected 500 on /oauth/userinfo. Body: ' . substr($response['body'], 0, 500));
    }

    /**
     * /oauth/revoke without a token still has to parse the request body
     * and reply 4xx; catches a missing include in RevocationController.
     */
    public function testOauthRevokeReachableWithoutFatal(): void
    {
        $response = $this->post('/oauth/revoke', []);
        $this->assertNoPhpFatal($response, '/oauth/revoke');
        $this->assertNotSame(500, $response['statusCode'], 'Unexpected 500 on /oauth/revoke. Body: ' . substr($response['body'], 0, 500));
    }

    /**
     * /oauth/authorize without parameters must reply 4xx (invalid_request
     * or similar); catches a missing include in AuthorizationController.
     */
    public function testOauthAuthorizeReachableWithoutFatal(): void
    {
        $response = $this->get('/oauth/authorize');
        $this->assertNoPhpFatal($response, '/oauth/authorize');
        $this->assertNotSame(500, $response['statusCode'], 'Unexpected 500 on /oauth/authorize. Body: ' . substr($response['body'], 0, 500));
    }

    /**
     * /login serves the OAuth2 login HTML page. Catches missing includes
     * in LoginController, broken templates, and (most importantly) a CSP
     * that would block the same-origin CSS / logo that the page references.
     */
    public function testLoginPageRendersHtmlWithFriendlyCsp(): void
    {
        $response = $this->get('/login');
        $this->assertNoPhpFatal($response, '/login');
        $this->assertSame(200, $response['statusCode'], 'Login page not 200. Body: ' . substr($response['body'], 0, 500));
        $this->assertHeaderContains('content-type', 'text/html', $response);

        // The page references /assets/css/smartauth.css and /assets/img/logo.svg
        // via plain same-origin URLs. The CSP must allow style-src 'self'
        // and img-src 'self' otherwise the browser refuses to fetch them.
        $this->assertArrayHasKey('content-security-policy', $response['headers']);
        $csp = $response['headers']['content-security-policy'] ?? '';
        $this->assertStringContainsString("style-src 'self'", $csp, "CSP missing style-src 'self': $csp");
        $this->assertStringContainsString("img-src 'self'", $csp, "CSP missing img-src 'self': $csp");
        $this->assertStringNotContainsString("default-src 'none'", $csp, "CSP still set to JSON-API tight default: $csp");

        $this->assertStringContainsString('<form', $response['body'], 'Login HTML body missing the login <form>');
        // Branded credits footer must be on every public HTML view, not
        // only the landing. Asserted here as a representative sample.
        $this->assertStringContainsString('CAP-REL', $response['body'], 'Login page missing the CAP-REL credit');
        $this->assertStringContainsString('Portail SSO', $response['body'], 'Login page missing the "Portail SSO" eyebrow');
    }

    /**
     * The default stylesheet must be reachable as a same-origin static
     * asset under /assets/css/. The smoke server is configured with
     * documentRoot = public/, mirroring the production vhost.
     */
    public function testLoginStylesheetIsReachable(): void
    {
        $response = $this->get('/assets/css/smartauth.css');
        $this->assertSame(200, $response['statusCode'], 'CSS not served. Body: ' . substr($response['body'], 0, 200));
        $this->assertHeaderContains('content-type', 'css', $response);
    }

    /**
     * The default logo must be reachable. We do NOT assert on the SVG
     * payload itself - shipping a different default logo is fine - but
     * the file must exist under public/assets/img/ and be served.
     */
    public function testLoginLogoIsReachable(): void
    {
        $response = $this->get('/assets/img/logo.svg');
        $this->assertSame(200, $response['statusCode'], 'Logo not served. Body: ' . substr($response['body'], 0, 200));
        $this->assertHeaderContains('content-type', 'image', $response);
    }

    /**
     * The root URL must serve the public landing HTML, not the JSON 404
     * fallback. It must include the 3 action cards (login is always
     * shown, register/account default to enabled) and link to /login,
     * /register and /account. Catches a missing LandingController
     * include, a broken template, or a regression in the / dispatch.
     */
    public function testLandingPageRendersThreeCards(): void
    {
        $response = $this->get('/');
        $this->assertNoPhpFatal($response, '/');
        $this->assertSame(200, $response['statusCode'], 'Landing not 200. Body: ' . substr($response['body'], 0, 500));
        $this->assertHeaderContains('content-type', 'text/html', $response);

        $body = $response['body'];
        $this->assertStringContainsString('Portail SSO', $body, 'Landing missing the "Portail SSO" eyebrow');
        $this->assertStringContainsString('Se connecter', $body, 'Landing missing the login card label');
        $this->assertStringContainsString('href="/login"', $body, 'Landing missing the /login link');
        $this->assertStringContainsString('Créer un compte', $body, 'Landing missing the register card label');
        $this->assertStringContainsString('href="/register"', $body, 'Landing missing the /register link');
        $this->assertStringContainsString('Mon compte', $body, 'Landing missing the account card label');
        $this->assertStringContainsString('href="/account"', $body, 'Landing missing the /account link');

        // Credits footer: must surface the CAP-REL brand, the AGPL
        // license, the public source-code repo and the OIDC discovery
        // link for devs.
        $this->assertStringContainsString('CAP-REL', $body, 'Landing missing the CAP-REL credit');
        $this->assertStringContainsString('cap-rel.fr', $body, 'Landing missing the CAP-REL link target');
        $this->assertStringContainsString('inligit.fr/cap-rel/dolibarr/plugin-smartauth', $body, 'Landing missing the source-code link');
        $this->assertStringContainsString('agpl-3.0', $body, 'Landing missing the AGPL link');
        $this->assertStringContainsString('/.well-known/openid-configuration', $body, 'Landing missing the OIDC discovery link');
    }

    /**
     * /forgot-password renders the email-entry HTML form. Catches a
     * missing dispatch in public/index.php, a missing template, or a
     * load-time failure in PasswordHtmlController.
     */
    public function testForgotPasswordRendersEmailForm(): void
    {
        $response = $this->get('/forgot-password');
        $this->assertNoPhpFatal($response, '/forgot-password');
        $this->assertSame(200, $response['statusCode'], 'Forgot-password not 200. Body: ' . substr($response['body'], 0, 500));
        $this->assertHeaderContains('content-type', 'text/html', $response);
        $this->assertStringContainsString('<form', $response['body'], 'Forgot-password HTML missing the <form>');
        $this->assertStringContainsString('name="email"', $response['body'], 'Forgot-password form missing email input');
        $this->assertStringContainsString('CAP-REL', $response['body'], 'Forgot-password missing the credits footer');
        $this->assertStringContainsString('Portail SSO', $response['body'], 'Forgot-password missing the eyebrow');
    }

    /**
     * POST /forgot-password with a valid-looking email. We do NOT assert
     * that an email actually goes out - that requires SMTP plumbing the
     * test environment doesn't have - but we DO assert that the request
     * reaches the controller's happy path without a PHP fatal. This
     * catches missing dol_include_once on classes only referenced inside
     * the POST body (SmartAuthLogger, EmailValidationToken, CMailFile,
     * ...) which the GET smoke alone never exercises.
     */
    public function testForgotPasswordPostNoFatal(): void
    {
        $form = $this->get('/forgot-password');
        $this->assertSame(1, preg_match('/name="csrf_token" value="([^"]+)"/', $form['body'], $m), 'Forgot-password form carries no CSRF token');
        $cookies = [];
        foreach ((array) ($form['headers']['set-cookie'] ?? []) as $setCookie) {
            $cookies[] = strtok($setCookie, ';');
        }
        $this->assertNotEmpty($cookies, 'GET /forgot-password did not open a session');

        $response = $this->post('/forgot-password', [
            'email' => 'unknown_' . uniqid() . '@example.test',
            'csrf_token' => html_entity_decode($m[1], ENT_QUOTES, 'UTF-8'),
        ], ['Cookie' => implode('; ', $cookies)]);
        $this->assertNoPhpFatal($response, 'POST /forgot-password');
        $this->assertSame(200, $response['statusCode'], 'POST /forgot-password not 200. Body: ' . substr($response['body'], 0, 500));
        $this->assertHeaderContains('content-type', 'text/html', $response);
        // The page must show the generic anti-enumeration confirmation
        // ("si un compte est associe a cette adresse..."), not the form.
        $this->assertStringContainsString('lien de réinitialisation', $response['body'], 'POST /forgot-password did not show the confirmation banner');
    }

    /**
     * A POST without the token of the form (a page of another site submitting
     * it) gets the same generic page, so it learns nothing, and no form.
     */
    public function testForgotPasswordPostWithoutCsrfTokenShowsTheGenericPage(): void
    {
        $response = $this->post('/forgot-password', ['email' => 'victim_' . uniqid() . '@example.test']);
        $this->assertNoPhpFatal($response, 'POST /forgot-password without token');
        $this->assertSame(200, $response['statusCode']);
        $this->assertStringContainsString('lien de réinitialisation', $response['body']);
        $this->assertStringNotContainsString('<form', $response['body'], 'the generic page shows no form');
    }

    /**
     * /reset-password renders the new-password HTML form, with the
     * token and email from the query string pre-filled in the form.
     */
    public function testResetPasswordRendersNewPasswordForm(): void
    {
        $response = $this->get('/reset-password?token=dummy123.4000000000&email=foo%40bar.fr');
        $this->assertNoPhpFatal($response, '/reset-password');
        $this->assertSame(200, $response['statusCode'], 'Reset-password not 200. Body: ' . substr($response['body'], 0, 500));
        $this->assertHeaderContains('content-type', 'text/html', $response);
        $this->assertStringContainsString('<form', $response['body'], 'Reset-password HTML missing the <form>');
        $this->assertStringContainsString('name="password"', $response['body'], 'Reset-password form missing password input');
        $this->assertStringContainsString('name="password_confirm"', $response['body'], 'Reset-password form missing password confirmation input');
        $this->assertStringContainsString('value="foo@bar.fr"', $response['body'], 'Reset-password form did not pre-fill email from the query string');
        $this->assertStringContainsString('value="dummy123.4000000000"', $response['body'], 'Reset-password form did not pre-fill token from the query string');
        $this->assertStringContainsString('CAP-REL', $response['body'], 'Reset-password missing the credits footer');
        $this->assertStringContainsString('Portail SSO', $response['body'], 'Reset-password missing the eyebrow');
    }

    /**
     * POST /reset-password with a syntactically valid but unknown token.
     * Exercises confirmReset() down to its rejection path - catches a
     * missing include in PasswordResetController's confirmReset code
     * that the GET smoke (which only renders the form) would not see.
     */
    public function testResetPasswordPostInvalidTokenNoFatal(): void
    {
        // Token format: <32hex>.<unix_timestamp_future>
        $token = str_repeat('a', 32) . '.' . (time() + 3600);
        $response = $this->post('/reset-password', [
            'token' => $token,
            'email' => 'unknown_' . uniqid() . '@example.test',
            'password' => 'AStrongP@ssw0rd123',
            'password_confirm' => 'AStrongP@ssw0rd123',
        ]);
        $this->assertNoPhpFatal($response, 'POST /reset-password (invalid token)');
        $this->assertSame(200, $response['statusCode'], 'POST /reset-password not 200. Body: ' . substr($response['body'], 0, 500));
    }

    /**
     * POST /login with empty credentials. We expect a 200 (form rendered
     * with an error alert) or a 4xx, but NOT a 500. Catches missing
     * includes in LoginController POST path.
     */
    public function testLoginPostNoFatal(): void
    {
        $response = $this->post('/login', [
            'username' => '',
            'password' => '',
            'csrf_token' => 'invalid',
        ]);
        $this->assertNoPhpFatal($response, 'POST /login');
        $this->assertLessThan(500, $response['statusCode'], 'POST /login 5xx. Body: ' . substr($response['body'], 0, 500));
    }

    /**
     * An internal Dolibarr user (usr:) signs in at the SSO door: the Dolibarr
     * backend SSO only accepts usr: subjects, so refusing them here would make
     * it unusable. A wrong password on the same login is still refused, which
     * proves the success is the credentials, not a permissive door.
     */
    public function testSsoLoginAdmitsInternalUser(): void
    {
        $login = 'ssointernal' . bin2hex(random_bytes(3));
        $password = 'Sso-Internal-' . bin2hex(random_bytes(6));

        $form = $this->get('/login');
        $this->assertSame(200, $form['statusCode']);

        $pdo = $this->pdo();
        $pdo->exec("INSERT INTO llx_user (entity, login, lastname, firstname, statut, datec, admin, pass_crypted)"
            . " VALUES (1, " . $pdo->quote($login) . ", 'Internal', 'Sso', 1, '2026-01-01 00:00:00', 0, "
            . $pdo->quote(password_hash($password, PASSWORD_BCRYPT)) . ")");

        $wrong = $this->postLoginForm($login, $password . 'x');
        $this->assertSame(302, $wrong['statusCode'], 'Body: ' . substr($wrong['body'], 0, 500));
        $this->assertStringContainsString('error=invalid_credentials', $wrong['headers']['location'] ?? '');

        $ok = $this->postLoginForm($login, $password);
        $this->assertSame(302, $ok['statusCode'], 'Body: ' . substr($ok['body'], 0, 500));
        $this->assertSame('/', $ok['headers']['location'] ?? '', 'internal user must be signed in, not sent back to /login');
    }

    /**
     * Submit the SSO login form in a fresh session (session cookie + CSRF
     * token read from GET /login).
     */
    private function postLoginForm(string $username, string $password): array
    {
        $form = $this->get('/login');
        $this->assertSame(1, preg_match('/name="csrf_token" value="([^"]+)"/', $form['body'], $m), 'CSRF token not found');
        $cookies = [];
        // The package client keeps one value per header name: the last Set-Cookie
        foreach ((array) ($form['headers']['set-cookie'] ?? []) as $setCookie) {
            $cookies[] = strtok($setCookie, ';');
        }
        $this->assertNotEmpty($cookies, 'GET /login did not open a session');

        return $this->post('/login', [
            'username' => $username,
            'password' => $password,
            'csrf_token' => html_entity_decode($m[1], ENT_QUOTES, 'UTF-8'),
        ], ['Cookie' => implode('; ', $cookies)]);
    }

    /**
     * POST /register with empty fields. We expect a 200 (form rendered
     * with field errors) or a 4xx, but NOT a 500. Catches missing
     * includes in RegisterController POST path (RegistrationService,
     * EmailValidationToken, ...).
     */
    public function testRegisterPostNoFatal(): void
    {
        $response = $this->post('/register', [
            'email' => '',
            'password' => '',
            'password_confirm' => '',
            'csrf_token' => 'invalid',
        ]);
        $this->assertNoPhpFatal($response, 'POST /register');
        $this->assertLessThan(500, $response['statusCode'], 'POST /register 5xx. Body: ' . substr($response['body'], 0, 500));
    }

    /**
     * POST /register/resend with an unknown email. Anti-enumeration
     * confirmation. Catches a missing include in the resend code path.
     */
    public function testRegisterResendPostNoFatal(): void
    {
        $response = $this->post('/register/resend', [
            'email' => 'unknown_' . uniqid() . '@example.test',
            'csrf_token' => 'invalid',
        ]);
        $this->assertNoPhpFatal($response, 'POST /register/resend');
        $this->assertLessThan(500, $response['statusCode'], 'POST /register/resend 5xx. Body: ' . substr($response['body'], 0, 500));
    }

    /**
     * GET /register/confirm with an invalid token. Exercises the confirm
     * code path. Catches missing includes that only surface on the
     * confirm code path (EmailValidationToken, ...).
     */
    public function testRegisterConfirmGetNoFatal(): void
    {
        $response = $this->get('/register/confirm?token=' . urlencode(str_repeat('a', 32) . '.' . (time() + 3600)));
        $this->assertNoPhpFatal($response, 'GET /register/confirm');
        $this->assertLessThan(500, $response['statusCode'], 'GET /register/confirm 5xx. Body: ' . substr($response['body'], 0, 500));
    }

    /**
     * GET /logout when not authenticated. The current implementation
     * clears the session and 302-redirects (default target /login).
     * Catches missing includes in SessionManager / RouteController used
     * in the redirect-target validation.
     */
    public function testLogoutGetNoFatal(): void
    {
        $response = $this->get('/logout');
        $this->assertNoPhpFatal($response, 'GET /logout');
        $this->assertSame(302, $response['statusCode'], 'GET /logout expected 302 redirect. Body: ' . substr($response['body'], 0, 500));
    }

    /**
     * Browsers drop tabs and newlines from a URL before following it, so
     * "/<TAB>/evil.com" becomes the protocol-relative "//evil.com".
     *
     * @dataProvider unsafeLogoutRedirectProvider
     */
    public function testLogoutRefusesRedirectsBrowsersTurnExternal(string $redirect): void
    {
        $response = $this->get('/logout?redirect=' . rawurlencode($redirect));

        $this->assertSame(302, $response['statusCode']);
        $this->assertSame('/', $response['headers']['location'] ?? null, 'Unsafe redirect target accepted: ' . json_encode($redirect));
    }

    /**
     * @return array<string,array{0:string}>
     */
    public function unsafeLogoutRedirectProvider(): array
    {
        return [
            'tab'       => ["/\t/evil.example"],
            'newline'   => ["/\n/evil.example"],
            'cr'        => ["/\r/evil.example"],
            'space'     => ["/ /evil.example"],
        ];
    }

    /**
     * GET /account when not authenticated. Should either redirect to
     * /login or render a friendly error - never 5xx. Catches missing
     * includes in AccountController.
     */
    public function testAccountGetAnonymousNoFatal(): void
    {
        $response = $this->get('/account');
        $this->assertNoPhpFatal($response, 'GET /account');
        $this->assertLessThan(500, $response['statusCode'], 'GET /account 5xx. Body: ' . substr($response['body'], 0, 500));
    }

    /**
     * POST /lookup-by-email with an unknown address. Always rendered as
     * the anti-enumeration confirmation page. Catches missing includes
     * in the lookup path. (GET on this route returns 405 - POST-only.)
     */
    public function testLookupByEmailPostNoFatal(): void
    {
        $response = $this->post('/lookup-by-email', [
            'email' => 'unknown_' . uniqid() . '@example.test',
            'csrf_token' => 'invalid',
        ]);
        $this->assertNoPhpFatal($response, 'POST /lookup-by-email');
        $this->assertLessThan(500, $response['statusCode'], 'POST /lookup-by-email 5xx. Body: ' . substr($response['body'], 0, 500));
    }

    /**
     * GET /email-alternative/confirm with an invalid token. Exercises
     * the confirm path of EmailAlternativeController.
     */
    public function testEmailAlternativeConfirmGetNoFatal(): void
    {
        $response = $this->get('/email-alternative/confirm?token=' . urlencode(str_repeat('a', 32) . '.' . (time() + 3600)));
        $this->assertNoPhpFatal($response, 'GET /email-alternative/confirm');
        $this->assertLessThan(500, $response['statusCode'], 'GET /email-alternative/confirm 5xx. Body: ' . substr($response['body'], 0, 500));
    }
}
