<?php

/**
 * MySQL rejects a GROUP BY query selecting a column that is neither grouped
 * nor aggregated (ONLY_FULL_GROUP_BY, default since 5.7). SQLite accepts it,
 * so the integration suite cannot catch it: the query text is checked here.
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
class SqlGroupByContractTest extends TestCase
{
    public function testModuleNamesQueryAggregatesTheId(): void
    {
        $src = (string) file_get_contents(dirname(__DIR__, 3) . '/class/smartauth.class.php');
        $this->assertSame(1, preg_match('/function getAllModulesNames\(\).*?\$sql = ([^;]*);/s', $src, $m), 'getAllModulesNames() query not found');

        $this->assertStringContainsString('GROUP BY module', $m[1]);
        $this->assertMatchesRegularExpression('/SELECT\s+MIN\(id\)\s+as\s+id\s*,\s*module/i', $m[1], 'id must be aggregated for ONLY_FULL_GROUP_BY');
    }
}
