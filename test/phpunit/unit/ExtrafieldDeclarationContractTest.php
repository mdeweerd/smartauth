<?php

/**
 * The extrafields that modSmartauth::init() declares must fit in
 * llx_extrafields.type, a varchar(8). "mediumtext" did not: on MySQL/MariaDB
 * the declaration failed (strict mode) or was truncated to "mediumte", the
 * column was created anyway, and updateExtraField() then refused to write
 * smartmaker_annotations: no photo annotation was ever saved. The SQLite
 * integration suite cannot see it, SQLite ignores varchar lengths.
 *
 * Copyright (c) 2026 Solauv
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
class ExtrafieldDeclarationContractTest extends TestCase
{
    public function testDeclaredTypesFitTheTypeColumn(): void
    {
        $root = dirname(__DIR__, 3);
        $src = (string) file_get_contents($root . '/core/modules/modSmartauth.class.php');

        // addExtraField('<name>', '<label>', '<type>', ...)
        preg_match_all("#addExtraField\\(\\s*'([^']+)',\\s*'[^']*',\\s*'([^']+)'#", $src, $m, PREG_SET_ORDER);
        $this->assertNotEmpty($m, 'no addExtraField() call found in modSmartauth');

        foreach ($m as [, $name, $type]) {
            $this->assertLessThanOrEqual(8, strlen($type), "extrafield '$name' is declared with type '$type', longer than llx_extrafields.type (varchar(8))");
        }
    }
}
