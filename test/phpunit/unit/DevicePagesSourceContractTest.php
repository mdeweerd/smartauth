<?php

/**
 * Leftovers of the thirdparty card templates on the device pages: a socid
 * parameter read as the device id, the deprecated $user->rights access, and a
 * lines block reading an undefined $soc.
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
class DevicePagesSourceContractTest extends TestCase
{
    private function source(string $file): string
    {
        return (string) file_get_contents(dirname(__DIR__, 3) . '/' . $file);
    }

    public function testDocumentPageReadsTheDeviceIdOnly(): void
    {
        $src = $this->source('smartauthdevices_document.php');

        $this->assertStringNotContainsString("GETPOST('socid'", $src);
        $this->assertStringNotContainsString('$user->rights->', $src);
    }

    public function testCardHasNoLinesBlockOnUndefinedThirdparty(): void
    {
        $src = $this->source('smartauthdevices_card.php');

        $this->assertStringNotContainsString('formAddObjectLine(1, $mysoc, $soc)', $src);
        $this->assertStringNotContainsString('$user->rights->', $src);
    }
}
