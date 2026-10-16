<?php

namespace SmartAuth\Tests\Http;

use CapRel\DolibarrModuleTests\Http\HttpTestCase;

/**
 * HTTP tests of the SmartAuth REST and PWA endpoints, served by
 * test/http/api-router.php on the server of cap-rel/dolibarr-module-tests.
 *
 * Response headers are lower-cased names mapped to their value as a string.
 *
 * @requires PHP >= 8.2
 */
abstract class ApiHttpTestCase extends HttpTestCase
{
    protected static function routerName(): string
    {
        return 'api';
    }

    /**
     * @param array<string,mixed> $response Response of request()
     */
    protected function assertHeader(string $name, string $expectedValue, array $response): void
    {
        $name = strtolower($name);
        $this->assertArrayHasKey($name, $response['headers'], "Header '$name' not found");
        $this->assertEquals($expectedValue, $response['headers'][$name]);
    }

    /**
     * @param array<string,mixed> $response Response of request()
     */
    protected function assertHeaderContains(string $name, string $needle, array $response): void
    {
        $name = strtolower($name);
        $this->assertArrayHasKey($name, $response['headers'], "Header '$name' not found");
        $this->assertStringContainsString($needle, $response['headers'][$name]);
    }

    /**
     * @param array<string,mixed> $response Response of request()
     */
    protected function assertJsonHasKey(string $key, array $response): void
    {
        $this->assertJsonResponse($response);
        $this->assertArrayHasKey($key, $response['json']);
    }
}
