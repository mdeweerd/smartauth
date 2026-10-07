<?php

/**
 * Code without caller found by the audit: kept around, it had to be read,
 * maintained and secured (one of them ended with a bare exit(1)).
 *
 * Copyright (c) 2026 Eric Seigne <eric.seigne@cap-rel.fr>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Affero General Public License as
 * published by the Free Software Foundation, either version 3 of the
 * License, or (at your option) any later version.
 */

namespace SmartAuth\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * @coversNothing
 */
class DeadCodeContractTest extends TestCase
{
    public function testDeadFilesAreGone(): void
    {
        $root = dirname(__DIR__, 3);
        foreach (array('api/AdvancedRateLimiter.php', 'api/RefreshTokenMonitoring.php', 'api/RedisRateLimiter.php') as $file) {
            $this->assertFileDoesNotExist($root . '/' . $file);
        }
    }

    /**
     * @dataProvider deadMethodProvider
     */
    public function testDeadMethodsAreGone(string $file, string $method): void
    {
        $src = (string) file_get_contents(dirname(__DIR__, 3) . '/' . $file);

        $this->assertDoesNotMatchRegularExpression('/function\s+' . preg_quote($method, '/') . '\s*\(/', $src);
    }

    /**
     * @return array<string,array{0:string,1:string}>
     */
    public function deadMethodProvider(): array
    {
        return array(
            '_FetchUserWithRights' => array('api/AuthController.php', '_FetchUserWithRights'),
            'newThirdpartKey'      => array('api/AuthController.php', 'newThirdpartKey'),
            '_extractJtiFromToken' => array('api/AuthController.php', '_extractJtiFromToken'),
            '_validateUUID'        => array('api/AuthController.php', '_validateUUID'),
            'sanitize'             => array('api/InputSanitizer.php', 'sanitize'),
            'getSchemaForModule'   => array('api/ValidationSchemas.php', 'getSchemaForModule'),
        );
    }
}
