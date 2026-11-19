<?php

/**
 * QR pairing of a device for another user (an admin with the "pairforothers"
 * permission pairing a technician's device from his user card), and the
 * notices that tell the user's other devices about it.
 *
 * Covers:
 *   - the tokens are issued for the user the device is paired for, and the
 *     pairing records who generated it and which device got the session;
 *   - a user pairing his own device records no initiator and leaves no notice;
 *   - the notice is listed on the user's other devices, never on the device
 *     just paired, and disappears once acknowledged;
 *   - only the user himself may acknowledge it;
 *   - the purge of old pairings keeps the devices paired by someone else.
 *
 * @covers \SmartAuth\Api\QrPairController
 * @covers \SmartAuth\Api\Account\DeviceNoticeController
 * @covers \SmartAuthQrPairing
 */

namespace SmartAuth\Tests\IntegrationDolibarr;

require_once __DIR__ . '/../../../api/QrPairController.php';
require_once __DIR__ . '/../../../api/AuthController.php';
require_once __DIR__ . '/../../../api/Account/DeviceNoticeController.php';
require_once __DIR__ . '/../../../class/smartauthqrpairing.class.php';

use SmartAuth\Api\Account\DeviceNoticeController;
use SmartAuth\Api\AuthController;
use SmartAuth\Api\QrPairController;
use SmartAuthQrPairing;

class QrPairForOtherUserTest extends DolibarrRealTestCase
{
    private const NEW_DEVICE_UUID = '11111111-1111-4111-8111-111111111111';
    private const OTHER_DEVICE_UUID = '22222222-2222-4222-8222-222222222222';

    /** @var QrPairController */
    private $controller;

    /** @var SmartAuthQrPairing */
    private $repo;

    /** @var int Admin generating the QR (user 1) */
    private $adminUserId = 1;

    /** @var \User Technician the device is paired for */
    private $technician;

    protected function setUp(): void
    {
        parent::setUp();

        global $smartAuthAppID, $smartAuthAppKey, $conf;
        $smartAuthAppID = 'test-app-id';
        $smartAuthAppKey = 'test-secret-key-for-jwt-signing-min-32-chars';
        $conf->entity = 1;

        $_SERVER['REMOTE_ADDR'] = '203.0.113.20';
        $_SERVER['HTTP_USER_AGENT'] = 'phpunit/qrpair-for-other';

        $this->repo = new SmartAuthQrPairing($this->db);
        $this->controller = new QrPairController($this->db, $this->repo, new AuthController());
        $this->technician = $this->createTestUser(['login' => 'tech_' . uniqid(), 'firstname' => 'Paul', 'lastname' => 'Tech']);
    }

    protected function tearDown(): void
    {
        unset($_SERVER['REMOTE_ADDR'], $_SERVER['HTTP_USER_AGENT'], $_SERVER['HTTP_X_DEVICEID']);
        parent::tearDown();
    }

    /**
     * Run the mobile side of a pairing up to the session: claim, desk
     * confirmation, poll from the device $deviceUuid.
     *
     * @return array{0: array<string, mixed>, 1: int} poll result
     */
    private function pairDevice(int $fkUser, ?int $fkUserInitiator, string $deviceUuid, string $deviceLabel): array
    {
        $pairingId = SmartAuthQrPairing::generatePairingId();
        $rowid = $this->repo->createPending($pairingId, $fkUser, '198.51.100.7', 1, $fkUserInitiator);
        $this->assertGreaterThan(0, $rowid);
        $claim = $this->controller->claim(['pairing_id' => $pairingId, 'device_label' => $deviceLabel]);
        $this->assertSame(200, $claim[1]);
        $this->assertTrue($this->repo->markConfirmed($rowid, $fkUser));
        $_SERVER['HTTP_X_DEVICEID'] = $deviceUuid;
        $result = $this->controller->poll(['pairing_id' => $pairingId, 'claim_token' => $claim[0]['claim_token']]);
        unset($_SERVER['HTTP_X_DEVICEID']);
        $result[0]['rowid'] = $rowid;
        return $result;
    }

    /**
     * Notices listed for the technician, as asked by the device $deviceUuid.
     *
     * @return list<array<string, mixed>>
     */
    private function noticesSeenFrom(string $deviceUuid): array
    {
        $_SERVER['HTTP_X_DEVICEID'] = $deviceUuid;
        $result = (new DeviceNoticeController($this->db))->index(['user_id' => (int) $this->technician->id, 'entity' => 1]);
        unset($_SERVER['HTTP_X_DEVICEID']);
        $this->assertSame(200, $result[1]);
        return $result[0]['notices'];
    }

    public function testPairingForAnotherUserIssuesHisTokensAndRecordsTheDevice(): void
    {
        $result = $this->pairDevice((int) $this->technician->id, $this->adminUserId, self::NEW_DEVICE_UUID, 'Tablette atelier');

        $this->assertSame(200, $result[1]);
        $this->assertSame(SmartAuthQrPairing::STATUS_CONSUMED, $result[0]['status']);
        $this->assertNotEmpty($result[0]['access_token']);
        $this->assertSame((int) $this->technician->id, $result[0]['userid'], 'the session is the technician\'s, not the admin\'s');

        $row = $this->repo->findByPairingId($this->pairingIdOf($result[0]['rowid']), 1);
        $this->assertSame($this->adminUserId, $row['fk_user_initiator']);
        $this->assertSame(hash('sha256', self::NEW_DEVICE_UUID), $row['device_uuid_hash']);
    }

    public function testOwnPairingRecordsNoInitiatorAndLeavesNoNotice(): void
    {
        $techId = (int) $this->technician->id;
        $result = $this->pairDevice($techId, $techId, self::NEW_DEVICE_UUID, 'Mon téléphone');

        $row = $this->repo->findByPairingId($this->pairingIdOf($result[0]['rowid']), 1);
        $this->assertNull($row['fk_user_initiator']);
        $this->assertSame([], $this->noticesSeenFrom(self::OTHER_DEVICE_UUID));
    }

    public function testNoticeIsListedOnTheOtherDevicesOnly(): void
    {
        $this->pairDevice((int) $this->technician->id, $this->adminUserId, self::NEW_DEVICE_UUID, 'Tablette atelier');

        $notices = $this->noticesSeenFrom(self::OTHER_DEVICE_UUID);
        $this->assertCount(1, $notices);
        $this->assertSame('Tablette atelier', $notices[0]['device_label']);
        $admin = new \User($this->db);
        $admin->fetch($this->adminUserId);
        $this->assertSame(trim($admin->firstname . ' ' . $admin->lastname) ?: $admin->login, $notices[0]['paired_by']);
        $this->assertIsInt($notices[0]['paired_at']);

        $this->assertSame([], $this->noticesSeenFrom(self::NEW_DEVICE_UUID), 'the device just paired is not told about itself');
    }

    public function testOnlyTheUserHimselfAcknowledgesHisNotice(): void
    {
        $this->pairDevice((int) $this->technician->id, $this->adminUserId, self::NEW_DEVICE_UUID, 'Tablette atelier');
        $noticeId = $this->noticesSeenFrom(self::OTHER_DEVICE_UUID)[0]['id'];
        $controller = new DeviceNoticeController($this->db);

        $foreign = $controller->acknowledge(['user_id' => $this->adminUserId, 'entity' => 1, 'id' => $noticeId]);
        $this->assertSame(404, $foreign[1], 'someone else cannot acknowledge the notice');
        $this->assertCount(1, $this->noticesSeenFrom(self::OTHER_DEVICE_UUID));

        $own = $controller->acknowledge(['user_id' => (int) $this->technician->id, 'entity' => 1, 'id' => $noticeId]);
        $this->assertSame([['ok' => true], 200], $own);
        $this->assertSame([], $this->noticesSeenFrom(self::OTHER_DEVICE_UUID));

        $again = $controller->acknowledge(['user_id' => (int) $this->technician->id, 'entity' => 1, 'id' => $noticeId]);
        $this->assertSame(404, $again[1]);
    }

    public function testPurgeKeepsTheDevicesPairedBySomeoneElse(): void
    {
        $techId = (int) $this->technician->id;
        $pairedByAdmin = $this->pairDevice($techId, $this->adminUserId, self::NEW_DEVICE_UUID, 'Tablette atelier')[0]['rowid'];
        $pairedByHimself = $this->pairDevice($techId, null, self::OTHER_DEVICE_UUID, 'Mon téléphone')[0]['rowid'];
        $this->db->query("UPDATE " . MAIN_DB_PREFIX . "smartauth_qr_pairings SET datec = '" . $this->db->idate(dol_now() - 30 * 86400) . "'"
            . " WHERE rowid IN (" . ((int) $pairedByAdmin) . "," . ((int) $pairedByHimself) . ")");

        $this->assertGreaterThanOrEqual(1, $this->repo->deleteOld());

        $this->assertSame(1, $this->getTableCount('smartauth_qr_pairings', ['rowid' => $pairedByAdmin]), 'kept: trace and pending notice');
        $this->assertSame(0, $this->getTableCount('smartauth_qr_pairings', ['rowid' => $pairedByHimself]));
    }

    /**
     * pairing_id of a pairing row.
     */
    private function pairingIdOf(int $rowid): string
    {
        $resql = $this->db->query("SELECT pairing_id FROM " . MAIN_DB_PREFIX . "smartauth_qr_pairings WHERE rowid = " . $rowid);
        $obj = $resql ? $this->db->fetch_object($resql) : null;
        return $obj ? (string) $obj->pairing_id : '';
    }
}
