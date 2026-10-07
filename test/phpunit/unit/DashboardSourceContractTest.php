<?php

/**
 * The dashboard must build its links through dol_buildpath() (the module may
 * live in any root declared by $dolibarr_main_document_root_alt, not only
 * /custom) and use Dolibarr pictos rather than raw Unicode arrows.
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
class DashboardSourceContractTest extends TestCase
{
    public function testNoHardcodedModulePathNorUnicodeArrow(): void
    {
        $src = (string) file_get_contents(dirname(__DIR__, 3) . '/index.php');

        $this->assertStringNotContainsString('/custom/smartauth/', $src);
        $this->assertDoesNotMatchRegularExpression('/[\x{2190}-\x{21FF}]/u', $src, 'Unicode arrow in index.php');
    }
}
