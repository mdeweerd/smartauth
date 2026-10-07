<?php

namespace SmartAuth\Tests\IntegrationDolibarr\Account;

use SmartAuth\Api\Account\SectionHtmlSanitizer;
use SmartAuth\Tests\IntegrationDolibarr\DolibarrRealTestCase;

/**
 * The /account page renders HTML sections provided by other modules through
 * a hook: no script may survive, whatever the module sends.
 *
 * Copyright (c) 2026 Eric Seigne <eric.seigne@cap-rel.fr>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Affero General Public License as
 * published by the Free Software Foundation, either version 3 of the
 * License, or (at your option) any later version.
 *
 * @covers \SmartAuth\Api\Account\SectionHtmlSanitizer
 */
class SectionHtmlSanitizerTest extends DolibarrRealTestCase
{
    /**
     * @dataProvider scriptProvider
     */
    public function testNoScriptSurvives(string $html): void
    {
        dol_include_once('/smartauth/api/Account/SectionHtmlSanitizer.php');
        $clean = strtolower(SectionHtmlSanitizer::clean($html));

        $this->assertStringNotContainsString('javascript:', $clean, $html);
        $this->assertDoesNotMatchRegularExpression('/\son\w+\s*=/', $clean, $html);
        $this->assertStringNotContainsString('<script', $clean, $html);
    }

    /**
     * @return array<string,array{0:string}>
     */
    public function scriptProvider(): array
    {
        return [
            'javascript href' => ['<a href="javascript:alert(1)">x</a>'],
            'onclick'         => ['<a href="/ok" onclick="alert(1)">x</a>'],
            'onerror'         => ['<img src=x onerror=alert(1)>'],
            'script tag'      => ['<p>a</p><script>alert(1)</script>'],
        ];
    }

    public function testOrdinaryMarkupIsKept(): void
    {
        dol_include_once('/smartauth/api/Account/SectionHtmlSanitizer.php');

        $this->assertStringContainsString('<a href="/subscriptions">', SectionHtmlSanitizer::clean('<p><a href="/subscriptions">My plan</a></p>'));
    }
}
