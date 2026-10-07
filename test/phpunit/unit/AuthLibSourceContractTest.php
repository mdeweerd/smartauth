<?php

/**
 * The token card had four disabled tabs pointing at pages that do not exist
 * (auth_contact.php, auth_note.php, auth_document.php, auth_agenda.php).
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
class AuthLibSourceContractTest extends TestCase
{
    public function testTabsOnlyLinkExistingPages(): void
    {
        $root = dirname(__DIR__, 3);
        $src = (string) file_get_contents($root . '/lib/smartauth_auth.lib.php');

        preg_match_all("#dol_buildpath\\([\"']/smartauth/([a-z_]+\\.php)#", $src, $m);
        foreach ($m[1] as $page) {
            $this->assertFileExists($root . '/' . $page, 'Tab to a missing page');
        }
        $this->assertStringNotContainsString('$showtabofpage', $src);
    }
}
