<?php

/**
 * A refresh refused once its token is authenticated (a reused refresh token
 * that revokes the family, a session past its lifetime) is logged on that
 * token and its user, so it shows in the user's SmartAuth tab instead of an
 * anonymous line.
 */

namespace SmartAuth\Tests\IntegrationDolibarr;

use SmartAuth\Api\AuthController;
use SmartAuth\Api\RouteController;
use ReflectionClass;

dol_include_once('/smartauth/api/AuthController.php');
dol_include_once('/smartauth/api/RouteController.php');

class RefreshRefusalLogTest extends DolibarrRealTestCase
{
    /** @var array Backup of mutated $_SERVER keys. */
    private array $serverBackup = [];

    protected function setUp(): void
    {
        global $conf, $smartAuthAppID, $smartAuthAppKey;

        parent::setUp();
        $this->serverBackup = $_SERVER;
        $smartAuthAppID = 'test-app-id';
        $smartAuthAppKey = 'test-secret-key-for-jwt-signing-min-32-chars';
        $_SERVER['HTTP_X_DEVICEID'] = '31112222-3333-4444-8555-666677778888';
        $_SERVER['REMOTE_ADDR'] = '192.168.1.52';

        $conf->global->SMARTAUTH_COLLECT_LOGS = 1;
        $this->db->query("DELETE FROM " . MAIN_DB_PREFIX . "smartauth_logs");
        RouteController::resetRequestLog();
    }

    protected function tearDown(): void
    {
        global $conf;

        unset(
            $conf->global->SMARTAUTH_COLLECT_LOGS,
            $conf->global->SMARTAUTH_TOKEN_FAMILY_MAX_DAYS,
            $conf->global->SMARTAUTH_REFRESH_RACE_WINDOW,
            $conf->global->SMARTAUTH_REFRESH_RECOVERY_WINDOW
        );
        RouteController::resetRequestLog();
        $_SERVER = $this->serverBackup;
        parent::tearDown();
    }

    /**
     * @return array{0: int, 1: string} Family id and refresh token
     */
    private function openSession(): array
    {
        $controller = new AuthController();
        $ref = new ReflectionClass($controller);

        $createFamily = $ref->getMethod('_createTokenFamily');
        $createFamily->setAccessible(true);
        $familyId = (int) $createFamily->invoke($controller, $this->testUser->id);

        $createDevice = $ref->getMethod('_createDeviceIdIfNeeded');
        $createDevice->setAccessible(true);
        $deviceId = $createDevice->invoke($controller, $this->testUser->id);

        $genPair = $ref->getMethod('_generateTokenPair');
        $genPair->setAccessible(true);
        $tokens = $genPair->invoke(
            $controller,
            'user',
            $this->testUser->id,
            $this->testUser->id,
            $this->testUser->login,
            1,
            $familyId,
            $deviceId
        );
        $this->assertNotEmpty($tokens['refresh_token'], 'precondition: refresh token issued');
        // The pair was issued outside of a request: start the request clean.
        RouteController::resetRequestLog();

        return [$familyId, $tokens['refresh_token']];
    }

    /**
     * Run refresh() and log its response as the router does for a public
     * route: no token id, no user.
     */
    private function refreshAndLog(string $refreshToken): array
    {
        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $refreshToken;
        $resp = (new AuthController())->refresh();
        RouteController::insertLogs(null, $resp[1], $resp[0], 1, '', array('user_id' => null));
        RouteController::resetRequestLog();

        return $resp;
    }

    /**
     * @return object The last log line
     */
    private function lastLine()
    {
        $resql = $this->db->query("SELECT fk_key, fk_user, http_status, message FROM " . MAIN_DB_PREFIX . "smartauth_logs"
            . " ORDER BY rowid DESC");
        $this->assertNotFalse($resql, $this->db->lasterror());
        $line = $this->db->fetch_object($resql);
        $this->assertIsObject($line, 'a log line was written');

        return $line;
    }

    public function testARefreshTokenReuseIsLoggedOnTheUserToken(): void
    {
        global $conf;
        // No grace: the second presentation is a reuse, not a retry.
        $conf->global->SMARTAUTH_REFRESH_RACE_WINDOW = 0;
        $conf->global->SMARTAUTH_REFRESH_RECOVERY_WINDOW = 0;

        [, $refreshToken] = $this->openSession();
        $this->assertSame(200, $this->refreshAndLog($refreshToken)[1], 'precondition: first rotation');

        $resp = $this->refreshAndLog($refreshToken);

        $this->assertSame(401, $resp[1]);
        $line = $this->lastLine();
        $this->assertSame(401, (int) $line->http_status);
        $this->assertSame((int) strtok($refreshToken, '|'), (int) $line->fk_key, 'the reused token');
        $this->assertSame((int) $this->testUser->id, (int) $line->fk_user);
        $this->assertSame($resp[0]['error'], $line->message);
    }

    public function testAnExpiredSessionIsLoggedOnTheUserToken(): void
    {
        global $conf;
        $conf->global->SMARTAUTH_TOKEN_FAMILY_MAX_DAYS = 10;

        [$familyId, $refreshToken] = $this->openSession();
        $this->db->query('UPDATE ' . MAIN_DB_PREFIX . 'smartauth_token_family'
            . ' SET created_at = ' . (time() - 11 * 86400) . ' WHERE rowid = ' . $familyId);

        $resp = $this->refreshAndLog($refreshToken);

        $this->assertSame(401, $resp[1]);
        $line = $this->lastLine();
        $this->assertSame((int) strtok($refreshToken, '|'), (int) $line->fk_key);
        $this->assertSame((int) $this->testUser->id, (int) $line->fk_user);
        $this->assertSame('Session expired. Please login again.', $line->message);
    }

    public function testASuccessfulRefreshIsLoggedOnTheAccessTokenItIssued(): void
    {
        [, $refreshToken] = $this->openSession();

        $resp = $this->refreshAndLog($refreshToken);

        $this->assertSame(200, $resp[1]);
        $this->assertSame((int) strtok($resp[0]['access_token'], '|'), (int) $this->lastLine()->fk_key);
    }
}
