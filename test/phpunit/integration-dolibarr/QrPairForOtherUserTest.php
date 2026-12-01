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
 *   - the tokens are withheld when the pairing is no longer allowed at the
 *     scan (option turned off meanwhile), or when the device still carries a
 *     session of the user (someone posing as his device);
 *   - a user pairing his own device records no initiator and leaves no notice;
 *   - the notice is listed on the user's other devices, including those
 *     logged in afterwards, never on the device paired, whatever the entity
 *     of the session;
 *   - each device acknowledges for itself: neither the device paired nor two
 *     devices paired by the same initiator can clear the notice from the
 *     user's other devices;
 *   - the device paired neither takes over nor joins one of the user's
 *     devices, but gets its own name back when paired again;
 *   - the notice shows the device and who paired it as recorded at the
 *     pairing, never a name its holder chose, never an empty name;
 *   - who may pair for whom: superadmin, hierarchy of a non-admin, disabled
 *     target;
 *   - the purge keeps the devices paired by someone else a year, erases their
 *     addresses after a week.
 *
 * @covers \SmartAuth\Api\QrPairController
 * @covers \SmartAuth\Api\Account\DeviceNoticeController
 * @covers \SmartAuthQrPairing
 */

namespace SmartAuth\Tests\IntegrationDolibarr;

require_once __DIR__ . '/../../../api/QrPairController.php';
require_once __DIR__ . '/../../../api/AuthController.php';
require_once __DIR__ . '/../../../api/Account/DeviceNoticeController.php';
require_once __DIR__ . '/../../../api/Account/UserDeviceController.php';
require_once __DIR__ . '/../../../class/smartauthqrpairing.class.php';
require_once __DIR__ . '/../../../class/smartauthuserdevice.class.php';

use SmartAuth\Api\Account\DeviceNoticeController;
use SmartAuth\Api\Account\UserDeviceController;
use SmartAuth\Api\AuthController;
use SmartAuth\Api\QrPairController;
use SmartAuthQrPairing;
use SmartAuthUserDevice;

class QrPairForOtherUserTest extends DolibarrRealTestCase
{
    private const NEW_DEVICE_UUID = '11111111-1111-4111-8111-111111111111';
    private const OTHER_DEVICE_UUID = '22222222-2222-4222-8222-222222222222';
    private const THIRD_DEVICE_UUID = '33333333-3333-4333-8333-333333333333';
    private const SECOND_PAIRED_UUID = '44444444-4444-4444-8444-444444444444';
    private const INITIATOR_LABEL = 'Jean Martin (jmartin)';
    private const ANDROID_CHROME = 'Mozilla/5.0 (Linux; Android 14; Pixel 8) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Mobile Safari/537.36';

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
        $conf->global->SMARTAUTH_QRPAIR_FOR_OTHERS = '1';

        $_SERVER['REMOTE_ADDR'] = '203.0.113.20';
        $_SERVER['HTTP_USER_AGENT'] = self::ANDROID_CHROME;

        $this->repo = new SmartAuthQrPairing($this->db);
        $this->controller = new QrPairController($this->db, $this->repo, new AuthController());
        $this->technician = $this->createTestUser(['login' => 'tech_' . uniqid(), 'firstname' => 'Paul', 'lastname' => 'Tech']);
        $this->grantPairForOthers($this->adminUserId);
    }

    protected function tearDown(): void
    {
        global $conf;
        unset($conf->global->SMARTAUTH_QRPAIR_FOR_OTHERS);
        unset($_SERVER['REMOTE_ADDR'], $_SERVER['HTTP_USER_AGENT'], $_SERVER['HTTP_X_DEVICEID'], $_SERVER['HTTP_AUTHORIZATION']);
        parent::tearDown();
    }

    /**
     * Start a new simulated HTTP request: SmartAuth caches, per request, the
     * device row of each X-DeviceId (AuthController::getDeviceIDFromUUID()).
     */
    private function newRequest(): void
    {
        global $conf;
        unset($conf->cache['smartmakers']);
    }

    /**
     * Give $userId the "pairforothers" permission, as the admin page does.
     */
    private function grantPairForOthers(int $userId): void
    {
        $resql = $this->db->query("SELECT id FROM " . MAIN_DB_PREFIX . "rights_def WHERE module = 'smartauth' AND perms = 'pairforothers'");
        $obj = $resql ? $this->db->fetch_object($resql) : null;
        $rightId = $obj ? (int) $obj->id : 47102902;
        if (!$obj) {
            $this->db->query("INSERT INTO " . MAIN_DB_PREFIX . "rights_def (id, libelle, module, entity, perms, type)"
                . " VALUES (" . $rightId . ", 'Pair a device for another user', 'smartauth', 1, 'pairforothers', 'w')");
        }
        $this->db->query("DELETE FROM " . MAIN_DB_PREFIX . "user_rights WHERE fk_user = " . $userId . " AND fk_id = " . $rightId);
        $this->db->query("INSERT INTO " . MAIN_DB_PREFIX . "user_rights (entity, fk_user, fk_id) VALUES (1, " . $userId . ", " . $rightId . ")");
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
        $rowid = $this->repo->createPending($pairingId, $fkUser, '198.51.100.7', 1, $fkUserInitiator, self::INITIATOR_LABEL);
        $this->assertGreaterThan(0, $rowid);
        $claim = $this->controller->claim(['pairing_id' => $pairingId, 'device_label' => $deviceLabel]);
        $this->assertSame(200, $claim[1]);
        $this->assertTrue($this->repo->markConfirmed($rowid, $fkUser));
        $this->newRequest();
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
        if ($accessToken === '') {
            return 0;
        }
        $resql = $this->db->query("SELECT fk_device_id FROM " . MAIN_DB_PREFIX . "smartauth_auth WHERE rowid = " . (int) explode('|', $accessToken)[0]);
        $obj = $resql ? $this->db->fetch_object($resql) : null;
        return $obj ? (int) $obj->fk_device_id : 0;
    }

    /**
     * A device of the technician, logged in on its own.
     */
    private function deviceOfTechnician(string $uuid = self::OTHER_DEVICE_UUID): int
    {
        $this->newRequest();
        $tokens = (new AuthController())->generateTokenForAuthenticatedUser($this->technician, 1, 'Téléphone Paul', $uuid);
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
        $this->assertCount(1, $this->noticesSeenFrom($this->deviceOfTechnician()));
    }

    public function testTheTokensAreWithheldWhenThePairingIsNoLongerAllowed(): void
    {
        global $conf;
        $pairingId = SmartAuthQrPairing::generatePairingId();
        $rowid = $this->repo->createPending($pairingId, (int) $this->technician->id, '198.51.100.7', 1, $this->adminUserId, self::INITIATOR_LABEL);
        $claim = $this->controller->claim(['pairing_id' => $pairingId, 'device_label' => '']);
        $this->repo->markConfirmed($rowid, (int) $this->technician->id);

        // The option is turned off between the confirmation and the poll.
        $conf->global->SMARTAUTH_QRPAIR_FOR_OTHERS = '0';
        $result = $this->controller->poll(['pairing_id' => $pairingId, 'claim_token' => $claim[0]['claim_token']]);

        $this->assertSame([['error' => 'pairing_not_allowed'], 403], $result);
        $this->assertSame(SmartAuthQrPairing::STATUS_CONFIRMED, $this->repo->findByPairingId($pairingId, 1)['status'], 'not consumed');
    }

    public function testNoPairingForAnotherUserOnADeviceWhereHeIsStillLoggedIn(): void
    {
        // Someone poses as the technician's phone, whose X-DeviceId he read.
        $phone = $this->deviceOfTechnician();
        $refused = $this->pairDevice((int) $this->technician->id, $this->adminUserId, self::OTHER_DEVICE_UUID, '');

        $this->assertSame(409, $refused[1]);
        $this->assertSame('device_has_active_session', $refused[0]['error'] ?? null);
        $this->assertArrayNotHasKey('access_token', $refused[0], 'no tokens');
        $this->assertSame(SmartAuthQrPairing::STATUS_CONFIRMED, $this->repo->findByPairingId($this->pairingIdOf($refused[0]['rowid']), 1)['status'], 'not consumed');
        $this->assertTrue(\SmartAuth\Api\AuthController::hasValidSessionOnDevice((int) $this->technician->id, $phone), 'his session on his phone is untouched');

        // Once that session is over (logged out, revoked, expired), the phone
        // can be paired again for him.
        $this->db->query("UPDATE " . MAIN_DB_PREFIX . "smartauth_auth SET status = 9 WHERE fk_device_id = " . $phone . " AND fk_user_creat = " . (int) $this->technician->id);
        $again = $this->pairDevice((int) $this->technician->id, $this->adminUserId, self::OTHER_DEVICE_UUID, '');
        $this->assertSame(200, $again[1]);
        $this->assertSame($phone, $again[0]['device_id']);
    }

    public function testOwnPairingRecordsNoInitiatorAndLeavesNoNotice(): void
    {
        $techId = (int) $this->technician->id;
        $result = $this->pairDevice($techId, $techId, self::NEW_DEVICE_UUID, 'Mon téléphone');

        $row = $this->repo->findByPairingId($this->pairingIdOf($result[0]['rowid']), 1);
        $this->assertNull($row['fk_user_initiator']);
        $this->assertSame([], $this->noticesSeenFrom($this->deviceOfTechnician()));
    }

    public function testNoticeIsListedOnTheOtherDevicesOnly(): void
    {
        $paired = $this->pairDevice((int) $this->technician->id, $this->adminUserId, self::NEW_DEVICE_UUID, 'Tablette atelier')[0];

        $notices = $this->noticesSeenFrom($this->deviceOfTechnician());
        $this->assertCount(1, $notices);
        $this->assertSame(self::INITIATOR_LABEL, $notices[0]['paired_by']);
        $this->assertIsInt($notices[0]['paired_at']);
        $this->assertSame([], $this->noticesSeenFrom($paired['device_id']), 'the device just paired is not told about itself');

        $this->assertCount(1, $this->noticesSeenFrom($this->deviceOfTechnician(self::THIRD_DEVICE_UUID)), 'a device logged in after the pairing is told too');
    }

    public function testTheNoticeIsListedWhateverTheEntityOfTheSession(): void
    {
        $paired = $this->pairDevice((int) $this->technician->id, $this->adminUserId, self::NEW_DEVICE_UUID, '')[0];
        // Generated from another entity than the one of the technician's sessions.
        $this->db->query("UPDATE " . MAIN_DB_PREFIX . "smartauth_qr_pairings SET entity = 2 WHERE rowid = " . (int) $paired['rowid']);

        $this->assertCount(1, $this->noticesSeenFrom($this->deviceOfTechnician()));
    }

    public function testEachDeviceAcknowledgesForItself(): void
    {
        $this->pairDevice((int) $this->technician->id, $this->adminUserId, self::NEW_DEVICE_UUID, 'Tablette atelier');
        $phone = $this->deviceOfTechnician();
        $laptop = $this->deviceOfTechnician(self::THIRD_DEVICE_UUID);
        $noticeId = $this->noticesSeenFrom($phone)[0]['id'];

        $foreign = $this->acknowledgeFrom($this->adminUserId, $phone, $noticeId);
        $this->assertSame(404, $foreign[1], 'someone else cannot acknowledge the notice');

        $this->assertSame([['ok' => true], 200], $this->acknowledgeFrom((int) $this->technician->id, $phone, $noticeId));
        $this->assertSame([], $this->noticesSeenFrom($phone));
        $this->assertCount(1, $this->noticesSeenFrom($laptop), 'still shown on the devices that have not acknowledged it');

        $again = $this->acknowledgeFrom((int) $this->technician->id, $phone, $noticeId);
        $this->assertSame(404, $again[1]);
    }

    public function testThePairedDeviceCannotAcknowledgeItsOwnNotice(): void
    {
        // Whoever paired the device holds it, with the technician's session.
        $paired = $this->pairDevice((int) $this->technician->id, $this->adminUserId, self::NEW_DEVICE_UUID, 'Tablette atelier')[0];
        $phone = $this->deviceOfTechnician();
        $noticeId = $this->noticesSeenFrom($phone)[0]['id'];

        $this->assertSame(404, $this->acknowledgeFrom((int) $this->technician->id, $paired['device_id'], $noticeId)[1]);
        $this->assertSame(404, $this->acknowledgeFrom((int) $this->technician->id, 0, $noticeId)[1], 'a session without device cannot acknowledge either');
        $this->assertCount(1, $this->noticesSeenFrom($phone), 'still shown on the technician\'s other devices');
    }

    public function testTwoPairedDevicesCannotClearEachOthersNoticeFromTheUsersDevices(): void
    {
        // The initiator pairs two devices and keeps both.
        $first = $this->pairDevice((int) $this->technician->id, $this->adminUserId, self::NEW_DEVICE_UUID, 'A')[0];
        $second = $this->pairDevice((int) $this->technician->id, $this->adminUserId, self::SECOND_PAIRED_UUID, 'B')[0];
        $phone = $this->deviceOfTechnician();

        $seenByFirst = $this->noticesSeenFrom($first['device_id']);
        $seenBySecond = $this->noticesSeenFrom($second['device_id']);
        $this->assertCount(1, $seenByFirst);
        $this->assertCount(1, $seenBySecond);
        $this->assertSame(200, $this->acknowledgeFrom((int) $this->technician->id, $first['device_id'], $seenByFirst[0]['id'])[1]);
        $this->assertSame(200, $this->acknowledgeFrom((int) $this->technician->id, $second['device_id'], $seenBySecond[0]['id'])[1]);

        $this->assertCount(2, $this->noticesSeenFrom($phone), 'both notices stay on the technician\'s phone');
    }

    public function testThePairedDeviceCannotTakeOverAnExistingDeviceOfTheUser(): void
    {
        $this->deviceOfTechnician();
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

        $this->assertSame([['error' => 'device_paired_by_someone_else'], 403], $result);
        $this->assertTrue($this->repo->isDevicePairedBySomeoneElse($paired['device_id'], (int) $this->technician->id));
        $this->assertFalse($this->repo->isDevicePairedBySomeoneElse($paired['device_id'], $this->adminUserId), 'another user of the same browser is not concerned');
    }

    public function testThePairedDeviceCannotJoinAnExistingDeviceOfTheUser(): void
    {
        $userDevices = new SmartAuthUserDevice($this->db);
        $existing = $userDevices->create((int) $this->technician->id, 'Téléphone Paul', SmartAuthUserDevice::ICON_PHONE, 1);
        $this->assertGreaterThan(0, $existing);
        $paired = $this->pairDevice((int) $this->technician->id, $this->adminUserId, self::NEW_DEVICE_UUID, '')[0];
        $payload = ['user' => $this->technician, 'user_id' => (int) $this->technician->id, 'entity' => 1, 'jwt_device_id' => $paired['device_id']];

        $link = (new UserDeviceController($this->db))->link($payload + ['id' => $existing]);
        $this->assertSame([['error' => 'device_paired_by_someone_else'], 403], $link);

        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $paired['access_token'];
        $_SERVER['HTTP_X_DEVICEID'] = self::NEW_DEVICE_UUID;
        ob_start();
        $sameName = (new AuthController())->device(['user' => $this->technician, 'uuid' => self::NEW_DEVICE_UUID, 'label' => 'Téléphone Paul', 'entity' => 1]);
        $ownName = (new AuthController())->device(['user' => $this->technician, 'uuid' => self::NEW_DEVICE_UUID, 'label' => 'Tablette atelier', 'entity' => 1]);
        ob_end_clean();
        $this->assertSame([['error' => 'device_label_taken'], 409], $sameName, 'the name of one of his devices would merge it into that one');
        $this->assertSame(200, $ownName[1], 'a name of its own is fine');
    }

    /**
     * The app names a paired device before use, as after a password login,
     * but offers none of the user's devices: joining one is refused.
     *
     * @return void
     */
    public function testThePairedDeviceIsOnlyAskedForAName(): void
    {
        $userDevices = new SmartAuthUserDevice($this->db);
        $existing = $userDevices->create((int) $this->technician->id, 'Téléphone Paul', SmartAuthUserDevice::ICON_PHONE, 1);
        $this->assertGreaterThan(0, $existing);

        $paired = $this->pairDevice((int) $this->technician->id, $this->adminUserId, self::NEW_DEVICE_UUID, '')[0];

        $this->assertTrue($paired['needs_device_pick'], 'the app asks for the name of the device');
        $this->assertSame([], $paired['existing_user_devices'], 'none of the technician\'s devices is offered');
    }

    public function testAPairedDeviceGetsItsOwnNameBackWhenPairedAgain(): void
    {
        $first = $this->pairDevice((int) $this->technician->id, $this->adminUserId, self::NEW_DEVICE_UUID, '')[0];
        $this->assertSame(200, $this->nameDevice($first['access_token'], 'Tablette atelier')[1]);

        // Its session ends; it is paired again, and named as before.
        $this->db->query("UPDATE " . MAIN_DB_PREFIX . "smartauth_auth SET status = 9 WHERE fk_device_id = " . (int) $first['device_id']);
        $second = $this->pairDevice((int) $this->technician->id, $this->adminUserId, self::NEW_DEVICE_UUID, '')[0];
        $this->assertSame($first['device_id'], $second['device_id']);
        $this->assertSame(200, $this->nameDevice($second['access_token'], 'Tablette atelier')[1]);
    }

    /**
     * Name the device NEW_DEVICE_UUID through the naming page of the app.
     *
     * @return array{0: array<string, mixed>, 1: int}
     */
    private function nameDevice(string $accessToken, string $label): array
    {
        $this->newRequest();
        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $accessToken;
        $_SERVER['HTTP_X_DEVICEID'] = self::NEW_DEVICE_UUID;
        ob_start();
        $result = (new AuthController())->device(['user' => $this->technician, 'uuid' => self::NEW_DEVICE_UUID, 'label' => $label, 'entity' => 1]);
        ob_end_clean();
        unset($_SERVER['HTTP_AUTHORIZATION'], $_SERVER['HTTP_X_DEVICEID']);
        return $result;
    }

    public function testTheNoticeShowsOnlyWhatTheInitiatorCannotChoose(): void
    {
        $paired = $this->pairDevice((int) $this->technician->id, $this->adminUserId, self::NEW_DEVICE_UUID, 'Téléphone de Paul')[0];
        // Afterwards, the device is renamed like the technician's phone, and
        // the initiator renames himself like the technician.
        $this->db->query("UPDATE " . MAIN_DB_PREFIX . "smartauth_devices SET label = 'Téléphone de Paul' WHERE rowid = " . (int) $paired['device_id']);
        $this->db->query("UPDATE " . MAIN_DB_PREFIX . "user SET firstname = 'Paul', lastname = 'Tech' WHERE rowid = " . $this->adminUserId);

        $notice = $this->noticesSeenFrom($this->deviceOfTechnician())[0];
        $this->assertSame('Chrome (Android)', $notice['device_label'], 'the browser and system at the scan');
        $this->assertSame(self::INITIATOR_LABEL, $notice['paired_by'], 'his name and login when he generated the QR');
    }

    public function testTheNoticeNeverShowsAnEmptyName(): void
    {
        global $langs;
        $_SERVER['HTTP_USER_AGENT'] = 'phpunit/qrpair-for-other';
        $paired = $this->pairDevice((int) $this->technician->id, $this->adminUserId, self::NEW_DEVICE_UUID, '')[0];
        $this->db->query("UPDATE " . MAIN_DB_PREFIX . "smartauth_qr_pairings SET initiator_label = NULL WHERE rowid = " . (int) $paired['rowid']);

        $notice = $this->noticesSeenFrom($this->deviceOfTechnician())[0];
        $langs->load('smartauth@smartauth');
        $this->assertSame($langs->transnoentities('QrPairNoticeUnknownDevice'), $notice['device_label']);
        $this->assertSame($langs->transnoentities('QrPairNoticeUnknownUser'), $notice['paired_by']);
        $this->assertNotSame('', $notice['device_label']);
        $this->assertNotSame('', $notice['paired_by']);
    }

    public function testOnlyASuperadminCanPairASuperadmin(): void
    {
        $superadmin = $this->userWithRights(['admin' => 1, 'entity' => 0]);
        $entityAdmin = $this->userWithRights(['admin' => 1, 'entity' => 1]);
        $technician = $this->userWithRights(['admin' => 0, 'entity' => 1]);

        $this->assertFalse(SmartAuthQrPairing::canPairForOtherUser($entityAdmin, $superadmin), 'entity admin, superadmin target');
        $this->assertTrue(SmartAuthQrPairing::canPairForOtherUser($superadmin, $this->userWithRights(['admin' => 1, 'entity' => 0])), 'superadmin, superadmin target');
        $this->assertTrue(SmartAuthQrPairing::canPairForOtherUser($entityAdmin, $technician), 'entity admin, technician');
        $this->assertTrue(SmartAuthQrPairing::canPairForOtherUser($entityAdmin, $this->userWithRights(['admin' => 1, 'entity' => 1])), 'admin, admin of his entity');
    }

    public function testANonAdminPairsOnlyHisSubordinates(): void
    {
        $manager = $this->userWithRights(['admin' => 0, 'entity' => 1]);
        $subordinate = $this->userWithRights(['admin' => 0, 'entity' => 1]);
        $subordinateOfSubordinate = $this->userWithRights(['admin' => 0, 'entity' => 1]);
        $adminSubordinate = $this->userWithRights(['admin' => 1, 'entity' => 1]);
        $stranger = $this->userWithRights(['admin' => 0, 'entity' => 1]);
        $this->setSupervisor($subordinate, $manager);
        $this->setSupervisor($subordinateOfSubordinate, $subordinate);
        $this->setSupervisor($adminSubordinate, $manager);

        $this->assertTrue(SmartAuthQrPairing::canPairForOtherUser($manager, $subordinate), 'direct subordinate');
        $this->assertTrue(SmartAuthQrPairing::canPairForOtherUser($manager, $subordinateOfSubordinate), 'indirect subordinate');
        $this->assertFalse(SmartAuthQrPairing::canPairForOtherUser($manager, $stranger), 'not his subordinate');
        $this->assertFalse(SmartAuthQrPairing::canPairForOtherUser($manager, $adminSubordinate), 'never an admin');
        $this->assertFalse(SmartAuthQrPairing::canPairForOtherUser($subordinate, $manager), 'not his superior');
    }

    public function testNoPairingForADisabledUserNorWhileTheOptionIsOff(): void
    {
        global $conf;
        $admin = $this->userWithRights(['admin' => 1, 'entity' => 1]);
        $disabled = $this->userWithRights(['admin' => 0, 'entity' => 1]);
        $disabled->statut = 0;
        $this->assertFalse(SmartAuthQrPairing::canPairForOtherUser($admin, $disabled));

        $conf->global->SMARTAUTH_QRPAIR_FOR_OTHERS = '0';
        $this->assertFalse(SmartAuthQrPairing::canPairForOtherUser($admin, $this->userWithRights(['admin' => 0, 'entity' => 1])));
    }

    public function testPurgeKeepsTheDevicesPairedBySomeoneElseAYear(): void
    {
        $techId = (int) $this->technician->id;
        $pairedByAdmin = $this->pairDevice($techId, $this->adminUserId, self::NEW_DEVICE_UUID, 'Tablette atelier')[0]['rowid'];
        $pairedByHimself = $this->pairDevice($techId, null, self::OTHER_DEVICE_UUID, 'Mon téléphone')[0]['rowid'];
        $phone = $this->deviceOfTechnician(self::THIRD_DEVICE_UUID);
        $this->assertSame(200, $this->acknowledgeFrom($techId, $phone, $pairedByAdmin)[1]);
        $this->ageRows([$pairedByAdmin, $pairedByHimself], 30);

        $this->assertGreaterThanOrEqual(1, $this->repo->deleteOld());

        $this->assertSame(1, $this->getTableCount('smartauth_qr_pairings', ['rowid' => $pairedByAdmin]), 'kept: trace and notice');
        $this->assertSame(0, $this->getTableCount('smartauth_qr_pairings', ['rowid' => $pairedByHimself]));
        $kept = $this->db->fetch_object($this->db->query("SELECT initiator_ip, claim_ip, claim_user_agent, fk_user_initiator FROM " . MAIN_DB_PREFIX . "smartauth_qr_pairings WHERE rowid = " . (int) $pairedByAdmin));
        $this->assertNull($kept->initiator_ip, 'addresses erased past a week');
        $this->assertNull($kept->claim_ip);
        $this->assertNull($kept->claim_user_agent);
        $this->assertSame($this->adminUserId, (int) $kept->fk_user_initiator, 'who paired the device is kept');

        $this->ageRows([$pairedByAdmin], 366);
        $this->repo->deleteOld();
        $this->assertSame(0, $this->getTableCount('smartauth_qr_pairings', ['rowid' => $pairedByAdmin]), 'deleted after a year');
        $this->assertSame(0, $this->getTableCount('smartauth_qr_pairing_acks', ['fk_pairing' => $pairedByAdmin]), 'with its acknowledgements');
    }

    /**
     * Move the creation date of pairing rows $days back.
     *
     * @param list<int> $rowids
     */
    private function ageRows(array $rowids, int $days): void
    {
        $this->db->query("UPDATE " . MAIN_DB_PREFIX . "smartauth_qr_pairings SET datec = '" . $this->db->idate(dol_now() - $days * 86400) . "'"
            . " WHERE rowid IN (" . implode(',', array_map('intval', $rowids)) . ")");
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
     * Make $supervisor the superior of $user in the Dolibarr hierarchy.
     */
    private function setSupervisor(\User $user, \User $supervisor): void
    {
        $this->db->query("UPDATE " . MAIN_DB_PREFIX . "user SET fk_user = " . (int) $supervisor->id . " WHERE rowid = " . (int) $user->id);
        $user->fk_user = (int) $supervisor->id;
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
