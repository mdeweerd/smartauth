<?php

/**
 * Lifetime of a token family (one device session, opened by a login or a QR
 * pairing), driven through refresh() against a real Dolibarr.
 *
 * The family age bounds the session, not the number of rotations: a PWA used
 * all day rotates its pair every hour, and a rotation count cap logged it out
 * after a few working days.
 */

namespace SmartAuth\Tests\IntegrationDolibarr;

use SmartAuth\Api\AuthController;
use SmartAuth\Api\SmartTokenConfig;
use ReflectionClass;

dol_include_once('/smartauth/api/AuthController.php');
dol_include_once('/smartauth/api/SmartTokenConfig.php');

class TokenFamilyLifetimeTest extends DolibarrRealTestCase
{
    /** @var array Backup of mutated $_SERVER keys. */
    private array $serverBackup = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->serverBackup = $_SERVER;

        global $smartAuthAppID, $smartAuthAppKey;
        $smartAuthAppID = 'test-app-id';
        $smartAuthAppKey = 'test-secret-key-for-jwt-signing-min-32-chars';

        $_SERVER['HTTP_X_DEVICEID'] = '21112222-3333-4444-8555-666677778888';
        $_SERVER['REMOTE_ADDR'] = '192.168.1.51';
    }

    protected function tearDown(): void
    {
        global $conf;
        unset($conf->global->SMARTAUTH_TOKEN_FAMILY_MAX_DAYS);
        $_SERVER = $this->serverBackup;
        parent::tearDown();
    }

    /**
     * Open a family aged $ageDays and issue its first pair, already rotated
     * $refreshCount times.
     *
     * @return array{0: int, 1: string} Family id and refresh token
     */
    private function openFamily(int $ageDays, int $refreshCount = 0): array
    {
        $controller = new AuthController();
        $ref = new ReflectionClass($controller);

        $createFamily = $ref->getMethod('_createTokenFamily');
        $createFamily->setAccessible(true);
        $familyId = (int) $createFamily->invoke($controller, $this->testUser->id);
        $this->assertGreaterThan(0, $familyId, 'precondition: family created');

        $this->db->query('UPDATE ' . MAIN_DB_PREFIX . 'smartauth_token_family'
            . ' SET created_at = ' . (time() - $ageDays * 86400)
            . ' WHERE rowid = ' . $familyId);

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
            $deviceId,
            '',
            $refreshCount
        );
        $this->assertNotEmpty($tokens['refresh_token'], 'precondition: refresh token issued');

        return [$familyId, $tokens['refresh_token']];
    }

    private function refresh(string $refreshToken): array
    {
        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $refreshToken;
        return (new AuthController())->refresh();
    }

    private function familyRevoked(int $familyId): bool
    {
        $resql = $this->db->query('SELECT revoked FROM ' . MAIN_DB_PREFIX . 'smartauth_token_family'
            . ' WHERE rowid = ' . $familyId);
        return (bool) $this->db->fetch_object($resql)->revoked;
    }

    public function testRefreshIsRefusedOnceTheFamilyIsOlderThanItsLifetime(): void
    {
        [$familyId, $refreshToken] = $this->openFamily(SmartTokenConfig::FAMILY_MAX_LIFETIME_DAYS + 1);

        $resp = $this->refresh($refreshToken);

        $this->assertSame(401, $resp[1]);
        $this->assertSame('Session expired. Please login again.', $resp[0]['error']);
        $this->assertTrue($this->familyRevoked($familyId), 'an expired family is closed for good');
    }

    public function testManyRotationsWithinTheLifetimeKeepTheSession(): void
    {
        // 100 rotations used to force a login: about ten working days of a
        // PWA refreshing every hour.
        [$familyId, $refreshToken] = $this->openFamily(SmartTokenConfig::FAMILY_MAX_LIFETIME_DAYS - 1, 500);

        $resp = $this->refresh($refreshToken);

        $this->assertSame(200, $resp[1], json_encode($resp[0]));
        $this->assertNotEmpty($resp[0]['access_token']);
        $this->assertFalse($this->familyRevoked($familyId));

        // The access token the rotation issued, rotation count 501, is accepted.
        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $resp[0]['access_token'];
        $decoded = AuthController::check();
        $this->assertSame(501, (int) $decoded->refresh_count);
    }

    public function testTheLifetimeFollowsTheConstant(): void
    {
        global $conf;
        $conf->global->SMARTAUTH_TOKEN_FAMILY_MAX_DAYS = 10;

        [$familyId, $refreshToken] = $this->openFamily(11);

        $resp = $this->refresh($refreshToken);

        $this->assertSame(401, $resp[1]);
        $this->assertTrue($this->familyRevoked($familyId));
    }

    public function testZeroLeavesTheFamilyUnbounded(): void
    {
        global $conf;
        $conf->global->SMARTAUTH_TOKEN_FAMILY_MAX_DAYS = 0;

        [$familyId, $refreshToken] = $this->openFamily(400);

        $resp = $this->refresh($refreshToken);

        $this->assertSame(200, $resp[1], json_encode($resp[0]));
        $this->assertFalse($this->familyRevoked($familyId));
    }
}
