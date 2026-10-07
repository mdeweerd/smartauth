<?php

namespace SmartAuth\Tests\Unit\OAuth2;

require_once dirname(__DIR__, 4) . '/api/OAuth2/RedirectTarget.php';

use PHPUnit\Framework\TestCase;
use SmartAuth\Api\OAuth2\RedirectTarget;

/**
 * @covers \SmartAuth\Api\OAuth2\RedirectTarget
 */
class RedirectTargetTest extends TestCase
{
    /**
     * @dataProvider targetProvider
     */
    public function testIsLocalPath(string $url, bool $expected): void
    {
        $this->assertSame($expected, RedirectTarget::isLocalPath($url), json_encode($url));
    }

    /**
     * @return array<string,array{0:string,1:bool}>
     */
    public function targetProvider(): array
    {
        return [
            'root'              => ['/', true],
            'path with query'   => ['/authorize?client_id=a&state=x%26y', true],
            'empty'             => ['', false],
            'relative'          => ['account', false],
            'protocol relative' => ['//evil.example', false],
            'backslash'         => ['/\\evil.example', false],
            'tab'               => ["/\t/evil.example", false],
            'newline'           => ["/\n/evil.example", false],
            'nul'               => ["/\0/evil.example", false],
            'absolute'          => ['https://evil.example/', false],
        ];
    }
}
