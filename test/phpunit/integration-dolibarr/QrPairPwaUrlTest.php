<?php
/**
 * Address embedded in the pairing QR code: the application of a module
 * (?app=<module>, <MODULE>_PWA_URL), else the default one (SMARTAUTH_PWA_URL),
 * and never an address that is not an http(s) one set by an administrator.
 *
 * Copyright (c) 2026 Eric Seigne <eric.seigne@cap-rel.fr>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Affero General Public License as
 * published by the Free Software Foundation, either version 3 of the
 * License, or (at your option) any later version.
 */

namespace SmartAuth\Tests\IntegrationDolibarr;

require_once __DIR__ . '/../../../class/smartauthqrpairing.class.php';

class QrPairPwaUrlTest extends DolibarrRealTestCase
{
    /** @var array<string, mixed> */
    private $savedConsts = array();

    /** @var mixed */
    private $savedModule;

    protected function setUp(): void
    {
        parent::setUp();
        global $conf;
        foreach (array('SMARTAUTH_PWA_URL', 'QRAPPTEST_PWA_URL') as $name) {
            $this->savedConsts[$name] = $conf->global->$name ?? null;
            unset($conf->global->$name);
        }
        $this->savedModule = $conf->modules['qrapptest'] ?? null;
        $conf->modules['qrapptest'] = 'qrapptest';
    }

    protected function tearDown(): void
    {
        global $conf;
        foreach ($this->savedConsts as $name => $value) {
            if ($value === null) {
                unset($conf->global->$name);
            } else {
                $conf->global->$name = $value;
            }
        }
        if ($this->savedModule === null) {
            unset($conf->modules['qrapptest']);
        } else {
            $conf->modules['qrapptest'] = $this->savedModule;
        }
        parent::tearDown();
    }

    public function testAppAddressWinsOverTheDefaultOne(): void
    {
        global $conf;
        $conf->global->SMARTAUTH_PWA_URL = 'https://apps.example.org';
        $conf->global->QRAPPTEST_PWA_URL = 'https://todo.example.org/';

        $this->assertSame('https://todo.example.org', \SmartAuthQrPairing::pwaBaseUrl('qrapptest'));
        $this->assertSame('https://apps.example.org', \SmartAuthQrPairing::pwaBaseUrl(''));
    }

    public function testFallsBackToTheDefaultAddress(): void
    {
        global $conf;
        $conf->global->SMARTAUTH_PWA_URL = 'https://apps.example.org/';

        // Module enabled but its address not set
        $this->assertSame('https://apps.example.org', \SmartAuthQrPairing::pwaBaseUrl('qrapptest'));
        // Module not enabled: its constant is never read
        $conf->global->NOTENABLED_PWA_URL = 'https://evil.example.net';
        try {
            $this->assertSame('https://apps.example.org', \SmartAuthQrPairing::pwaBaseUrl('notenabled'));
        } finally {
            unset($conf->global->NOTENABLED_PWA_URL);
        }
    }

    public function testRejectsAnAppNameThatIsNotAModuleName(): void
    {
        global $conf;
        $conf->global->SMARTAUTH_PWA_URL = 'https://apps.example.org';
        $this->assertSame('https://apps.example.org', \SmartAuthQrPairing::pwaBaseUrl('../qrapptest'));
        $this->assertSame('https://apps.example.org', \SmartAuthQrPairing::pwaBaseUrl('QRAPPTEST'));
    }

    public function testIgnoresAnAddressThatIsNotHttp(): void
    {
        global $conf;
        $conf->global->QRAPPTEST_PWA_URL = 'javascript:alert(1)';
        $this->assertSame('', \SmartAuthQrPairing::pwaBaseUrl('qrapptest'));

        $conf->global->QRAPPTEST_PWA_URL = 'https://todo.example.org/a b';
        $this->assertSame('', \SmartAuthQrPairing::pwaBaseUrl('qrapptest'));

        $conf->global->SMARTAUTH_PWA_URL = 'ftp://apps.example.org';
        $this->assertSame('', \SmartAuthQrPairing::pwaBaseUrl(''));
    }
}
