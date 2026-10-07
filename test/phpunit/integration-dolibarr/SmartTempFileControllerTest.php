<?php

/**
 * Integration tests for SmartTempFileController: who may download or delete a
 * temporary file, and what the JSON download returns.
 *
 * The success path of downloadBinary() closes the database and calls exit()
 * after streaming, so it cannot run inside the suite; only its refusals are
 * covered here (the Content-Disposition value it sends is covered by
 * test/phpunit/unit/ContentDispositionTest.php).
 *
 * Copyright (c) 2026 Eric Seigne <eric.seigne@cap-rel.fr>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Affero General Public License as
 * published by the Free Software Foundation, either version 3 of the
 * License, or (at your option) any later version.
 *
 * @requires PHP >= 8.2
 * @covers \SmartAuth\Api\SmartTempFileController
 */

namespace SmartAuth\Tests\IntegrationDolibarr;

require_once __DIR__ . '/../../../api/SmartTempFile.php';
require_once __DIR__ . '/../../../api/SmartTempFileController.php';

use SmartAuth\Api\SmartTempFile;
use SmartAuth\Api\SmartTempFileController;

class SmartTempFileControllerTest extends DolibarrRealTestCase
{
    /** @var SmartTempFileController */
    private $controller;

    /** @var string[] Tokens created by the current test */
    private $tokens = [];

    /** @var \User */
    private $owner;

    /** @var \User */
    private $other;

    protected function setUp(): void
    {
        parent::setUp();
        $this->controller = new SmartTempFileController();
        $this->owner = $this->createTestUser();
        $this->other = $this->createTestUser();
    }

    protected function tearDown(): void
    {
        foreach ($this->tokens as $token) {
            SmartTempFile::delete($token);
        }
        $this->tokens = [];
        parent::tearDown();
    }

    private function storeFor(\User $u, string $content = 'payload', string $name = 'report.pdf'): string
    {
        $token = SmartTempFile::store($content, $name, 600, (int) $u->id);
        $this->tokens[] = $token;
        return $token;
    }

    private function storageDir(): string
    {
        $m = new \ReflectionMethod(SmartTempFile::class, 'getStorageDir');
        $m->setAccessible(true);
        return (string) $m->invoke(null);
    }

    private function patchMetadata(string $token, array $changes): void
    {
        $metaFile = $this->storageDir() . '/' . $token . '.json';
        $meta = json_decode((string) file_get_contents($metaFile), true);
        file_put_contents($metaFile, json_encode(array_merge($meta, $changes)));
    }

    /**
     * The owner gets the content base64 encoded with its name and type.
     */
    public function testOwnerDownloadsTheContentAsBase64(): void
    {
        $token = $this->storeFor($this->owner, "%PDF-1.4\n\x00\xff", 'invoice.pdf');

        [$body, $code] = $this->controller->download(['token' => $token, 'user' => $this->owner]);

        $this->assertSame(200, $code, json_encode($body));
        $this->assertSame('invoice.pdf', $body['filename']);
        $this->assertSame('application/pdf', $body['content-type']);
        $this->assertSame(11, (int) $body['filesize']);
        $this->assertSame('base64', $body['encoding']);
        $this->assertSame("%PDF-1.4\n\x00\xff", base64_decode($body['content'], true));
    }

    /**
     * Another user gets the same 404 as for an unknown token: the response
     * does not reveal that the file exists.
     */
    public function testAnotherUserCannotDownload(): void
    {
        $token = $this->storeFor($this->owner);

        [$foreign, $foreignCode] = $this->controller->download(['token' => $token, 'user' => $this->other]);
        [$unknown, $unknownCode] = $this->controller->download(['token' => str_repeat('b', 64), 'user' => $this->other]);

        $this->assertSame(404, $foreignCode);
        $this->assertSame($unknown, $foreign);
        $this->assertSame(404, $unknownCode);
        $this->assertArrayNotHasKey('content', $foreign);
    }

    public function testMissingTokenIsABadRequest(): void
    {
        [$body, $code] = $this->controller->download(['user' => $this->owner]);
        $this->assertSame(400, $code);
        $this->assertSame('Missing token', $body['error']);

        [, $code] = $this->controller->downloadBinary(['token' => '', 'user' => $this->owner]);
        $this->assertSame(400, $code);

        [, $code] = $this->controller->delete(['user' => $this->owner]);
        $this->assertSame(400, $code);
    }

    /**
     * An expired file is answered 404, even to its owner.
     */
    public function testExpiredFileIsNotFound(): void
    {
        $token = $this->storeFor($this->owner);
        $this->patchMetadata($token, ['expires' => time() - 1]);

        [$body, $code] = $this->controller->download(['token' => $token, 'user' => $this->owner]);

        $this->assertSame(404, $code);
        $this->assertSame('File not found or expired', $body['error']);
    }

    /**
     * Files above 50 MB are refused in base64 mode (413) and the caller is
     * pointed to the binary route.
     */
    public function testOversizedFileIsRefusedInBase64Mode(): void
    {
        $token = $this->storeFor($this->owner);
        $this->patchMetadata($token, ['filesize' => 50 * 1024 * 1024 + 1]);

        [$body, $code] = $this->controller->download(['token' => $token, 'user' => $this->owner]);

        $this->assertSame(413, $code);
        $this->assertArrayNotHasKey('content', $body);
    }

    /**
     * The binary route refuses another user and an unknown token before
     * sending anything; the database stays usable.
     */
    public function testBinaryDownloadRefusesForeignAndUnknownTokens(): void
    {
        $token = $this->storeFor($this->owner);

        [$body, $code] = $this->controller->downloadBinary(['token' => $token, 'user' => $this->other]);
        $this->assertSame(404, $code);
        $this->assertSame('File not found or expired', $body['error']);

        [, $code] = $this->controller->downloadBinary(['token' => str_repeat('c', 64), 'user' => $this->owner]);
        $this->assertSame(404, $code);

        $this->assertNotFalse($this->db->query('SELECT 1'), 'The database was closed on a refused download');
    }

    /**
     * Only the owner can delete a file; a refused delete leaves it in place.
     */
    public function testOnlyTheOwnerCanDelete(): void
    {
        $token = $this->storeFor($this->owner);

        [$body, $code] = $this->controller->delete(['token' => $token, 'user' => $this->other]);
        $this->assertSame(404, $code);
        $this->assertSame('File not found or access denied', $body['error']);
        $this->assertIsArray(SmartTempFile::get($token, (int) $this->owner->id), 'A foreign delete removed the file');

        [$body, $code] = $this->controller->delete(['token' => $token, 'user' => $this->owner]);
        $this->assertSame(200, $code);
        $this->assertSame('File deleted', $body['message']);
        $this->assertNull(SmartTempFile::get($token, (int) $this->owner->id));
        $this->assertFileDoesNotExist($this->storageDir() . '/' . $token . '.dat');

        // Deleting twice answers 404, not a success.
        [, $code] = $this->controller->delete(['token' => $token, 'user' => $this->owner]);
        $this->assertSame(404, $code);
    }
}
