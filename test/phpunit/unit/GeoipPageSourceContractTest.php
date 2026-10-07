<?php

/**
 * The GeoIP setup page reports its outcome through translated messages and
 * logs every failure (download refused, file not written).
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
class GeoipPageSourceContractTest extends TestCase
{
    public function testMessagesAreTranslatedAndFailuresLogged(): void
    {
        $src = (string) file_get_contents(dirname(__DIR__, 3) . '/admin/geoip.php');

        $this->assertStringNotContainsString('File is downloaded', $src);
        $this->assertStringNotContainsString('Configuration is done', $src);
        $this->assertStringContainsString("trans('SmartauthGeoIPDownloadFailed'", $src);
        $this->assertStringContainsString("trans('SmartauthGeoIPWriteFailed'", $src);
    }

    public function testMessagesExistInEnglishAndFrench(): void
    {
        foreach (array('en_US', 'fr_FR') as $lang) {
            $content = (string) file_get_contents(dirname(__DIR__, 3) . '/langs/' . $lang . '/smartauth.lang');
            foreach (array('SmartauthGeoIPDownloadFailed', 'SmartauthGeoIPWriteFailed', 'SmartauthGeoIPEnabled') as $key) {
                $this->assertMatchesRegularExpression('/^' . $key . '\s*=/m', $content, $key . ' missing in ' . $lang);
            }
        }
    }
}
