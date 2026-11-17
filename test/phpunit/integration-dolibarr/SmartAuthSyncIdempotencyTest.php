<?php

/**
 * Integration tests for SmartAuthSyncIdempotency, the (client_uuid, temp_id,
 * object_type, entity) -> server_id cache that makes sync push creates
 * replayable.
 *
 * Copyright (c) 2026 Eric Seigne <eric.seigne@cap-rel.fr>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Affero General Public License as
 * published by the Free Software Foundation, either version 3 of the
 * License, or (at your option) any later version.
 *
 * @requires PHP >= 8.2
 * @covers \SmartAuthSyncIdempotency
 */

namespace SmartAuth\Tests\IntegrationDolibarr;

class SmartAuthSyncIdempotencyTest extends DolibarrRealTestCase
{
    /** @var \SmartAuthSyncIdempotency */
    private $cache;

    /** @var string */
    private $table;

    protected function setUp(): void
    {
        parent::setUp();
        require_once dirname(__DIR__, 3) . '/class/smartauthsyncidempotency.class.php';
        $this->cache = new \SmartAuthSyncIdempotency($this->db);
        $this->table = MAIN_DB_PREFIX . 'smartauth_sync_idempotency';
    }

    protected function tearDown(): void
    {
        $this->db->query("DELETE FROM " . $this->table);
        parent::tearDown();
    }

    private function insertAged(string $tempId, int $ageSeconds): void
    {
        $sql = "INSERT INTO " . $this->table . " (client_uuid, temp_id, object_type, server_id, fk_user, created_at, entity)";
        $sql .= " VALUES ('client-a', '" . $this->db->escape($tempId) . "', 'thirdparty', 1, 1, '" . $this->db->idate(dol_now() - $ageSeconds) . "', 1)";
        $this->assertNotFalse($this->db->query($sql), $this->db->lasterror());
    }

    public function testUnknownCreateHasNoServerId(): void
    {
        $this->assertNull($this->cache->findServerId('client-a', 'tmp-1', 'thirdparty', 1));
    }

    /**
     * A recorded create is found again with its server id, and the row
     * carries the user and entity it was created for.
     */
    public function testRecordedCreateIsReplayed(): void
    {
        $this->assertTrue($this->cache->record('client-a', 'tmp-1', 'thirdparty', 4242, 7, 1));

        $this->assertSame(4242, $this->cache->findServerId('client-a', 'tmp-1', 'thirdparty', 1));
        $this->assertDatabaseHas('smartauth_sync_idempotency', [
            'client_uuid' => 'client-a', 'temp_id' => 'tmp-1', 'object_type' => 'thirdparty',
            'server_id' => 4242, 'fk_user' => 7, 'entity' => 1,
        ]);
    }

    /**
     * Each part of the key isolates: another client, temp id, object type or
     * entity never sees the server id of this create.
     */
    public function testLookupIsScopedOnEveryKeyPart(): void
    {
        $this->cache->record('client-a', 'tmp-1', 'thirdparty', 4242, 7, 1);

        $this->assertNull($this->cache->findServerId('client-b', 'tmp-1', 'thirdparty', 1), 'client_uuid');
        $this->assertNull($this->cache->findServerId('client-a', 'tmp-2', 'thirdparty', 1), 'temp_id');
        $this->assertNull($this->cache->findServerId('client-a', 'tmp-1', 'contact', 1), 'object_type');
        $this->assertNull($this->cache->findServerId('client-a', 'tmp-1', 'thirdparty', 2), 'entity');
    }

    /**
     * The same temp id reused by two clients maps to two distinct objects.
     */
    public function testTwoClientsReusingATempIdStayIndependent(): void
    {
        $this->assertTrue($this->cache->record('client-a', 'tmp-1', 'thirdparty', 10, 7, 1));
        $this->assertTrue($this->cache->record('client-b', 'tmp-1', 'thirdparty', 20, 8, 1));

        $this->assertSame(10, $this->cache->findServerId('client-a', 'tmp-1', 'thirdparty', 1));
        $this->assertSame(20, $this->cache->findServerId('client-b', 'tmp-1', 'thirdparty', 1));
    }

    /**
     * Quotes in client-controlled values are escaped: they are stored and
     * matched literally, and do not widen the lookup.
     */
    public function testClientValuesAreEscaped(): void
    {
        $tempId = "x' OR '1'='1";
        $this->assertTrue($this->cache->record('client-a', $tempId, 'thirdparty', 99, 7, 1));

        $this->assertSame(99, $this->cache->findServerId('client-a', $tempId, 'thirdparty', 1));
        $this->assertNull($this->cache->findServerId('client-a', "' OR '1'='1", 'thirdparty', 1));
    }

    /**
     * The key is reserved before the create: a second push of the same change
     * cannot reserve it, sees it pending (0), then the created id once the
     * first one completes.
     */
    public function testAReservedKeyIsHeldUntilCompleted(): void
    {
        $this->assertTrue($this->cache->reserve('client-a', 'tmp-r', 'thirdparty', 7, 1));
        $this->assertFalse($this->cache->reserve('client-a', 'tmp-r', 'thirdparty', 7, 1), 'the second reservation of a key is refused');
        $this->assertSame(0, $this->cache->findServerId('client-a', 'tmp-r', 'thirdparty', 1), 'pending while the create runs');

        $this->assertTrue($this->cache->complete('client-a', 'tmp-r', 'thirdparty', 555, 1));
        $this->assertSame(555, $this->cache->findServerId('client-a', 'tmp-r', 'thirdparty', 1));
        $resql = $this->db->query("SELECT COUNT(*) AS nb FROM " . $this->table . " WHERE temp_id = 'tmp-r'");
        $this->assertSame(1, (int) $this->db->fetch_object($resql)->nb, 'a single row per key');
    }

    /**
     * A failed create gives the key back, so the retry can create.
     */
    public function testAReleasedKeyCanBeReservedAgain(): void
    {
        $this->assertTrue($this->cache->reserve('client-a', 'tmp-f', 'thirdparty', 7, 1));
        $this->assertTrue($this->cache->release('client-a', 'tmp-f', 'thirdparty', 1));
        $this->assertNull($this->cache->findServerId('client-a', 'tmp-f', 'thirdparty', 1));
        $this->assertTrue($this->cache->reserve('client-a', 'tmp-f', 'thirdparty', 7, 1));
    }

    /**
     * A reservation left by a killed process is dropped once stale, a fresh
     * one is not; a completed row is never dropped.
     */
    public function testOnlyAStaleReservationIsDropped(): void
    {
        $this->assertTrue($this->cache->reserve('client-a', 'tmp-fresh', 'thirdparty', 7, 1));
        $this->assertFalse($this->cache->dropStalePending('client-a', 'tmp-fresh', 'thirdparty', 1));

        $sql = "INSERT INTO " . $this->table . " (client_uuid, temp_id, object_type, server_id, fk_user, created_at, entity)";
        $sql .= " VALUES ('client-a', 'tmp-stale', 'thirdparty', 0, 7, '" . $this->db->idate(dol_now() - \SmartAuthSyncIdempotency::PENDING_STALE_SECONDS - 60) . "', 1)";
        $this->assertNotFalse($this->db->query($sql), $this->db->lasterror());
        $this->assertTrue($this->cache->dropStalePending('client-a', 'tmp-stale', 'thirdparty', 1));
        $this->assertNull($this->cache->findServerId('client-a', 'tmp-stale', 'thirdparty', 1));

        $this->insertAged('tmp-done', \SmartAuthSyncIdempotency::PENDING_STALE_SECONDS + 60);
        $this->assertFalse($this->cache->dropStalePending('client-a', 'tmp-done', 'thirdparty', 1));
    }

    /**
     * deleteOld() drops rows older than the given age, keeps the recent
     * ones and returns how many it removed.
     */
    public function testDeleteOldPurgesOnlyAgedRows(): void
    {
        $this->insertAged('old-1', 2 * 86400);
        $this->insertAged('old-2', 86400 + 60);
        $this->insertAged('recent', 60);

        $this->assertSame(2, $this->cache->deleteOld(86400));

        $this->assertSame(1, $this->getTableCount('smartauth_sync_idempotency'));
        $this->assertDatabaseHas('smartauth_sync_idempotency', ['temp_id' => 'recent']);
    }

    /**
     * A non positive age is a no-op instead of wiping the whole cache.
     */
    public function testDeleteOldWithNonPositiveAgeDeletesNothing(): void
    {
        $this->insertAged('old', 2 * 86400);

        $this->assertSame(0, $this->cache->deleteOld(0));
        $this->assertSame(0, $this->cache->deleteOld(-5));
        $this->assertSame(1, $this->getTableCount('smartauth_sync_idempotency'));
    }
}
