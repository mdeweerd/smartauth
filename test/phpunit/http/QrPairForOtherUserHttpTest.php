<?php

namespace SmartAuth\Tests\Http;

/**
 * QR pairing of a device for another user, from the SmartAuth tab of his user
 * card (user_tab.php), through a real Dolibarr session:
 *   - without the "pairforothers" permission, an admin viewing someone else's
 *     card can neither generate, follow nor confirm a pairing (unchanged);
 *   - with it, the QR is generated in the name of the user of the card, the
 *     pairing records who generated it, the card says in whose name the
 *     device will be logged in, and the admin confirms the scan.
 */
class QrPairForOtherUserHttpTest extends DolibarrPageTestCase
{
    /** Admin holding smartauth->pairforothers */
    private const PAIRING_ADMIN = 'qrpair_admin';

    /** Admin without it */
    private const PLAIN_ADMIN = 'qrpair_plainadmin';

    private static int $pairingAdminId = 0;
    private static int $technicianId = 0;

    protected static function portOffset(): int
    {
        return 5;
    }

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        self::seedOrRestore(static function (): void {
            self::$pairingAdminId = self::createAndLoginUser(self::PAIRING_ADMIN, true, ['pairforothers']);
            self::createAndLoginUser(self::PLAIN_ADMIN, true);
            $pdo = self::pdo();
            $pdo->exec("INSERT INTO llx_user (entity, login, lastname, firstname, statut, datec, admin)"
                . " VALUES (1, 'qrpair_technician', 'Tech', 'Paul', 1, '2026-01-01 00:00:00', 0)");
            self::$technicianId = (int) $pdo->lastInsertId();
        });
    }

    private static function cardPath(): string
    {
        return '/custom/smartauth/user_tab.php?id=' . self::$technicianId;
    }

    /**
     * Click "Générer un QR code" on the technician's card as $login.
     *
     * @return array{status:int, body:string}
     */
    private static function generateAs(string $login): array
    {
        return self::requestAs($login, 'POST', self::cardPath(), [
            'action' => 'qrpairgenerate',
            'id' => (string) self::$technicianId,
            'token' => self::csrfTokenOf($login, self::cardPath()),
        ]);
    }

    /**
     * Pairing rows of the technician.
     *
     * @return list<array<string, mixed>>
     */
    private static function pairingsOfTechnician(): array
    {
        $stmt = self::pdo()->prepare("SELECT rowid, pairing_id, status, fk_user_initiator FROM llx_smartauth_qr_pairings WHERE fk_user = ? ORDER BY rowid");
        $stmt->execute([self::$technicianId]);
        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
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
        $pairings = self::pairingsOfTechnician();
        $this->assertNotEmpty($pairings, 'needs the pairing of the previous test');
        $confirmed = self::requestAs(self::PLAIN_ADMIN, 'POST', self::cardPath(), [
            'action' => 'qrpairconfirm',
            'id' => (string) self::$technicianId,
            'pairing_id' => $pairings[0]['pairing_id'],
            'token' => self::csrfTokenOf(self::PLAIN_ADMIN, self::cardPath()),
        ]);
        $this->assertSame(403, $confirmed['status']);
    }
}
