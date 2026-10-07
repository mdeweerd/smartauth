<?php

/**
 * Integration tests for PasswordChangeFlag, the "must change password" marker
 * stored in llx_user_param.
 *
 * Copyright (c) 2026 Eric Seigne <eric.seigne@cap-rel.fr>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Affero General Public License as
 * published by the Free Software Foundation, either version 3 of the
 * License, or (at your option) any later version.
 *
 * @requires PHP >= 8.2
 * @covers \SmartAuth\Api\PasswordChangeFlag
 */

namespace SmartAuth\Tests\IntegrationDolibarr;

require_once __DIR__ . '/../../../api/PasswordChangeFlag.php';

use SmartAuth\Api\PasswordChangeFlag;

class PasswordChangeFlagTest extends DolibarrRealTestCase
{
    /** @var int[] Users whose llx_user_param rows must be removed */
    private $userIds = [];

    protected function tearDown(): void
    {
        foreach ($this->userIds as $id) {
            $this->db->query("DELETE FROM " . MAIN_DB_PREFIX . "user_param WHERE fk_user = " . (int) $id);
        }
        $this->userIds = [];
        parent::tearDown();
    }

    private function newUserId(): int
    {
        $id = (int) $this->createTestUser()->id;
        $this->userIds[] = $id;
        return $id;
    }

    private function markerRows(int $userId, ?int $entity = null): array
    {
        $sql = "SELECT entity, value FROM " . MAIN_DB_PREFIX . "user_param";
        $sql .= " WHERE fk_user = " . $userId . " AND param = '" . PasswordChangeFlag::PARAM . "'";
        if ($entity !== null) {
            $sql .= " AND entity = " . $entity;
        }
        $rows = [];
        $resql = $this->db->query($sql);
        while ($obj = $this->db->fetch_object($resql)) {
            $rows[] = $obj;
        }
        return $rows;
    }

    public function testFreshUserIsNotRequired(): void
    {
        $this->assertFalse(PasswordChangeFlag::isRequired($this->db, $this->newUserId(), 1));
    }

    /**
     * markRequired() raises the marker as a single '1' row; calling it again
     * keeps a single row.
     */
    public function testMarkIsPersistedAndIdempotent(): void
    {
        $uid = $this->newUserId();

        $this->assertTrue(PasswordChangeFlag::markRequired($this->db, $uid, 1));
        $this->assertTrue(PasswordChangeFlag::markRequired($this->db, $uid, 1));

        $this->assertTrue(PasswordChangeFlag::isRequired($this->db, $uid, 1));
        $rows = $this->markerRows($uid, 1);
        $this->assertCount(1, $rows);
        $this->assertSame('1', (string) $rows[0]->value);
    }

    /**
     * clear() drops the marker and leaves the user's other parameters alone.
     */
    public function testClearRemovesOnlyTheMarker(): void
    {
        $uid = $this->newUserId();
        $this->db->query("INSERT INTO " . MAIN_DB_PREFIX . "user_param (fk_user, entity, param, value) VALUES (" . $uid . ", 1, 'MAIN_LANG_DEFAULT', 'fr_FR')");
        PasswordChangeFlag::markRequired($this->db, $uid, 1);

        $this->assertTrue(PasswordChangeFlag::clear($this->db, $uid, 1));

        $this->assertFalse(PasswordChangeFlag::isRequired($this->db, $uid, 1));
        $this->assertCount(0, $this->markerRows($uid));
        $this->assertDatabaseHas('user_param', ['fk_user' => $uid, 'param' => 'MAIN_LANG_DEFAULT', 'value' => 'fr_FR']);
    }

    /**
     * Clearing a user that carries no marker is a success, not an error.
     */
    public function testClearWithoutMarkerSucceeds(): void
    {
        $this->assertTrue(PasswordChangeFlag::clear($this->db, $this->newUserId(), 1));
    }

    /**
     * The marker is scoped by user and by entity: raising it for one pair
     * neither flags another user nor the same user in another entity, and
     * clearing it in one entity keeps the other.
     */
    public function testMarkerIsScopedByUserAndEntity(): void
    {
        $uid = $this->newUserId();
        $otherUid = $this->newUserId();

        PasswordChangeFlag::markRequired($this->db, $uid, 1);

        $this->assertFalse(PasswordChangeFlag::isRequired($this->db, $otherUid, 1));
        $this->assertFalse(PasswordChangeFlag::isRequired($this->db, $uid, 2));

        PasswordChangeFlag::markRequired($this->db, $uid, 2);
        PasswordChangeFlag::clear($this->db, $uid, 2);

        $this->assertTrue(PasswordChangeFlag::isRequired($this->db, $uid, 1));
        $this->assertFalse(PasswordChangeFlag::isRequired($this->db, $uid, 2));
    }

    /**
     * A stored '0' is not a raised marker, and markRequired() replaces it
     * with a single '1' row instead of colliding with the unique key.
     */
    public function testZeroValueIsNotRequiredAndIsReplacedByMark(): void
    {
        $uid = $this->newUserId();
        $this->db->query("INSERT INTO " . MAIN_DB_PREFIX . "user_param (fk_user, entity, param, value) VALUES (" . $uid . ", 1, '" . PasswordChangeFlag::PARAM . "', '0')");

        $this->assertFalse(PasswordChangeFlag::isRequired($this->db, $uid, 1));

        $this->assertTrue(PasswordChangeFlag::markRequired($this->db, $uid, 1));
        $rows = $this->markerRows($uid, 1);
        $this->assertCount(1, $rows);
        $this->assertSame('1', (string) $rows[0]->value);
    }

    /**
     * Invalid user ids are refused and write nothing.
     */
    public function testInvalidUserIdIsRefused(): void
    {
        $this->assertFalse(PasswordChangeFlag::markRequired($this->db, 0, 1));
        $this->assertFalse(PasswordChangeFlag::markRequired($this->db, -3, 1));
        $this->assertFalse(PasswordChangeFlag::clear($this->db, 0, 1));
        $this->assertFalse(PasswordChangeFlag::isRequired($this->db, 0, 1));
        $this->assertCount(0, $this->markerRows(0));
        $this->assertCount(0, $this->markerRows(-3));
    }
}
