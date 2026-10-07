<?php

namespace SmartAuth\Tests\IntegrationDolibarr;

/**
 * Helpers of lib/tools.php used by the SmartAuth tab of the user card.
 *
 * Copyright (c) 2026 Eric Seigne <eric.seigne@cap-rel.fr>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Affero General Public License as
 * published by the Free Software Foundation, either version 3 of the
 * License, or (at your option) any later version.
 *
 * @coversNothing
 */
class ToolsLibTest extends DolibarrRealTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        require_once dirname(__DIR__, 3) . '/lib/tools.php';
    }

    /**
     * @dataProvider privateAddressProvider
     */
    public function testPrivateAddressesAreLocal(string $ip): void
    {
        $this->assertSame('Local Network', getCountryFromIP($ip)['name'], $ip);
    }

    /**
     * @return array<string,array{0:string}>
     */
    public function privateAddressProvider(): array
    {
        return [
            'ipv4 private'    => ['192.168.1.20'],
            'ipv4 loopback'   => ['127.0.0.1'],
            'ipv6 loopback'   => ['::1'],
            'ipv6 unique'     => ['fd12:3456:789a::1'],
            'ipv6 link-local' => ['fe80::1'],
        ];
    }

    public function testNoEmojiInTheHelpers(): void
    {
        $src = (string) file_get_contents(dirname(__DIR__, 3) . '/lib/tools.php');

        $this->assertDoesNotMatchRegularExpression('/[\x{1F000}-\x{1FAFF}\x{2600}-\x{27BF}]/u', $src, 'Emoji in lib/tools.php');
    }
}
