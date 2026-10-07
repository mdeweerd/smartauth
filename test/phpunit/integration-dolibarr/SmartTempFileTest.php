<?php

namespace SmartAuth\Tests\IntegrationDolibarr;

require_once __DIR__ . '/../../../api/SmartTempFile.php';

use SmartAuth\Api\SmartTempFile;

/**
 * Temporary files of SmartTempFile, served back by SmartTempFileController.
 *
 * Copyright (c) 2026 Eric Seigne <eric.seigne@cap-rel.fr>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Affero General Public License as
 * published by the Free Software Foundation, either version 3 of the
 * License, or (at your option) any later version.
 *
 * @covers \SmartAuth\Api\SmartTempFile
 */
class SmartTempFileTest extends DolibarrRealTestCase
{
    public function testStoredNameIsSanitized(): void
    {
        $token = SmartTempFile::store('content', "../../evil\"name\r\n.pdf", 60, (int) $this->testUser->id);

        try {
            $info = SmartTempFile::get($token, (int) $this->testUser->id);
            $this->assertIsArray($info);
            $this->assertDoesNotMatchRegularExpression('#[/\\\\"\r\n]#', $info['filename'], 'Stored name: ' . json_encode($info['filename']));
            $this->assertStringEndsWith('.pdf', $info['filename']);
        } finally {
            SmartTempFile::delete($token);
        }
    }

    public function testContentRoundTrip(): void
    {
        $token = SmartTempFile::store('hello', 'report.txt', 60, (int) $this->testUser->id);

        try {
            $info = SmartTempFile::get($token, (int) $this->testUser->id);
            $this->assertSame('report.txt', $info['filename']);
            $this->assertSame('hello', file_get_contents($info['filepath']));
        } finally {
            SmartTempFile::delete($token);
        }
    }

    /**
     * A file owned by a user is refused when nobody is identified (no user
     * id given, no global $user): unknown is not "anyone".
     */
    public function testAnOwnedFileIsRefusedWhenNoUserIsKnown(): void
    {
        global $user;

        $token = SmartTempFile::store('secret', 'owned.txt', 60, (int) $this->testUser->id);
        $savedUser = $user;
        $user = null;
        try {
            $this->assertNull(SmartTempFile::get($token), 'An owned file was served to an unidentified caller');
        } finally {
            $user = $savedUser;
            SmartTempFile::delete($token);
        }
    }

    private function callStorageDir()
    {
        $m = new \ReflectionMethod(SmartTempFile::class, 'getStorageDir');
        $m->setAccessible(true);
        return $m->invoke(null);
    }

    /**
     * Without a module data root, temp files must not land in the shared
     * system temp dir.
     */
    public function testStorageIsRefusedWithoutModuleDataRoot(): void
    {
        global $conf;

        $saved = $conf->smartauth->dir_output;
        $conf->smartauth->dir_output = '';
        try {
            $this->assertNull($this->callStorageDir());
        } finally {
            $conf->smartauth->dir_output = $saved;
        }
    }

    /**
     * The deny file must work on Apache 2.4 without mod_access_compat,
     * including on directories created by an older release.
     */
    public function testStorageDenyFileUsesApache24Syntax(): void
    {
        $dir = $this->callStorageDir();
        $this->assertNotNull($dir);
        file_put_contents($dir . '/.htaccess', "Deny from all\n");
        $dir = $this->callStorageDir();
        $this->assertStringContainsString('Require all denied', (string) file_get_contents($dir . '/.htaccess'));
    }

    /**
     * Rewrite the stored metadata of a token, to simulate the passing of time
     * without sleeping.
     */
    private function patchMetadata(string $token, array $changes): void
    {
        $metaFile = $this->callStorageDir() . '/' . $token . '.json';
        $meta = json_decode((string) file_get_contents($metaFile), true);
        file_put_contents($metaFile, json_encode(array_merge($meta, $changes)));
    }

    private function filesExist(string $token): bool
    {
        $dir = $this->callStorageDir();
        return file_exists($dir . '/' . $token . '.dat') || file_exists($dir . '/' . $token . '.json');
    }

    /**
     * A TTL below one minute is raised to 60 s, one above a day is capped at
     * 24 h, no TTL means the one hour default.
     */
    public function testTtlIsClampedBetweenOneMinuteAndOneDay(): void
    {
        $uid = (int) $this->testUser->id;
        $cases = [[1, 60], [999999, SmartTempFile::MAX_TTL], [null, SmartTempFile::DEFAULT_TTL]];
        foreach ($cases as [$ttl, $expected]) {
            $before = time();
            $token = SmartTempFile::store('x', 'ttl.txt', $ttl, $uid);
            $after = time();
            try {
                $info = SmartTempFile::get($token, $uid);
                $this->assertGreaterThanOrEqual($before + $expected, $info['expires'], 'ttl ' . var_export($ttl, true));
                $this->assertLessThanOrEqual($after + $expected, $info['expires'], 'ttl ' . var_export($ttl, true));
            } finally {
                SmartTempFile::delete($token);
            }
        }
    }

    /**
     * An expired file is not served, and reading it removes it from disk.
     */
    public function testExpiredFileIsRefusedAndRemoved(): void
    {
        $uid = (int) $this->testUser->id;
        $token = SmartTempFile::store('old', 'old.txt', 60, $uid);
        try {
            $this->patchMetadata($token, ['expires' => time() - 10]);

            $this->assertNull(SmartTempFile::get($token, $uid));
            $this->assertFalse($this->filesExist($token), 'Expired file left on disk after a read');
        } finally {
            SmartTempFile::delete($token);
        }
    }

    /**
     * Another identified user cannot read a file owned by someone else, the
     * owner still can.
     */
    public function testFileOwnedByAnotherUserIsRefused(): void
    {
        $owner = $this->createTestUser();
        $other = $this->createTestUser();
        $token = SmartTempFile::store('private', 'private.txt', 60, (int) $owner->id);
        try {
            $this->assertNull(SmartTempFile::get($token, (int) $other->id));
            $this->assertIsArray(SmartTempFile::get($token, (int) $owner->id));
            $this->assertTrue($this->filesExist($token), 'A refused read must not delete the owner file');
        } finally {
            SmartTempFile::delete($token);
        }
    }

    /**
     * Without an explicit user id, the owner is the global $user.
     */
    public function testOwnerDefaultsToTheGlobalUser(): void
    {
        global $user;

        $owner = $this->createTestUser();
        $saved = $user;
        $user = $owner;
        try {
            $token = SmartTempFile::store('mine', 'mine.txt', 60);
        } finally {
            $user = $saved;
        }
        try {
            $info = SmartTempFile::get($token, (int) $owner->id);
            $this->assertSame((int) $owner->id, (int) $info['user_id']);
            $this->assertNull(SmartTempFile::get($token, (int) $this->testUser->id));
        } finally {
            SmartTempFile::delete($token);
        }
    }

    /**
     * A file created in one entity is not served from another entity.
     */
    public function testFileFromAnotherEntityIsRefused(): void
    {
        global $conf;

        $uid = (int) $this->testUser->id;
        $token = SmartTempFile::store('e1', 'entity.txt', 60, $uid);
        $savedEntity = $conf->entity;
        try {
            $conf->entity = 2;
            $this->assertNull(SmartTempFile::get($token, $uid));
            $conf->entity = $savedEntity;
            $this->assertIsArray(SmartTempFile::get($token, $uid));
        } finally {
            $conf->entity = $savedEntity;
            SmartTempFile::delete($token);
        }
    }

    /**
     * Unknown, too short or malformed tokens resolve to nothing.
     */
    public function testUnknownOrMalformedTokenReturnsNull(): void
    {
        $this->assertNull(SmartTempFile::get(str_repeat('a', 64), (int) $this->testUser->id));
        $this->assertNull(SmartTempFile::get('short', (int) $this->testUser->id));
        $this->assertNull(SmartTempFile::get('', (int) $this->testUser->id));
    }

    /**
     * delete() removes both the content and the metadata; the token is dead
     * afterwards. Malformed tokens are refused instead of touching the disk.
     */
    public function testDeleteRemovesTheFile(): void
    {
        $uid = (int) $this->testUser->id;
        $token = SmartTempFile::store('bye', 'bye.txt', 60, $uid);

        $this->assertTrue(SmartTempFile::delete($token));
        $this->assertFalse($this->filesExist($token));
        $this->assertNull(SmartTempFile::get($token, $uid));

        $this->assertFalse(SmartTempFile::delete('../../etc'));
        $this->assertFalse(SmartTempFile::delete('short'));
    }

    /**
     * Path separators are stripped from the token: a traversal attempt built
     * on a valid token still points at that token only.
     */
    public function testTokenIsSanitizedBeforeBuildingThePath(): void
    {
        $uid = (int) $this->testUser->id;
        $token = SmartTempFile::store('safe', 'safe.txt', 60, $uid);
        try {
            $info = SmartTempFile::get('../' . $token, $uid);
            $this->assertIsArray($info);
            $this->assertSame($this->callStorageDir() . '/' . $token . '.dat', $info['filepath']);
        } finally {
            SmartTempFile::delete($token);
        }
    }

    /**
     * cleanup() purges expired files only and reports how many it removed.
     */
    public function testCleanupRemovesOnlyExpiredFiles(): void
    {
        $uid = (int) $this->testUser->id;
        $expired = SmartTempFile::store('old', 'old.txt', 60, $uid);
        $live = SmartTempFile::store('new', 'new.txt', 60, $uid);
        try {
            $this->patchMetadata($expired, ['expires' => time() - 10]);

            $this->assertGreaterThanOrEqual(1, SmartTempFile::cleanup());
            $this->assertFalse($this->filesExist($expired), 'Expired file survived cleanup');
            $this->assertIsArray(SmartTempFile::get($live, $uid), 'Live file removed by cleanup');
        } finally {
            SmartTempFile::delete($expired);
            SmartTempFile::delete($live);
        }
    }

    /**
     * The stored metadata reflects the content: size and mimetype from the
     * file name.
     */
    public function testMetadataDescribesTheContent(): void
    {
        $uid = (int) $this->testUser->id;
        $token = SmartTempFile::store('%PDF-1.', 'doc.pdf', 60, $uid);
        try {
            $info = SmartTempFile::get($token, $uid);
            $this->assertSame(7, (int) $info['filesize']);
            $this->assertSame('application/pdf', $info['mimetype']);
            $this->assertSame(64, strlen($token));
            $this->assertMatchesRegularExpression('/^[0-9a-f]+$/', $token);
        } finally {
            SmartTempFile::delete($token);
        }
    }
}
