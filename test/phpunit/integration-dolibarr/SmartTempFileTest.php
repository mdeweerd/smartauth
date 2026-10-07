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
}
