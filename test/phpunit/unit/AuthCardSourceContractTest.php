<?php

/**
 * ModuleBuilder leftovers on the token card: trigger and mail constants of a
 * "MyObject" that does not exist in this module.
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
class AuthCardSourceContractTest extends TestCase
{
    public function testNoMyObjectConstant(): void
    {
        $src = (string) file_get_contents(dirname(__DIR__, 3) . '/auth_card.php');

        $this->assertStringNotContainsString('MYOBJECT', $src);
    }
}
