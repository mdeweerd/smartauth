<?php

namespace SmartAuth\Tests\Http;

use CapRel\DolibarrModuleTests\Http\SessionTestCase;

/**
 * Pages of the module served through a real Dolibarr session
 * (cap-rel/dolibarr-module-tests, SessionTestCase), plus the SmartAuth rows
 * those tests seed: tokens, devices, request log lines.
 *
 * Copyright (c) 2026 Eric Seigne <eric.seigne@cap-rel.fr>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Affero General Public License as
 * published by the Free Software Foundation, either version 3 of the
 * License, or (at your option) any later version.
 *
 * @requires PHP >= 8.2
 */
abstract class SmartAuthSessionTestCase extends SessionTestCase
{
    /** Module id declared by modSmartauth, the appuid of the seeded rows. */
    protected const MODULE_NUMERO = 471029;

    /**
     * Ids of SmartAuth rights, by permission code ('read').
     *
     * @param string[] $codes
     * @return int[]
     */
    protected static function smartauthRights(array $codes): array
    {
        $ids = [];
        foreach ($codes as $code) {
            $ids[] = self::rightIdOf('smartauth', $code);
        }
        return $ids;
    }

    /**
     * Insert an active token (and its device) owned by $userId.
     *
     * @return int rowid of the token
     */
    protected static function seedToken(int $userId, int $entity = 1, string $ip = '10.9.9.9'): int
    {
        $pdo = self::databaseHandle();
        $deviceId = self::seedDevice($userId, $entity, 'Seeded device');

        $pdo->exec("INSERT INTO llx_smartauth_auth"
            . " (appuid, salt, date_creation, date_lastused, date_eol, fk_user_creat, fk_authid,"
            . "  auth_element, token_type, ip, fk_device_id, status, entity)"
            . " VALUES (" . self::MODULE_NUMERO . ", 'salt', '2026-01-01 00:00:00', '2026-01-01 00:00:00',"
            . " '2099-01-01 00:00:00', " . $userId . ", " . $userId . ", 'user', 'access',"
            . " " . $pdo->quote($ip) . ", " . $deviceId . ", 1, " . $entity . ")");
        return (int) $pdo->lastInsertId();
    }

    /**
     * Insert a device owned by $userId.
     *
     * @return int rowid of the device
     */
    protected static function seedDevice(int $userId, int $entity, string $label): int
    {
        $pdo = self::databaseHandle();
        $pdo->exec("INSERT INTO llx_smartauth_devices (entity, ref, label, uuid, fk_user_creat, date_creation, status)"
            . " VALUES (" . $entity . ", " . $pdo->quote('DEV-' . uniqid()) . ", " . $pdo->quote($label) . ", "
            . $pdo->quote('uuid-' . uniqid('', true)) . ", " . $userId . ", '2026-01-01 00:00:00', 1)");
        return (int) $pdo->lastInsertId();
    }

    /**
     * Insert a log line pointing at $tokenId.
     *
     * @return int rowid of the log line
     */
    protected static function seedLog(int $tokenId, int $entity, string $url): int
    {
        $pdo = self::databaseHandle();
        $pdo->exec("INSERT INTO llx_smartauth_logs"
            . " (appuid, fk_key, entity, dol_element, ip, method, http_status, bytes_sent,"
            . "  content_type, url_requested, fk_device_id)"
            . " VALUES (" . self::MODULE_NUMERO . ", " . $tokenId . ", " . $entity . ", 'user', '10.7.7.7',"
            . " 'GET', 200, 10, 'json', " . $pdo->quote($url) . ", 0)");
        return (int) $pdo->lastInsertId();
    }

    /**
     * Status of a token row, null when the row does not exist.
     */
    protected static function tokenStatus(int $tokenId): ?int
    {
        $stmt = self::databaseHandle()->query("SELECT status FROM llx_smartauth_auth WHERE rowid = " . $tokenId);
        $value = $stmt === false ? false : $stmt->fetchColumn();
        return $value === false ? null : (int) $value;
    }
}
