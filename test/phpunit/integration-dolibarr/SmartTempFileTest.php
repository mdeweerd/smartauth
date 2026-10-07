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
}
