<?php

namespace SmartAuth\Tests\Http;

/**
 * QR pairing of a device for another user, from the SmartAuth tab of his user
 * card (user_tab.php), through a real Dolibarr session:
 *   - without the "pairforothers" permission, an admin viewing someone else's
 *     card can neither generate, follow nor confirm a pairing (unchanged);
 *   - with it, the QR is generated in the name of the user of the card, the
 *     pairing records who generated it, the card says in whose name the
 *     device will be logged in, and the admin confirms the scan;
 *   - refused without the permission to change the password of other users,
 *     for a non-admin on a user who is not his subordinate or on an admin, and
 *     while SMARTAUTH_QRPAIR_FOR_OTHERS is off (the superadmin target needs
 *     multicompany: without it, Dolibarr makes every admin a superadmin, see
 *     QrPairForOtherUserTest);
 *   - each card drives only its own pairings: neither the pairing the user of
 *     the card launched himself, nor the one a colleague runs, nor, on his own
 *     card, the one an admin runs for him; generating cancels only one's own.
 */
class QrPairForOtherUserHttpTest extends DolibarrPageTestCase
{
    /** Admin holding smartauth->pairforothers */
    private const PAIRING_ADMIN = 'qrpair_admin';

    /** Admin without it */
    private const PLAIN_ADMIN = 'qrpair_plainadmin';

    /**
     * Non-admin holding pairforothers, but not the permission to change the
     * password of other users (Dolibarr always gives it to an admin)
     */
    private const NO_PASSWORD_USER = 'qrpair_nopassword';

    /**
     * Non-admin holding pairforothers and the permission to change passwords,
     * superior of the technician
     */
    private const MANAGER = 'qrpair_manager';

    /** Another admin holding pairforothers */
    private const COLLEAGUE_ADMIN = 'qrpair_colleague';

    private static int $pairingAdminId = 0;
    private static int $technicianId = 0;
    private static int $adminTargetId = 0;
    private static int $managerId = 0;
    private static int $strangerId = 0;

    protected static function portOffset(): int
    {
        return 5;
    }

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        self::seedOrRestore(static function (): void {
            self::$pairingAdminId = self::createAndLoginUser(self::PAIRING_ADMIN, true, ['pairforothers']);
            self::grantUserRight(self::$pairingAdminId, 'password');
            self::createAndLoginUser(self::PLAIN_ADMIN, true);
            $noPasswordUserId = self::createAndLoginUser(self::NO_PASSWORD_USER, false, ['read', 'pairforothers']);
            self::grantUserRight($noPasswordUserId, 'lire');
            self::$managerId = self::createAndLoginUser(self::MANAGER, false, ['read', 'pairforothers']);
            self::grantUserRight(self::$managerId, 'lire');
            self::grantUserRight(self::$managerId, 'password');
            self::createAndLoginUser(self::COLLEAGUE_ADMIN, true, ['pairforothers']);
            $pdo = self::pdo();
            $pdo->exec("INSERT INTO llx_user (entity, login, lastname, firstname, statut, datec, admin, fk_user)"
                . " VALUES (1, 'qrpair_technician', 'Tech', 'Paul', 1, '2026-01-01 00:00:00', 0, " . self::$managerId . ")");
            self::$technicianId = (int) $pdo->lastInsertId();
            $pdo->exec("INSERT INTO llx_user (entity, login, lastname, firstname, statut, datec, admin)"
                . " VALUES (1, 'qrpair_stranger', 'Stranger', 'Sam', 1, '2026-01-01 00:00:00', 0)");
            self::$strangerId = (int) $pdo->lastInsertId();
            $pdo->exec("INSERT INTO llx_user (entity, login, lastname, firstname, statut, datec, admin)"
                . " VALUES (1, 'qrpair_targetadmin', 'Admin', 'Anne', 1, '2026-01-01 00:00:00', 1)");
            self::$adminTargetId = (int) $pdo->lastInsertId();
            $pdo->exec("INSERT INTO llx_const (name, entity, value, type, visible) VALUES ('SMARTAUTH_QRPAIR_FOR_OTHERS', 1, '1', 'chaine', 0)");
        });
    }

    /**
     * Give $userId a permission of the Users module (user->user->$subperms).
     */
    private static function grantUserRight(int $userId, string $subperms): void
    {
        $pdo = self::pdo();
        $stmt = $pdo->prepare("SELECT id FROM llx_rights_def WHERE module = 'user' AND perms = 'user' AND subperms = ? AND entity = 1");
        $stmt->execute([$subperms]);
        $rightId = (int) $stmt->fetchColumn();
        if ($rightId <= 0) {
            throw new \RuntimeException('Unknown user permission: ' . $subperms);
        }
        $pdo->exec("INSERT INTO llx_user_rights (entity, fk_user, fk_id) VALUES (1, " . $userId . ", " . $rightId . ")");
    }

    private static function cardPath(?int $userId = null): string
    {
        return '/custom/smartauth/user_tab.php?id=' . ($userId ?? self::$technicianId);
    }

    /**
     * Click "Générer un QR code" on the card of $userId (the technician by
     * default) as $login.
     *
     * @return array{status:int, body:string}
     */
    private static function generateAs(string $login, ?int $userId = null): array
    {
        $userId = $userId ?? self::$technicianId;
        return self::requestAs($login, 'POST', self::cardPath($userId), [
            'action' => 'qrpairgenerate',
            'id' => (string) $userId,
            'token' => self::csrfTokenOf($login, self::cardPath($userId)),
        ]);
    }

    /**
     * Pairing rows of the technician.
     *
     * @return list<array<string, mixed>>
     */
    private static function pairingsOfTechnician(): array
    {
        return self::pairingsOf(self::$technicianId);
    }

    /**
     * Pairing rows of $userId.
     *
     * @return list<array<string, mixed>>
     */
    private static function pairingsOf(int $userId): array
    {
        $stmt = self::pdo()->prepare("SELECT rowid, pairing_id, status, fk_user_initiator, initiator_label FROM llx_smartauth_qr_pairings WHERE fk_user = ? ORDER BY rowid");
        $stmt->execute([$userId]);
        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    /**
     * $login opens the card of $userId: no QR block, and clicking "Générer"
     * creates no pairing.
     */
    private function assertCannotPairFor(string $login, int $userId, string $why): void
    {
        $card = self::requestAs($login, 'GET', self::cardPath($userId));
        $this->assertSame(200, $card['status'], 'the card itself is visible: ' . $why);
        $this->assertStringNotContainsString('id="smartauth-qrpair-card"', $card['body'], 'no QR block: ' . $why);

        $before = count(self::pairingsOf($userId));
        self::generateAs($login, $userId);
        $this->assertCount($before, self::pairingsOf($userId), 'no pairing generated: ' . $why);
    }

    public function testWithoutThePermissionAnAdminCannotPairForAnotherUser(): void
    {
        $card = self::requestAs(self::PLAIN_ADMIN, 'GET', self::cardPath());
        $this->assertSame(200, $card['status']);
        $this->assertStringNotContainsString('id="smartauth-qrpair-card"', $card['body'], 'no QR block on someone else\'s card');

        self::generateAs(self::PLAIN_ADMIN);
        $this->assertSame([], self::pairingsOfTechnician(), 'no pairing generated');

        $status = self::requestAs(self::PLAIN_ADMIN, 'GET', self::cardPath() . '&action=qrpairstatus&pairing_id=' . str_repeat('a', 32));
        $this->assertSame(403, $status['status']);
        $this->assertStringContainsString('forbidden_not_self', $status['body']);
    }

    public function testWithThePermissionTheQrIsGeneratedAndConfirmedForTheUserOfTheCard(): void
    {
        $generated = self::generateAs(self::PAIRING_ADMIN);
        $this->assertSame(303, $generated['status']);

        $pairings = self::pairingsOfTechnician();
        $this->assertCount(1, $pairings);
        $this->assertSame('pending', $pairings[0]['status']);
        $this->assertSame(self::$pairingAdminId, (int) $pairings[0]['fk_user_initiator'], 'the pairing records who generated it');
        $this->assertStringEndsWith('(' . self::PAIRING_ADMIN . ')', (string) $pairings[0]['initiator_label'], 'and his name and login, as the notice shows them');

        $card = self::requestAs(self::PAIRING_ADMIN, 'GET', self::cardPath());
        $this->assertStringContainsString('id="smartauth-qrpair-card"', $card['body']);
        $this->assertStringContainsString('id="smartauth-qrpair-for-other"', $card['body'], 'the card says in whose name the device is logged in');
        $this->assertStringContainsString('data-pairing-id="' . $pairings[0]['pairing_id'] . '"', $card['body'], 'the real QR of this pairing is shown');

        // The mobile scanned the QR (claim), the admin confirms.
        self::pdo()->exec("UPDATE llx_smartauth_qr_pairings SET status = 'claimed', claim_token_hash = 'x', expires_at = '2099-01-01 00:00:00'"
            . " WHERE rowid = " . (int) $pairings[0]['rowid']);
        $confirmed = self::requestAs(self::PAIRING_ADMIN, 'POST', self::cardPath(), [
            'action' => 'qrpairconfirm',
            'id' => (string) self::$technicianId,
            'pairing_id' => $pairings[0]['pairing_id'],
            'token' => self::csrfTokenOf(self::PAIRING_ADMIN, self::cardPath()),
        ]);
        $this->assertSame(200, $confirmed['status']);
        $this->assertSame('confirmed', json_decode($confirmed['body'], true)['status'] ?? null, $confirmed['body']);
        $this->assertSame('confirmed', self::pairingsOfTechnician()[0]['status']);
    }

    public function testThePlainAdminStillCannotConfirmAPairingOfTheTechnician(): void
    {
        $pairingId = self::insertClaimedPairing(self::$technicianId, self::$pairingAdminId);
        $confirmed = self::requestAs(self::PLAIN_ADMIN, 'POST', self::cardPath(), [
            'action' => 'qrpairconfirm',
            'id' => (string) self::$technicianId,
            'pairing_id' => $pairingId,
            'token' => self::csrfTokenOf(self::PLAIN_ADMIN, self::cardPath()),
        ]);
        $this->assertSame(403, $confirmed['status']);
        $this->assertSame('claimed', self::statusOf($pairingId));
    }

    /**
     * A pairing of $userId generated by $initiatorId (null: by $userId on his
     * own card), scanned and waiting for the confirmation.
     *
     * @return string its pairing_id
     */
    private static function insertClaimedPairing(int $userId, ?int $initiatorId): string
    {
        $pairingId = bin2hex(random_bytes(16));
        self::pdo()->exec("INSERT INTO llx_smartauth_qr_pairings (pairing_id, claim_token_hash, fk_user, status, expires_at, datec, entity, fk_user_initiator)"
            . " VALUES ('" . $pairingId . "', 'x', " . $userId . ", 'claimed', '2099-01-01 00:00:00', '2026-01-01 00:00:00', 1, " . ($initiatorId !== null ? $initiatorId : 'NULL') . ")");
        return $pairingId;
    }

    private static function statusOf(string $pairingId): string
    {
        return (string) self::pdo()->query("SELECT status FROM llx_smartauth_qr_pairings WHERE pairing_id = '" . $pairingId . "'")->fetchColumn();
    }

    /**
     * $login, on the card of $userId, cannot see, follow nor confirm the
     * pairing $pairingId.
     */
    private function assertCannotDrivePairing(string $login, int $userId, string $pairingId, string $why): void
    {
        $card = self::requestAs($login, 'GET', self::cardPath($userId));
        $this->assertStringNotContainsString('data-pairing-id="' . $pairingId . '"', $card['body'], 'not shown: ' . $why);
        $status = self::requestAs($login, 'GET', self::cardPath($userId) . '&action=qrpairstatus&pairing_id=' . $pairingId);
        $this->assertSame(403, $status['status'], 'not followed: ' . $why);
        $confirmed = self::requestAs($login, 'POST', self::cardPath($userId), [
            'action' => 'qrpairconfirm',
            'id' => (string) $userId,
            'pairing_id' => $pairingId,
            'token' => self::csrfTokenOf($login, self::cardPath($userId)),
        ]);
        $this->assertSame(403, $confirmed['status'], 'not confirmed: ' . $why);
        $this->assertSame('claimed', self::statusOf($pairingId), $why);
    }

    public function testWithoutThePermissionToChangePasswordsNoPairingForAnotherUser(): void
    {
        $this->assertCannotPairFor(self::NO_PASSWORD_USER, self::$technicianId, 'pairforothers without user->user->password');
    }

    public function testANonAdminPairsOnlyHisSubordinatesAndNeverAnAdmin(): void
    {
        $card = self::requestAs(self::MANAGER, 'GET', self::cardPath());
        $this->assertStringContainsString('id="smartauth-qrpair-card"', $card['body'], 'the manager may pair the technician, his subordinate');

        $this->assertCannotPairFor(self::MANAGER, self::$strangerId, 'not his subordinate');
        $this->assertCannotPairFor(self::MANAGER, self::$adminTargetId, 'admin target, non-admin initiator');
    }

    public function testAnAdminCannotDriveThePairingAColleagueRuns(): void
    {
        $colleaguePairing = self::insertClaimedPairing(self::$technicianId, self::$pairingAdminId);

        $this->assertCannotDrivePairing(self::COLLEAGUE_ADMIN, self::$technicianId, $colleaguePairing, 'run by a colleague');

        self::generateAs(self::COLLEAGUE_ADMIN);
        $this->assertSame('claimed', self::statusOf($colleaguePairing), 'generating his own does not cancel the colleague\'s');
    }

    public function testOnHisOwnCardAUserCannotConfirmThePairingAnAdminRunsForHim(): void
    {
        $adminPairing = self::insertClaimedPairing(self::$managerId, self::$pairingAdminId);

        $this->assertCannotDrivePairing(self::MANAGER, self::$managerId, $adminPairing, 'run for him by an admin');
    }

    public function testNoPairingForAnotherUserWhileTheFeatureIsOff(): void
    {
        self::pdo()->exec("UPDATE llx_const SET value = '0' WHERE name = 'SMARTAUTH_QRPAIR_FOR_OTHERS'");
        try {
            $this->assertCannotPairFor(self::PAIRING_ADMIN, self::$technicianId, 'SMARTAUTH_QRPAIR_FOR_OTHERS off');
        } finally {
            self::pdo()->exec("UPDATE llx_const SET value = '1' WHERE name = 'SMARTAUTH_QRPAIR_FOR_OTHERS'");
        }
    }

    public function testAPairingTheTechnicianLaunchedHimselfIsNeitherShownNorConfirmedOnHisCard(): void
    {
        $ownPairing = self::insertClaimedPairing(self::$technicianId, null);

        $this->assertCannotDrivePairing(self::PAIRING_ADMIN, self::$technicianId, $ownPairing, 'launched by the technician himself');
    }
}
