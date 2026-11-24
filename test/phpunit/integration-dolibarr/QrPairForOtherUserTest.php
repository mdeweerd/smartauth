<?php

/**
 * QR pairing of a device for another user (an admin with the "pairforothers"
 * permission pairing a technician's device from his user card), and the
 * notices that tell the user's other devices about it.
 *
 * Covers:
 *   - the tokens are issued for the user the device is paired for, and the
 *     pairing records who generated it and which device got the session (its
 *     SmartAuth device, with or without an X-DeviceId header);
 *   - a user pairing his own device records no initiator and leaves no notice;
 *   - the notice is listed on the user's other devices, never on the device
 *     just paired, and disappears once acknowledged;
 *   - only the user himself may acknowledge it, from another device than the
 *     one just paired;
 *   - the device just paired cannot take over one of the user's devices;
 *   - the notice never shows an empty device or user name;
 *   - a superadmin is paired by a superadmin only (with multicompany: without
 *     it, Dolibarr makes every admin a superadmin, so the HTTP test cannot
 *     reach this case);
 *   - the purge of old pairings keeps the devices paired by someone else and
 *     erases their addresses.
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
        unset($_SERVER['REMOTE_ADDR'], $_SERVER['HTTP_USER_AGENT'], $_SERVER['HTTP_X_DEVICEID'], $_SERVER['HTTP_AUTHORIZATION']);
        parent::tearDown();
    }

    /**
     * Run the mobile side of a pairing up to the session: claim, desk
     * confirmation, poll from the device $deviceUuid (no X-DeviceId header
     * when null).
     *
     * @return array{0: array<string, mixed>, 1: int} poll result, with the
     *         pairing rowid and the device the tokens were issued for
     */
    private function pairDevice(int $fkUser, ?int $fkUserInitiator, ?string $deviceUuid, string $deviceLabel): array
    {
        $pairingId = SmartAuthQrPairing::generatePairingId();
        $rowid = $this->repo->createPending($pairingId, $fkUser, '198.51.100.7', 1, $fkUserInitiator);
        $this->assertGreaterThan(0, $rowid);
        $claim = $this->controller->claim(['pairing_id' => $pairingId, 'device_label' => $deviceLabel]);
        $this->assertSame(200, $claim[1]);
        $this->assertTrue($this->repo->markConfirmed($rowid, $fkUser));
        if ($deviceUuid !== null) {
            $_SERVER['HTTP_X_DEVICEID'] = $deviceUuid;
        }
        $result = $this->controller->poll(['pairing_id' => $pairingId, 'claim_token' => $claim[0]['claim_token']]);
        unset($_SERVER['HTTP_X_DEVICEID']);
        $result[0]['rowid'] = $rowid;
        $result[0]['device_id'] = $this->deviceOfToken((string) ($result[0]['access_token'] ?? ''));
        return $result;
    }

    /**
     * SmartAuth device a token was issued for (its jwt_device_id).
     */
    private function deviceOfToken(string $accessToken): int
    {
        $resql = $this->db->query("SELECT fk_device_id FROM " . MAIN_DB_PREFIX . "smartauth_auth WHERE rowid = " . (int) explode('|', $accessToken)[0]);
        $obj = $resql ? $this->db->fetch_object($resql) : null;
        return $obj ? (int) $obj->fk_device_id : 0;
    }

    /**
     * Another device of the technician, logged in on its own.
     */
    private function otherDeviceOfTechnician(): int
    {
        $tokens = (new AuthController())->generateTokenForAuthenticatedUser($this->technician, 1, 'Téléphone Paul', self::OTHER_DEVICE_UUID);
        return (int) $tokens['device_id'];
    }

    /**
     * Notices listed for the technician, as asked by the device $deviceId.
     *
     * @return list<array<string, mixed>>
     */
    private function noticesSeenFrom(int $deviceId): array
    {
        $result = (new DeviceNoticeController($this->db))->index(['user_id' => (int) $this->technician->id, 'entity' => 1, 'jwt_device_id' => $deviceId]);
        $this->assertSame(200, $result[1]);
        return $result[0]['notices'];
    }

    /**
     * Acknowledge a notice as $userId from the device $deviceId.
     *
     * @return array{0: array<string, mixed>, 1: int}
     */
    private function acknowledgeFrom(int $userId, int $deviceId, int $noticeId): array
    {
        return (new DeviceNoticeController($this->db))->acknowledge(['user_id' => $userId, 'entity' => 1, 'jwt_device_id' => $deviceId, 'id' => $noticeId]);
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
        $this->assertGreaterThan(0, $result[0]['device_id']);
        $this->assertSame($result[0]['device_id'], $this->pairedDeviceOf($result[0]['rowid']), 'the pairing records the device its tokens were issued for');
        $this->assertSame([], $result[0]['devices_choice'], 'the device is not offered to take over one of the technician\'s devices');
    }

    public function testThePairedDeviceIsRecordedWithoutAnyDeviceIdHeader(): void
    {
        $result = $this->pairDevice((int) $this->technician->id, $this->adminUserId, null, 'Tablette atelier');

        $this->assertSame(200, $result[1]);
        $this->assertGreaterThan(0, $result[0]['device_id']);
        $this->assertSame($result[0]['device_id'], $this->pairedDeviceOf($result[0]['rowid']));
        $this->assertSame([], $this->noticesSeenFrom($result[0]['device_id']), 'the device just paired is not told about itself');
        $this->assertCount(1, $this->noticesSeenFrom($this->otherDeviceOfTechnician()));
    }

    public function testOwnPairingRecordsNoInitiatorAndLeavesNoNotice(): void
    {
        $techId = (int) $this->technician->id;
        $result = $this->pairDevice($techId, $techId, self::NEW_DEVICE_UUID, 'Mon téléphone');

        $row = $this->repo->findByPairingId($this->pairingIdOf($result[0]['rowid']), 1);
        $this->assertNull($row['fk_user_initiator']);
        $this->assertSame([], $this->noticesSeenFrom($this->otherDeviceOfTechnician()));
    }

    public function testNoticeIsListedOnTheOtherDevicesOnly(): void
    {
        $paired = $this->pairDevice((int) $this->technician->id, $this->adminUserId, self::NEW_DEVICE_UUID, 'Tablette atelier')[0];

        $notices = $this->noticesSeenFrom($this->otherDeviceOfTechnician());
        $this->assertCount(1, $notices);
        $this->assertSame('Tablette atelier', $notices[0]['device_label']);
        $admin = new \User($this->db);
        $admin->fetch($this->adminUserId);
        $this->assertSame(trim($admin->firstname . ' ' . $admin->lastname) ?: $admin->login, $notices[0]['paired_by']);
        $this->assertIsInt($notices[0]['paired_at']);

        $this->assertSame([], $this->noticesSeenFrom($paired['device_id']), 'the device just paired is not told about itself');
    }

    public function testOnlyTheUserHimselfAcknowledgesHisNotice(): void
    {
        $this->pairDevice((int) $this->technician->id, $this->adminUserId, self::NEW_DEVICE_UUID, 'Tablette atelier');
        $otherDevice = $this->otherDeviceOfTechnician();
        $noticeId = $this->noticesSeenFrom($otherDevice)[0]['id'];

        $foreign = $this->acknowledgeFrom($this->adminUserId, $otherDevice, $noticeId);
        $this->assertSame(404, $foreign[1], 'someone else cannot acknowledge the notice');
        $this->assertCount(1, $this->noticesSeenFrom($otherDevice));

        $own = $this->acknowledgeFrom((int) $this->technician->id, $otherDevice, $noticeId);
        $this->assertSame([['ok' => true], 200], $own);
        $this->assertSame([], $this->noticesSeenFrom($otherDevice));

        $again = $this->acknowledgeFrom((int) $this->technician->id, $otherDevice, $noticeId);
        $this->assertSame(404, $again[1]);
    }

    public function testThePairedDeviceCannotAcknowledgeItsOwnNotice(): void
    {
        // Whoever paired the device holds it, with the technician's session.
        $paired = $this->pairDevice((int) $this->technician->id, $this->adminUserId, self::NEW_DEVICE_UUID, 'Tablette atelier')[0];
        $otherDevice = $this->otherDeviceOfTechnician();
        $noticeId = $this->noticesSeenFrom($otherDevice)[0]['id'];

        $fromPaired = $this->acknowledgeFrom((int) $this->technician->id, $paired['device_id'], $noticeId);
        $this->assertSame(404, $fromPaired[1]);
        $withoutDevice = $this->acknowledgeFrom((int) $this->technician->id, 0, $noticeId);
        $this->assertSame(404, $withoutDevice[1], 'a session without device cannot acknowledge either');
        $this->assertCount(1, $this->noticesSeenFrom($otherDevice), 'still shown on the technician\'s other devices');
    }

    public function testThePairedDeviceCannotTakeOverAnExistingDeviceOfTheUser(): void
    {
        $this->otherDeviceOfTechnician();
        $paired = $this->pairDevice((int) $this->technician->id, $this->adminUserId, self::NEW_DEVICE_UUID, 'Tablette atelier')[0];

        // The device picker posts the uuid of the technician's other device.
        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $paired['access_token'];
        $_SERVER['HTTP_X_DEVICEID'] = self::NEW_DEVICE_UUID;
        ob_start();
        $result = (new AuthController())->device([
            'user' => $this->technician,
            'uuid' => self::OTHER_DEVICE_UUID,
            'entity' => 1,
        ]);
        ob_end_clean();
        unset($_SERVER['HTTP_AUTHORIZATION']);

        $this->assertSame([['error' => 'device_paired_by_someone_else'], 403], $result);
    }

    public function testTheNoticeNamesTheDeviceAsTheUserNamedIt(): void
    {
        $_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (Linux; Android 14; Pixel 8) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Mobile Safari/537.36';
        $paired = $this->pairDevice((int) $this->technician->id, $this->adminUserId, self::NEW_DEVICE_UUID, '')[0];
        $otherDevice = $this->otherDeviceOfTechnician();

        $this->assertSame('Chrome (Android)', $this->noticesSeenFrom($otherDevice)[0]['device_label'], 'no name given: named from its browser');

        $this->db->query("UPDATE " . MAIN_DB_PREFIX . "smartauth_devices SET label = 'Téléphone de chantier' WHERE rowid = " . (int) $paired['device_id']);
        $this->assertSame('Téléphone de chantier', $this->noticesSeenFrom($otherDevice)[0]['device_label'], 'the name the user gave once logged in');
    }

    public function testTheNoticeNeverShowsAnEmptyName(): void
    {
        global $langs;
        $initiator = $this->createTestUser(['login' => 'gone_' . uniqid(), 'firstname' => '', 'lastname' => '']);
        $this->pairDevice((int) $this->technician->id, (int) $initiator->id, self::NEW_DEVICE_UUID, '');
        $this->db->query("DELETE FROM " . MAIN_DB_PREFIX . "user WHERE rowid = " . (int) $initiator->id);

        $notice = $this->noticesSeenFrom($this->otherDeviceOfTechnician())[0];
        $langs->load('smartauth@smartauth');
        $this->assertSame($langs->transnoentities('QrPairNoticeUnnamedDevice'), $notice['device_label']);
        $this->assertSame($langs->transnoentities('QrPairNoticeDeletedUser'), $notice['paired_by']);
        $this->assertNotSame('', $notice['device_label']);
        $this->assertNotSame('', $notice['paired_by']);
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

        $kept = $this->db->fetch_object($this->db->query("SELECT initiator_ip, claim_ip, claim_user_agent, fk_user_initiator FROM " . MAIN_DB_PREFIX . "smartauth_qr_pairings WHERE rowid = " . (int) $pairedByAdmin));
        $this->assertNull($kept->initiator_ip, 'addresses erased past the retention');
        $this->assertNull($kept->claim_ip);
        $this->assertNull($kept->claim_user_agent);
        $this->assertSame($this->adminUserId, (int) $kept->fk_user_initiator, 'who paired the device is kept');
    }

    public function testOnlyASuperadminCanPairASuperadmin(): void
    {
        global $conf;
        $conf->global->SMARTAUTH_QRPAIR_FOR_OTHERS = '1';
        $superadmin = $this->userWithRights(['admin' => 1, 'entity' => 0]);
        $entityAdmin = $this->userWithRights(['admin' => 1, 'entity' => 1]);
        $technician = $this->userWithRights(['admin' => 0, 'entity' => 1]);
        try {
            $this->assertFalse(SmartAuthQrPairing::canPairForOtherUser($entityAdmin, $superadmin), 'entity admin, superadmin target');
            $this->assertTrue(SmartAuthQrPairing::canPairForOtherUser($superadmin, $this->userWithRights(['admin' => 1, 'entity' => 0])), 'superadmin, superadmin target');
            $this->assertTrue(SmartAuthQrPairing::canPairForOtherUser($entityAdmin, $technician), 'entity admin, technician');
        } finally {
            unset($conf->global->SMARTAUTH_QRPAIR_FOR_OTHERS);
        }
    }

    /**
     * A user, as Dolibarr loads him, with the permissions "pairforothers" and
     * user->user->password.
     *
     * @param array{admin:int, entity:int} $data
     */
    private function userWithRights(array $data): \User
    {
        $user = $this->createTestUser(['login' => 'qrperm_' . uniqid()]);
        $user->admin = $data['admin'];
        $user->entity = $data['entity'];
        $user->rights->smartauth = (object) ['pairforothers' => 1];
        $user->rights->user = (object) ['user' => (object) ['password' => 1]];
        return $user;
    }

    /**
     * Device recorded on a pairing (fk_device).
     */
    private function pairedDeviceOf(int $rowid): int
    {
        $resql = $this->db->query("SELECT fk_device FROM " . MAIN_DB_PREFIX . "smartauth_qr_pairings WHERE rowid = " . $rowid);
        $obj = $resql ? $this->db->fetch_object($resql) : null;
        return $obj ? (int) $obj->fk_device : 0;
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
