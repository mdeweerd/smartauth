<?php

namespace SmartAuth\Tests\Http;

/**
 * Mass actions of the devices sub-tab of the SmartAuth tab (user_tab.php) on
 * the logical devices of the user (llx_smartauth_user_devices), posted over
 * HTTP with a real Dolibarr session, as the browser sends them.
 *
 * Revoke disables a device and keeps its row, delete removes the row, for one
 * device or for a selection. A device of another user slipped into the
 * selection of one's own card is left untouched, without an error.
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
class UserTabUserDevicesHttpTest extends SmartAuthSessionTestCase
{
    /** Admin is rowid 1 in the shipped database. */
    private const ADMIN_ID = 1;

    private const TAB_URL = '/custom/smartauth/user_tab.php?id=1';

    /** @var int User owning the foreign devices */
    private static int $otherUserId = 0;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        $pdo = self::databaseHandle();
        $pdo->exec("INSERT INTO llx_user (entity, login, lastname, firstname, statut, datec, admin)"
            . " VALUES (1, 'usertab_devices_other', 'Other', 'Devices', 1, '2026-01-01 00:00:00', 0)");
        self::$otherUserId = (int) $pdo->lastInsertId();
    }

    /**
     * @return int rowid of the logical device
     */
    private static function seedUserDevice(int $userId, string $label): int
    {
        $pdo = self::databaseHandle();
        $pdo->exec("INSERT INTO llx_smartauth_user_devices (fk_user, label, icon, date_creation, status, entity)"
            . " VALUES (" . $userId . ", " . $pdo->quote($label . ' ' . uniqid()) . ", 'phone', '2026-01-01 00:00:00', 1, 1)");
        return (int) $pdo->lastInsertId();
    }

    /**
     * Status of a logical device, null when its row is gone.
     */
    private static function userDeviceStatus(int $rowid): ?int
    {
        $value = self::databaseHandle()->query("SELECT status FROM llx_smartauth_user_devices WHERE rowid = " . $rowid)->fetchColumn();
        return $value === false ? null : (int) $value;
    }

    /**
     * POST the "revoke" mass action of the list with the CSRF token of the page.
     *
     * @param int[] $deviceIds
     */
    private function revoke(array $deviceIds, bool $withToken = true): void
    {
        $this->postList(['massaction' => 'revoke', 'confirmmassaction' => 'Confirm', 'toselect' => $deviceIds], $withToken);
    }

    /**
     * POST the confirmed deletion of a selection ("deletedevices").
     *
     * @param int[] $deviceIds
     */
    private function delete(array $deviceIds, bool $withToken = true): void
    {
        $this->postList(['action' => 'deletedevices', 'confirm' => 'yes', 'toselect' => $deviceIds], $withToken);
    }

    /**
     * @param array<string, mixed> $fields
     */
    private function postList(array $fields, bool $withToken): void
    {
        if ($withToken) {
            $fields['token'] = self::csrfToken(self::adminLogin(), self::TAB_URL);
        }
        self::requestAs(self::adminLogin(), 'POST', self::TAB_URL, $fields);
    }

    /**
     * @group SMA-005
     */
    public function testRevokeDisablesTheDeviceAndKeepsItsRow(): void
    {
        $device = self::seedUserDevice(self::ADMIN_ID, 'Revoked phone');

        $this->revoke([$device]);

        $this->assertSame(9, self::userDeviceStatus($device), 'Revoke must disable the device, not remove it');
    }

    /**
     * @group SMA-005
     */
    public function testDeleteRemovesTheDeviceRow(): void
    {
        $device = self::seedUserDevice(self::ADMIN_ID, 'Deleted phone');

        $this->delete([$device]);

        $this->assertNull(self::userDeviceStatus($device), 'Delete must remove the row, not only disable it');
    }

    /**
     * @group SMA-005
     */
    public function testMassRevokeRevokesOnlyTheSelection(): void
    {
        $selected = self::seedUserDevice(self::ADMIN_ID, 'Selected phone');
        $kept = self::seedUserDevice(self::ADMIN_ID, 'Unselected phone');

        $this->revoke([$selected]);

        $this->assertSame(9, self::userDeviceStatus($selected));
        $this->assertSame(1, self::userDeviceStatus($kept), 'A device left unchecked must stay active');
    }

    /**
     * @group SMA-005
     */
    public function testMassDeleteDeletesOnlyTheSelection(): void
    {
        $first = self::seedUserDevice(self::ADMIN_ID, 'First phone');
        $second = self::seedUserDevice(self::ADMIN_ID, 'Second phone');
        $kept = self::seedUserDevice(self::ADMIN_ID, 'Unselected phone');

        $this->delete([$first, $second]);

        $this->assertNull(self::userDeviceStatus($first));
        $this->assertNull(self::userDeviceStatus($second));
        $this->assertSame(1, self::userDeviceStatus($kept), 'A device left unchecked must stay');
    }

    /**
     * @group SMA-005
     */
    public function testADeviceOfAnotherUserIsLeftUntouched(): void
    {
        $foreign = self::seedUserDevice(self::$otherUserId, 'Foreign phone');
        $own = self::seedUserDevice(self::ADMIN_ID, 'Own phone');

        $this->revoke([$foreign]);
        $this->delete([$foreign, $own]);

        $this->assertSame(1, self::userDeviceStatus($foreign), 'The device of another user must be neither revoked nor deleted');
        $this->assertNull(self::userDeviceStatus($own), 'The own device of the same selection is still deleted');
    }

    public function testAnActionWithoutCsrfTokenIsRefused(): void
    {
        $device = self::seedUserDevice(self::ADMIN_ID, 'Forged phone');

        $this->delete([$device], false);
        $this->revoke([$device], false);

        $this->assertSame(1, self::userDeviceStatus($device), 'A cross-site POST must neither delete nor revoke a device');
    }
}
