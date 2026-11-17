<?php

/**
 * smartauthsyncidempotency.class.php
 *
 * Tiny data-access helper for the llx_smartauth_sync_idempotency table.
 *
 * Backs idempotency of the 'create' action on POST /sync/push: when a client
 * retries a push after a 2xx response was lost on the wire, the original
 * server_id is replayed (keyed on client_uuid + temp_id + object_type)
 * instead of inserting a duplicate object.
 *
 * The key is reserved BEFORE the object is created (reserve(), a row with
 * server_id = 0), then completed with the real id (complete()) or released
 * when the create fails (release()). Two concurrent pushes of the same create
 * cannot both create the object: only one reservation survives.
 *   - MySQL/PG: the UNIQUE INDEX uk_sync_idempotency refuses the second INSERT.
 *   - Without the index (Dolibarr's SQLite translator used in tests does not
 *     load the .key.sql files), reserve() keeps the lowest rowid of the key
 *     and the loser deletes its own row.
 * A reservation left by a killed process is dropped after
 * PENDING_STALE_SECONDS (dropStalePending()).
 *
 * Cleanup is driven by SmartAuth::doScheduledJob() -> deleteOld(86400).
 *
 * Copyright (c) 2026 Eric Seigne <eric.seigne@cap-rel.fr>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Affero General Public License as
 * published by the Free Software Foundation, either version 3 of the
 * License, or (at your option) any later version.
 */

class SmartAuthSyncIdempotency
{
    private const TABLE = 'smartauth_sync_idempotency';

    /** A reservation older than this is considered abandoned */
    public const PENDING_STALE_SECONDS = 600;

    /**
     * @var \DoliDB
     */
    private $db;

    /**
     * @param \DoliDB $db Database handle
     */
    public function __construct($db)
    {
        $this->db = $db;
    }

    /**
     * Return the server_id previously created for this (client_uuid, temp_id,
     * object_type, entity), 0 while a reservation is pending (the create is
     * running elsewhere), or null if this create has not been seen before.
     *
     * @param  string $clientUuid Client UUID
     * @param  string $tempId     Client-side temporary id of the change
     * @param  string $objectType Syncable object type
     * @param  int    $entity     Entity the object was created in
     * @return int|null           Existing server_id, 0 when pending, or null
     */
    public function findServerId(string $clientUuid, string $tempId, string $objectType, int $entity): ?int
    {
        $sql = "SELECT server_id FROM " . MAIN_DB_PREFIX . self::TABLE;
        $sql .= " WHERE client_uuid = '" . $this->db->escape($clientUuid) . "'";
        $sql .= " AND temp_id = '" . $this->db->escape($tempId) . "'";
        $sql .= " AND object_type = '" . $this->db->escape($objectType) . "'";
        $sql .= " AND entity = " . ((int) $entity);

        $resql = $this->db->query($sql);
        if (!$resql) {
            dol_syslog('[SmartAuth] SmartAuthSyncIdempotency: findServerId failed: ' . $this->db->lasterror(), LOG_ERR);
            return null;
        }
        $obj = $this->db->fetch_object($resql);
        $this->db->free($resql);
        if (!$obj) {
            return null;
        }
        return (int) $obj->server_id;
    }

    /**
     * Record the mapping after a successful create. A duplicate (a concurrent
     * retry that slipped past findServerId and hit the unique index) is not an
     * error: the mapping already exists with the same server_id.
     *
     * @return bool True if a row was inserted, false on duplicate/failure
     */
    public function record(string $clientUuid, string $tempId, string $objectType, int $serverId, int $fkUser, int $entity): bool
    {
        $now = dol_now();

        $sql = "INSERT INTO " . MAIN_DB_PREFIX . self::TABLE;
        $sql .= " (client_uuid, temp_id, object_type, server_id, fk_user, created_at, entity)";
        $sql .= " VALUES ('" . $this->db->escape($clientUuid) . "',";
        $sql .= " '" . $this->db->escape($tempId) . "',";
        $sql .= " '" . $this->db->escape($objectType) . "',";
        $sql .= " " . ((int) $serverId) . ",";
        $sql .= " " . ((int) $fkUser) . ",";
        $sql .= " '" . $this->db->idate($now) . "',";
        $sql .= " " . ((int) $entity) . ")";

        $resql = $this->db->query($sql);
        if (!$resql) {
            dol_syslog('[SmartAuth] SmartAuthSyncIdempotency: record failed (likely duplicate): ' . $this->db->lasterror(), LOG_DEBUG);
            return false;
        }
        return true;
    }

    /**
     * SQL condition selecting the row of one key.
     */
    private function keyWhere(string $clientUuid, string $tempId, string $objectType, int $entity): string
    {
        $sql = " WHERE client_uuid = '" . $this->db->escape($clientUuid) . "'";
        $sql .= " AND temp_id = '" . $this->db->escape($tempId) . "'";
        $sql .= " AND object_type = '" . $this->db->escape($objectType) . "'";
        $sql .= " AND entity = " . ((int) $entity);
        return $sql;
    }

    /**
     * Reserve the key before creating the object.
     *
     * @return bool True when this call owns the key, false when another
     *              request holds it (or on failure)
     */
    public function reserve(string $clientUuid, string $tempId, string $objectType, int $fkUser, int $entity): bool
    {
        $sql = "INSERT INTO " . MAIN_DB_PREFIX . self::TABLE;
        $sql .= " (client_uuid, temp_id, object_type, server_id, fk_user, created_at, entity)";
        $sql .= " VALUES ('" . $this->db->escape($clientUuid) . "',";
        $sql .= " '" . $this->db->escape($tempId) . "',";
        $sql .= " '" . $this->db->escape($objectType) . "',";
        $sql .= " 0,";
        $sql .= " " . ((int) $fkUser) . ",";
        $sql .= " '" . $this->db->idate(dol_now()) . "',";
        $sql .= " " . ((int) $entity) . ")";
        if (!$this->db->query($sql)) {
            dol_syslog('[SmartAuth] SmartAuthSyncIdempotency: reserve refused (key already held): ' . $this->db->lasterror(), LOG_DEBUG);
            return false;
        }
        $myId = (int) $this->db->last_insert_id(MAIN_DB_PREFIX . self::TABLE);

        // Without the unique index two reservations can coexist: the lowest
        // rowid wins, the other one withdraws.
        $sql = "SELECT MIN(rowid) AS first_id FROM " . MAIN_DB_PREFIX . self::TABLE;
        $sql .= $this->keyWhere($clientUuid, $tempId, $objectType, $entity);
        $resql = $this->db->query($sql);
        $obj = $resql ? $this->db->fetch_object($resql) : null;
        if (!$obj) {
            dol_syslog('[SmartAuth] SmartAuthSyncIdempotency: reserve check failed: ' . $this->db->lasterror(), LOG_ERR);
            $this->db->query("DELETE FROM " . MAIN_DB_PREFIX . self::TABLE . " WHERE rowid = " . $myId);
            return false;
        }
        if ((int) $obj->first_id !== $myId) {
            $this->db->query("DELETE FROM " . MAIN_DB_PREFIX . self::TABLE . " WHERE rowid = " . $myId);
            dol_syslog('[SmartAuth] SmartAuthSyncIdempotency: reserve lost to a concurrent request', LOG_DEBUG);
            return false;
        }
        return true;
    }

    /**
     * Store the id of the object created under a reservation.
     */
    public function complete(string $clientUuid, string $tempId, string $objectType, int $serverId, int $entity): bool
    {
        $sql = "UPDATE " . MAIN_DB_PREFIX . self::TABLE . " SET server_id = " . ((int) $serverId);
        $sql .= $this->keyWhere($clientUuid, $tempId, $objectType, $entity);
        $sql .= " AND server_id = 0";
        if (!$this->db->query($sql)) {
            dol_syslog('[SmartAuth] SmartAuthSyncIdempotency: complete failed: ' . $this->db->lasterror(), LOG_ERR);
            return false;
        }
        return true;
    }

    /**
     * Give a reservation back after a failed create, so a retry can run.
     */
    public function release(string $clientUuid, string $tempId, string $objectType, int $entity): bool
    {
        $sql = "DELETE FROM " . MAIN_DB_PREFIX . self::TABLE;
        $sql .= $this->keyWhere($clientUuid, $tempId, $objectType, $entity);
        $sql .= " AND server_id = 0";
        if (!$this->db->query($sql)) {
            dol_syslog('[SmartAuth] SmartAuthSyncIdempotency: release failed: ' . $this->db->lasterror(), LOG_ERR);
            return false;
        }
        return true;
    }

    /**
     * Drop the reservation of a key if it is older than PENDING_STALE_SECONDS
     * (its process died between reserve() and complete()/release()).
     *
     * @return bool True when a stale reservation was dropped
     */
    public function dropStalePending(string $clientUuid, string $tempId, string $objectType, int $entity): bool
    {
        $sql = "DELETE FROM " . MAIN_DB_PREFIX . self::TABLE;
        $sql .= $this->keyWhere($clientUuid, $tempId, $objectType, $entity);
        $sql .= " AND server_id = 0";
        $sql .= " AND created_at < '" . $this->db->idate(dol_now() - self::PENDING_STALE_SECONDS) . "'";
        $resql = $this->db->query($sql);
        if (!$resql) {
            dol_syslog('[SmartAuth] SmartAuthSyncIdempotency: dropStalePending failed: ' . $this->db->lasterror(), LOG_ERR);
            return false;
        }
        return $this->db->affected_rows($resql) > 0;
    }

    /**
     * Drop rows older than $maxAgeSeconds (based on created_at). Called from
     * SmartAuth::doScheduledJob() to keep the cache bounded.
     *
     * @return int Rows deleted, or -1 on failure
     */
    public function deleteOld(int $maxAgeSeconds = 86400): int
    {
        if ($maxAgeSeconds <= 0) {
            return 0;
        }
        $cutoff = dol_now() - $maxAgeSeconds;
        $sql = "DELETE FROM " . MAIN_DB_PREFIX . self::TABLE;
        $sql .= " WHERE created_at < '" . $this->db->idate($cutoff) . "'";

        $resql = $this->db->query($sql);
        if (!$resql) {
            dol_syslog('[SmartAuth] SmartAuthSyncIdempotency: deleteOld failed', LOG_ERR);
            return -1;
        }
        return (int) $this->db->affected_rows($resql);
    }
}
