<?php

/**
 * A failed query must say so in the logs before the method gives up: these
 * files returned an empty value on a SQL error, which nobody could tell from
 * "nothing found".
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
class SilentFailureContractTest extends TestCase
{
    /**
     * @dataProvider fileProvider
     */
    public function testFailedQueriesAreLogged(string $file): void
    {
        $src = (string) file_get_contents(dirname(__DIR__, 3) . '/' . $file);

        preg_match_all('/if \(!\$(resql|this->db->query\([^)]*\))\) \{\s*return\b/', $src, $m);
        $this->assertSame(array(), $m[0], $file . ' returns on a failed query without logging it');

        preg_match_all('/^\s*\$(this->)?db->query\(\$sql\);/m', $src, $bare);
        $this->assertSame(array(), $bare[0], $file . ' ignores the result of a query');

        // Every "return -1" is an error path: it is logged just before.
        $lines = explode("\n", $src);
        $unlogged = array();
        foreach ($lines as $n => $line) {
            if (!preg_match('/^\s*return -1;/', $line)) {
                continue;
            }
            $before = implode("\n", array_slice($lines, max(0, $n - 4), min(4, $n)));
            if (strpos($before, 'dol_syslog(') === false) {
                $unlogged[] = $n + 1;
            }
        }
        $this->assertSame(array(), $unlogged, $file . ' returns -1 without logging why');
    }

    /**
     * @return array<string,array{0:string}>
     */
    public function fileProvider(): array
    {
        return array(
            'account service'   => array('api/Account/AccountService.php'),
            'validation token'  => array('api/Account/EmailValidationToken.php'),
            'new login notifier'=> array('api/Account/NewLoginNotifier.php'),
            'sync controller'   => array('api/SyncController.php'),
            'oauth token'       => array('class/smartauthoauthtoken.class.php'),
            'oauth consent'     => array('class/smartauthoauthconsent.class.php'),
            'oauth code'        => array('class/smartauthoauthcode.class.php'),
            'user device'       => array('class/smartauthuserdevice.class.php'),
            'sync idempotency'  => array('class/smartauthsyncidempotency.class.php'),
        );
    }
}
