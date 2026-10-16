<?php

namespace SmartAuth\Tests\IntegrationDolibarr;

/**
 * End-to-end run of the SSO login handler of the Dolibarr back office
 * (core/login/functions_smartauthoauth.php) against a real HTTP OpenID
 * provider: availability probe, code exchange with PKCE, userinfo, then the
 * acceptance rules on the returned subject.
 *
 * The provider is test/fixtures/fake_idp.php under `php -S`; it refuses any
 * token request whose code, verifier, client or redirect_uri differ from what
 * the test expects, so a wrong callback URL fails here too.
 *
 * The first leg (redirect to /authorize) ends with exit() and is not run
 * in-process; its URL building is covered by OAuthBackendCallbackTest.
 *
 * Copyright (c) 2026 Eric Seigne <eric.seigne@cap-rel.fr>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Affero General Public License as
 * published by the Free Software Foundation, either version 3 of the
 * License, or (at your option) any later version.
 *
 * @coversNothing
 */
class OAuthBackendLoginFlowTest extends DolibarrRealTestCase
{
    /** @var int|null */
    private static $serverPid = null;

    /** @var int */
    private static $port = 0;

    /** @var string */
    private static $stateFile = '';

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        // Window of the project (capdoc:PORTS.md), base + 1: the integration
        // suite runs no other server. Never searched, never hardcoded.
        $port = \CapRel\DolibarrModuleTests\Config\ModuleConfig::current()->port(1);
        if (@fsockopen('127.0.0.1', $port, $errno, $errstr, 0.1)) {
            throw new \RuntimeException('Port ' . $port . ' of the fake IdP is already in use');
        }
        self::$port = $port;
        self::$stateFile = sys_get_temp_dir() . '/smartauth_fake_idp_' . $port . '.json';
        $log = sys_get_temp_dir() . '/smartauth_fake_idp_' . $port . '.log';

        $command = sprintf(
            'FAKE_IDP_STATE=%s php -S 127.0.0.1:%d %s > %s 2>&1 & echo $!',
            escapeshellarg(self::$stateFile),
            $port,
            escapeshellarg(dirname(__DIR__, 2) . '/fixtures/fake_idp.php'),
            escapeshellarg($log)
        );
        $output = array();
        exec($command, $output);
        self::$serverPid = (int) ($output[0] ?? 0);
        for ($i = 0; $i < 50; $i++) {
            $socket = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.1);
            if ($socket) {
                fclose($socket);
                return;
            }
            usleep(100000);
        }
        throw new \RuntimeException('Fake IdP did not start, see ' . $log);
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$serverPid) {
            exec('kill ' . self::$serverPid . ' 2>/dev/null');
            self::$serverPid = null;
        }
        @unlink(self::$stateFile);
        parent::tearDownAfterClass();
    }

    protected function setUp(): void
    {
        global $conf;

        parent::setUp();
        require_once dirname(__DIR__, 3) . '/core/login/functions_smartauthoauth.php';

        $conf->global->SMARTAUTH_OAUTH_ISSUER = 'http://127.0.0.1:' . self::$port;
        $conf->global->SMARTAUTH_OAUTH_CLIENT_ID = 'dolibarr-erp';
        unset($conf->global->SMARTAUTH_OAUTH_BYPASS, $conf->global->SMARTAUTH_OAUTH_CLIENT_SECRET);
        $_SERVER['HTTP_HOST'] = 'erp.example.test';
    }

    protected function tearDown(): void
    {
        global $conf;

        unset($conf->global->SMARTAUTH_OAUTH_ISSUER, $conf->global->SMARTAUTH_OAUTH_CLIENT_ID);
        $_GET = array();
        $_SESSION = array();
        parent::tearDown();
    }

    /**
     * Put the handler in the state it is in when the IdP redirects back.
     */
    private function arriveFromTheIdp(string $sub, string $returnedState = 'state-1'): void
    {
        $_SESSION = array('smartauth_state' => 'state-1', 'smartauth_code_verifier' => 'verifier-1');
        $_GET = array('code' => 'code-1', 'state' => $returnedState, 'afteroauthloginreturn' => '1');
        file_put_contents(self::$stateFile, json_encode(array(
            'code' => 'code-1',
            'code_verifier' => 'verifier-1',
            'client_id' => 'dolibarr-erp',
            'redirect_uri' => smartauth_get_callback_url(),
            'sub' => $sub,
        )));
    }

    public function testAnActiveInternalUserIsSignedIn(): void
    {
        $this->arriveFromTheIdp('usr:' . (int) $this->testUser->id);

        $user = check_user_password_smartauthoauth('', '', 1);

        $this->assertIsObject($user, 'The SSO callback must sign the user in');
        $this->assertSame((int) $this->testUser->id, (int) $user->id);
        $this->assertSame('fake-access-token', $_SESSION['smartauth_access_token'] ?? null);
        $this->assertArrayNotHasKey('smartauth_state', $_SESSION, 'The one-time state must be consumed');
    }

    public function testAForgedStateIsRefused(): void
    {
        $this->arriveFromTheIdp('usr:' . (int) $this->testUser->id, 'forged-state');

        $this->assertFalse(check_user_password_smartauthoauth('', '', 1));
    }

    public function testAPortalAccountCannotSignInToTheBackOffice(): void
    {
        $this->arriveFromTheIdp('acc:42');

        $this->assertFalse(check_user_password_smartauthoauth('', '', 1));
    }

    public function testADisabledUserIsRefused(): void
    {
        // A dedicated user: the shared test user is the admin of the database.
        $disabled = $this->createTestUser(['login' => 'sso_disabled_' . uniqid()]);
        $this->db->query("UPDATE " . MAIN_DB_PREFIX . "user SET statut = 0 WHERE rowid = " . (int) $disabled->id);
        $this->arriveFromTheIdp('usr:' . (int) $disabled->id);

        $this->assertFalse(check_user_password_smartauthoauth('', '', 1));
    }

    public function testAnUnreachableIdpHandsOverToTheNextHandler(): void
    {
        global $conf;

        $conf->global->SMARTAUTH_OAUTH_ISSUER = 'http://127.0.0.1:1';
        $this->arriveFromTheIdp('usr:' . (int) $this->testUser->id);

        $this->assertFalse(check_user_password_smartauthoauth('', '', 1));
    }
}
