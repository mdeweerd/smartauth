<?php

namespace SmartAuth\Tests\Http;

/**
 * Including autoload.php must not emit any CORS header nor answer a preflight.
 *
 * The CORS policy lives in RouteController::handleCORS() only (allowlist from
 * SMARTAUTH_CORS_ORIGIN). autoload.php used to reflect any Origin with
 * credentials and to exit() on every OPTIONS request, for every script that
 * included it, which bypassed that policy entirely.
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
class AutoloadCorsHttpTest extends ApiHttpTestCase
{
    private const EVIL_ORIGIN = 'https://evil.example';

    public function testForeignOriginIsNotReflected(): void
    {
        $response = $this->get('/_test/include-autoload', ['Origin' => self::EVIL_ORIGIN]);

        $this->assertStatusCode(200, $response);
        $this->assertArrayNotHasKey('access-control-allow-origin', $response['headers']);
        $this->assertArrayNotHasKey('access-control-allow-credentials', $response['headers']);
    }

    public function testPreflightIsNotShortCircuited(): void
    {
        $response = $this->request('OPTIONS', '/_test/include-autoload', [], [
            'Origin' => self::EVIL_ORIGIN,
            'Access-Control-Request-Method' => 'DELETE',
            'Access-Control-Request-Headers' => 'Authorization',
        ]);

        $this->assertArrayNotHasKey('access-control-allow-origin', $response['headers']);
        $this->assertArrayNotHasKey('access-control-allow-headers', $response['headers']);
        $this->assertStringContainsString('"included"', $response['body'], 'autoload.php must not exit() on OPTIONS');
    }
}
