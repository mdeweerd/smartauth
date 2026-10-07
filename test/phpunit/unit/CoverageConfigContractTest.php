<?php

/**
 * The coverage figure reported by the CI must include the security code:
 * excluding the router, the sync engine or the OAuth2 session handling made
 * the percentage say nothing about the files that matter most.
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
class CoverageConfigContractTest extends TestCase
{
    public function testSecurityFilesAreMeasured(): void
    {
        $xml = simplexml_load_file(dirname(__DIR__, 3) . '/phpunit-coverage.xml');
        $this->assertNotFalse($xml);

        $excluded = array();
        foreach ($xml->xpath('//coverage/exclude/file') ?: array() as $file) {
            $excluded[] = (string) $file;
        }

        $mustBeMeasured = array(
            'api/RouteController.php',
            'api/SyncController.php',
            'api/OAuth2/AuthorizationController.php',
            'api/OAuth2/SessionManager.php',
            'api/JwtKeyHelper.php',
            'class/smartauthoauthtoken.class.php',
            'class/smartauthoauthconsent.class.php',
            'dolMapping/dmTrait.php',
        );
        $this->assertSame(array(), array_values(array_intersect($mustBeMeasured, $excluded)), 'Security files excluded from coverage');
    }
}
