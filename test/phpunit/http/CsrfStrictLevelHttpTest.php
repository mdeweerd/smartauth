<?php

namespace SmartAuth\Tests\Http;

/**
 * The SmartAuth tab of the user card under MAIN_SECURITY_CSRF_WITH_TOKEN=3,
 * the default from Dolibarr 24 on. At this level main.inc.php refuses every
 * GET whose action is outside a short allowlist when no token is given: the
 * QR pairing status poll (qrpairstatus) was refused, so a scanned QR was
 * never seen by the desktop.
 * The Dolibarr 18 of the harness applies level 3 the same way once set.
 *
 * Copyright (c) 2026 Eric Seigne <eric.seigne@cap-rel.fr>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Affero General Public License as
 * published by the Free Software Foundation, either version 3 of the
 * License, or (at your option) any later version.
 *
 * @requires PHP >= 8.2
 * @coversNothing
 */
class CsrfStrictLevelHttpTest extends SmartAuthSessionTestCase
{
    private const ADMIN_ID = 1;

    private const TAB_URL = '/custom/smartauth/user_tab.php?id=1';

    /** @var array<int,array<string,mixed>> Rows of the constant before the test */
    private array $savedConst = [];

    protected function setUp(): void
    {
        parent::setUp();
        $pdo = self::databaseHandle();
        $this->savedConst = $pdo->query("SELECT name, entity, value, type, visible FROM llx_const WHERE name = 'MAIN_SECURITY_CSRF_WITH_TOKEN'")->fetchAll(\PDO::FETCH_ASSOC);
        $pdo->exec("DELETE FROM llx_const WHERE name = 'MAIN_SECURITY_CSRF_WITH_TOKEN'");
        $pdo->exec("INSERT INTO llx_const (name, entity, value, type, visible) VALUES ('MAIN_SECURITY_CSRF_WITH_TOKEN', 1, '3', 'chaine', 0)");
    }

    protected function tearDown(): void
    {
        $pdo = self::databaseHandle();
        $pdo->exec("DELETE FROM llx_const WHERE name = 'MAIN_SECURITY_CSRF_WITH_TOKEN'");
        $insert = $pdo->prepare('INSERT INTO llx_const (name, entity, value, type, visible) VALUES (?, ?, ?, ?, ?)');
        foreach ($this->savedConst as $row) {
            $insert->execute([$row['name'], $row['entity'], $row['value'], $row['type'], $row['visible']]);
        }
        parent::tearDown();
    }

    /**
     * Without a token the poll is refused: proves level 3 is active, so the
     * other tests do not pass for the wrong reason.
     */
    public function testHarnessEnforcesStrictLevel(): void
    {
        $response = $this->get(self::TAB_URL . '&action=qrpairstatus&pairing_id=' . str_repeat('a', 32));

        $this->assertStringContainsString('refused by CSRF protection', $response['body']);
    }

    /**
     * Generate a real pairing, then poll it with the URL the page script
     * builds: the status comes back as JSON.
     */
    public function testQrPairStatusPollIsAcceptedWithStrictLevel(): void
    {
        $token = self::csrfToken(self::adminLogin(), self::TAB_URL);
        self::requestAs(self::adminLogin(), 'POST', self::TAB_URL, ['action' => 'qrpairgenerate', 'token' => $token]);

        $page = $this->get(self::TAB_URL);
        $this->assertSame(1, preg_match('/data-pairing-id="([0-9a-f]{32})"/', $page['body'], $m), 'No real pairing displayed after qrpairgenerate');
        $this->assertStringContainsString("+ '&token=' + encodeURIComponent(csrfToken)", $page['body'], 'The qrpairstatus poll URL carries no token');
        $this->assertSame(1, preg_match('/var csrfToken = "([^"]+)";/', $page['body'], $t), 'No CSRF token handed to the QR script');

        $poll = $this->get(self::TAB_URL . '&action=qrpairstatus&pairing_id=' . $m[1] . '&token=' . rawurlencode($t[1]));

        $this->assertStringNotContainsString('refused by CSRF protection', $poll['body']);
        $data = json_decode($poll['body'], true);
        $this->assertIsArray($data, 'qrpairstatus did not answer JSON: ' . substr($poll['body'], 0, 200));
        $this->assertSame('pending', $data['status']);
    }

    /**
     * The pencils of the devices and tokens lists open their rename dialog
     * with the token printed in their link.
     */
    public function testRenameDialogsOpenWithStrictLevel(): void
    {
        $pdo = self::databaseHandle();
        $pdo->exec("INSERT INTO llx_smartauth_user_devices (fk_user, label, icon, date_creation, status, entity)"
            . " VALUES (" . self::ADMIN_ID . ", 'Strict level phone', 'phone', '2026-01-01 00:00:00', 1, 1)");
        self::seedToken(self::ADMIN_ID);

        $pages = array(
            self::TAB_URL => array('editlabel', 'confirm_rename'),
            '/custom/smartauth/auth_list.php?userid=' . self::ADMIN_ID => array('editdevicelabel', 'confirm_renamedevice'),
        );
        foreach ($pages as $url => list($editAction, $confirmAction)) {
            $page = $this->get($url);
            $this->assertSame(1, preg_match('/href="([^"]*action=' . $editAction . '[^"]*&token=[^"]+)"/', $page['body'], $m), 'No rename link carrying a token on ' . $url);

            $dialog = $this->get(html_entity_decode($m[1]));

            $this->assertStringNotContainsString('refused by CSRF protection', $dialog['body'], $url);
            $this->assertStringContainsString($confirmAction, $dialog['body'], 'The rename dialog did not open on ' . $url);
        }
    }
}
