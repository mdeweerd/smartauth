<?php

/**
 * checkLimit() then recordAttempt() leaves a window where concurrent requests
 * all read "under the limit" before any of them is recorded: the controllers
 * must go through RateLimiter::enforceLimit(), which records first.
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
class RateLimitAtomicityContractTest extends TestCase
{
    /**
     * @dataProvider controllerProvider
     */
    public function testControllerUsesTheAtomicLimit(string $file): void
    {
        $src = (string) file_get_contents(dirname(__DIR__, 3) . '/' . $file);

        $this->assertStringNotContainsString('->checkLimit(', $src, $file . ' still checks then records');
        $this->assertStringContainsString('->enforceLimit(', $src);
    }

    /**
     * @return array<string,array{0:string}>
     */
    public function controllerProvider(): array
    {
        return [
            'auth'           => ['api/AuthController.php'],
            'qr pair'        => ['api/QrPairController.php'],
            'password reset' => ['api/PasswordResetController.php'],
        ];
    }
}
