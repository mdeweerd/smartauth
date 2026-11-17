<?php

/**
 * HTTP functional tests for /register (Lot 5 of the SSO spec).
 *
 * Runs against the PHP built-in server with the dolibarr-integration-sqlite
 * bootstrap. Validates:
 *   - GET /register renders the form HTML
 *   - GET /register?client_id=... injects branding (client name) when
 *     a known OAuth2 client is passed
 *   - POST /register without a CSRF token (cookie-less request) is
 *     rejected and re-renders the form with an error
 *
 * @covers \SmartAuth\Api\Account\RegisterController
 */

namespace SmartAuth\Tests\Http;

class RegisterHttpTest extends ApiHttpTestCase
{
    /**
     * Client primary key created in setUpBeforeClass and reused in tests.
     * @var int|null
     */
    private static ?int $brandedClientPk = null;

    /**
     * Public client_id of the branded test client.
     * @var string
     */
    private static string $brandedClientId = '';

    /**
     * Branded display name used for assertion.
     */
    private const BRANDED_CLIENT_NAME = 'CapTodo Test Branding';

    /**
     * Seed a branded OAuth client via the test-only /_test/seed-oauth-client
     * route so the /register branding test has a real client to point at.
     * The seed runs within the same PHP server process so it shares the
     * RAM-mapped SQLite database used by the live HTTP requests.
     */
    public function seedBrandedClient(): void
    {
        if (self::$brandedClientPk !== null) {
            return;
        }
        self::$brandedClientId = 'branded-' . substr(bin2hex(random_bytes(4)), 0, 8);
        $url = '/_test/seed-oauth-client?client_id=' . urlencode(self::$brandedClientId)
            . '&name=' . urlencode(self::BRANDED_CLIENT_NAME);
        $response = $this->get($url);
        if ($response['statusCode'] === 200 && isset($response['json']['client_pk'])) {
            self::$brandedClientPk = (int) $response['json']['client_pk'];
        } else {
            self::$brandedClientPk = -1;
        }
    }

    public function testGetRegisterReturnsHtmlForm(): void
    {
        $response = $this->get('/register');

        $this->assertStatusCode(200, $response);
        $this->assertHeaderContains('content-type', 'text/html', $response);
        $this->assertBodyContains('Créer un compte', $response);
        $this->assertBodyContains('name="email"', $response);
        $this->assertStringNotContainsString('name="password"', $response['body'], 'the password is chosen on confirmation, not here');
        $this->assertBodyContains('name="csrf_token"', $response);
        $this->assertBodyContains('action="/register"', $response);
    }

    public function testGetRegisterWithUnknownClientFallsBackToGenericBranding(): void
    {
        $response = $this->get('/register?client_id=does-not-exist');

        $this->assertStatusCode(200, $response);
        $this->assertBodyContains('Créer un compte', $response);
        // No branded client name should appear
        $this->assertStringNotContainsString(self::BRANDED_CLIENT_NAME, $response['body']);
    }

    public function testGetRegisterWithKnownClientShowsBrandingName(): void
    {
        $this->seedBrandedClient();
        $this->assertNotNull(self::$brandedClientPk, 'seed must run');
        $this->assertGreaterThan(0, self::$brandedClientPk, 'Seed must succeed (got: ' . var_export(self::$brandedClientPk, true) . ')');

        $response = $this->get('/register?client_id=' . self::$brandedClientId);

        $this->assertStatusCode(200, $response);
        // The hidden client_id field must reflect the requested client
        $this->assertBodyContains('value="' . self::$brandedClientId . '"', $response);
        $this->assertBodyContains(self::BRANDED_CLIENT_NAME, $response);
    }

    public function testPostRegisterWithoutCsrfTokenIsRejected(): void
    {
        // Cookieless POST -> the server has no session-stored CSRF token,
        // so any submitted CSRF must fail to validate. The form is rendered
        // again with the global error message instead of creating an account.
        $response = $this->post('/register', [
            'email' => 'csrftest_' . uniqid() . '@example.com',
            'firstname' => 'Csrf',
            'lastname' => 'Test',
            'accept_cgu' => '1',
            'csrf_token' => 'forged-token',
        ], [
            'Content-Type' => 'application/x-www-form-urlencoded',
        ]);

        $this->assertStatusCode(200, $response);
        $this->assertBodyContains('Session expirée', $response);
        // Should NOT redirect to /register/sent equivalent (i.e. NOT show
        // the "verify your inbox" success page).
        $this->assertStringNotContainsString('Verifiez votre boite mail', $response['body']);
    }

    /**
     * Opening the link of the confirmation mail shows the password form and
     * changes nothing (a mail scanner opening it activates nothing); the
     * account is activated with the password posted from that form only.
     */
    public function testConfirmationLinkAsksThePasswordThenActivates(): void
    {
        $seed = $this->get('/_test/seed-register-token');
        $this->assertSame(200, $seed['statusCode'], substr($seed['body'], 0, 300));
        $accountId = (int) $seed['json']['account_id'];
        $token = (string) $seed['json']['token'];

        $form = $this->get('/register/confirm?token=' . urlencode($token));
        $this->assertStatusCode(200, $form);
        $this->assertBodyContains('name="password"', $form);
        $this->assertBodyContains('action="/register/confirm"', $form);
        $this->assertSame(['status' => 0, 'has_password' => false], $this->get('/_test/account-state?id=' . $accountId)['json'], 'opening the link activates nothing');

        $this->assertSame(1, preg_match('/name="csrf_token" value="([^"]+)"/', $form['body'], $m), 'CSRF token not found');
        $cookies = [];
        foreach ((array) ($form['headers']['set-cookie'] ?? []) as $setCookie) {
            $cookies[] = strtok($setCookie, ';');
        }
        $headers = ['Content-Type' => 'application/x-www-form-urlencoded', 'Cookie' => implode('; ', $cookies)];

        $weak = $this->post('/register/confirm', [
            'token' => $token,
            'csrf_token' => html_entity_decode($m[1], ENT_QUOTES, 'UTF-8'),
            'password' => 'short',
            'password_confirm' => 'short',
        ], $headers);
        $this->assertStatusCode(200, $weak);
        $this->assertBodyContains('Mot de passe trop faible', $weak);
        $this->assertSame(0, $this->get('/_test/account-state?id=' . $accountId)['json']['status']);

        $this->assertSame(1, preg_match('/name="csrf_token" value="([^"]+)"/', $weak['body'], $m2));
        $done = $this->post('/register/confirm', [
            'token' => $token,
            'csrf_token' => html_entity_decode($m2[1], ENT_QUOTES, 'UTF-8'),
            'password' => 'Chosen1Password!',
            'password_confirm' => 'Chosen1Password!',
        ], $headers);
        $this->assertStatusCode(200, $done);
        $this->assertBodyContains('Compte activé', $done);
        $this->assertSame(['status' => 1, 'has_password' => true], $this->get('/_test/account-state?id=' . $accountId)['json']);
    }

    /**
     * Without the token of the form (a page of another site posting it), the
     * account is not activated.
     */
    public function testConfirmationPostWithoutCsrfTokenActivatesNothing(): void
    {
        $seed = $this->get('/_test/seed-register-token');
        $accountId = (int) $seed['json']['account_id'];

        $response = $this->post('/register/confirm', [
            'token' => (string) $seed['json']['token'],
            'csrf_token' => 'forged',
            'password' => 'Chosen1Password!',
            'password_confirm' => 'Chosen1Password!',
        ], ['Content-Type' => 'application/x-www-form-urlencoded']);

        $this->assertStatusCode(200, $response);
        $this->assertBodyContains('Session expirée', $response);
        $this->assertSame(['status' => 0, 'has_password' => false], $this->get('/_test/account-state?id=' . $accountId)['json']);
    }
}
