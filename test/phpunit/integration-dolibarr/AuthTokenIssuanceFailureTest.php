<?php

namespace SmartAuth\Tests\IntegrationDolibarr;

require_once __DIR__ . '/../../../api/AuthController.php';

use SmartAuth\Api\AuthController;

/**
 * When a token cannot be stored, the API must answer an error, never a 200
 * carrying "access_token": null that the mobile app would keep as a session.
 *
 * The failure is forced with a SQLite trigger aborting every INSERT into
 * llx_smartauth_auth, the only write _generateToken() does.
 *
 * Copyright (c) 2026 Eric Seigne <eric.seigne@cap-rel.fr>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Affero General Public License as
 * published by the Free Software Foundation, either version 3 of the
 * License, or (at your option) any later version.
 *
 * @covers \SmartAuth\Api\AuthController
 */
class AuthTokenIssuanceFailureTest extends DolibarrRealTestCase
{
    /** @var AuthController */
    private $authController;

    protected function setUp(): void
    {
        parent::setUp();

        global $smartAuthAppID, $smartAuthAppKey;
        $smartAuthAppID = 'test-app-id';
        $smartAuthAppKey = 'test-secret-key-for-jwt-signing-min-32-chars';

        $this->authController = new AuthController();
        $_SERVER['HTTP_X_DEVICEID'] = '6f1c2a3b-4d5e-4f60-8a7b-9c0d1e2f3a4b';
        $_SERVER['REMOTE_ADDR'] = '192.168.1.101';
    }

    protected function tearDown(): void
    {
        $this->db->query("DROP TRIGGER IF EXISTS smartauth_test_block_auth_insert");
        $this->db->query("DROP TRIGGER IF EXISTS smartauth_test_block_family_insert");
        unset($_SERVER['HTTP_X_DEVICEID'], $_SERVER['HTTP_AUTHORIZATION'], $_SERVER['REMOTE_ADDR']);
        parent::tearDown();
    }

    private function blockTokenStorage(): void
    {
        $sql = "CREATE TRIGGER smartauth_test_block_auth_insert BEFORE INSERT ON " . MAIN_DB_PREFIX . "smartauth_auth"
            . " BEGIN SELECT RAISE(ABORT, 'forced failure'); END";
        $this->assertNotFalse($this->db->query($sql), $this->db->lasterror());
    }

    public function testLoginAnswersAnErrorWhenNoTokenCanBeStored(): void
    {
        $this->blockTokenStorage();

        $result = $this->authController->login(['email' => 'admin', 'password' => 'adminadmin', 'entity' => 1, 'rememberMe' => 0]);

        $this->assertSame(500, $result[1], 'A login without stored token must not answer 200');
        $this->assertArrayNotHasKey('access_token', $result[0]);
    }

    public function testRefreshAnswersAnErrorWhenNoTokenCanBeStored(): void
    {
        $login = $this->authController->login(['email' => 'admin', 'password' => 'adminadmin', 'entity' => 1, 'rememberMe' => 0]);
        $this->assertSame(200, $login[1]);
        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $login[0]['refresh_token'];
        $this->blockTokenStorage();

        $result = $this->authController->refresh();

        $this->assertSame(500, $result[1], 'A refresh without stored token must not answer 200');
        $this->assertArrayNotHasKey('access_token', $result[0]);
    }

    public function testServerSideIssuanceThrowsWhenNoTokenCanBeStored(): void
    {
        $this->blockTokenStorage();

        $this->expectException(\RuntimeException::class);
        $this->authController->generateTokenForAuthenticatedUser($this->testUser, 1, 'Test device', '6f1c2a3b-4d5e-4f60-8a7b-9c0d1e2f3a4b');
    }

    /**
     * Without a token family a session cannot be revoked as a whole nor
     * protected against refresh-token replay: no tokens without one.
     */
    public function testLoginAnswersAnErrorWhenNoTokenFamilyCanBeCreated(): void
    {
        $sql = "CREATE TRIGGER smartauth_test_block_family_insert BEFORE INSERT ON " . MAIN_DB_PREFIX . "smartauth_token_family"
            . " BEGIN SELECT RAISE(ABORT, 'forced failure'); END";
        $this->assertNotFalse($this->db->query($sql), $this->db->lasterror());

        $result = $this->authController->login(['email' => 'admin', 'password' => 'adminadmin', 'entity' => 1, 'rememberMe' => 0]);

        $this->assertSame(500, $result[1], 'A login without token family must not answer 200');
        $orphans = $this->db->query("SELECT COUNT(*) as nb FROM " . MAIN_DB_PREFIX . "smartauth_auth WHERE family_id IS NULL");
        $this->assertSame(0, (int) $this->db->fetch_object($orphans)->nb, 'No token may be issued without a family');
    }
}
