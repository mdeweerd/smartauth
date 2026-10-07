<?php

namespace SmartAuth\Tests\IntegrationDolibarr\OAuth2;

use SmartAuth\Api\OAuth2\LoginController;
use SmartAuth\Tests\IntegrationDolibarr\DolibarrRealTestCase;

/**
 * The continue parameter of /login is followed after authentication: it must
 * never lead outside the IdP, including through the forms browsers normalise
 * into a protocol-relative URL (tabs and newlines are dropped, "\" becomes "/").
 *
 * Copyright (c) 2026 Eric Seigne <eric.seigne@cap-rel.fr>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Affero General Public License as
 * published by the Free Software Foundation, either version 3 of the
 * License, or (at your option) any later version.
 *
 * @covers \SmartAuth\Api\OAuth2\LoginController
 */
class LoginContinueUrlTest extends DolibarrRealTestCase
{
    private function sanitize(string $url): string
    {
        dol_include_once('/smartauth/api/OAuth2/LoginController.php');
        $controller = new LoginController($this->db);
        $method = new \ReflectionMethod(LoginController::class, 'sanitizeContinueUrl');
        $method->setAccessible(true);
        return $method->invoke($controller, $url);
    }

    /**
     * @dataProvider unsafeProvider
     */
    public function testUnsafeTargetsAreRefused(string $url): void
    {
        $this->assertSame('', $this->sanitize($url), 'Accepted: ' . json_encode($url));
    }

    /**
     * @return array<string,array{0:string}>
     */
    public function unsafeProvider(): array
    {
        return [
            'protocol relative' => ['//evil.example'],
            'backslash'         => ['/\\evil.example'],
            'tab'               => ["/\t/evil.example"],
            'newline'           => ["/\n/evil.example"],
            'javascript'        => ['javascript:alert(1)'],
        ];
    }

    public function testEncodedCharactersOfALocalPathSurvive(): void
    {
        $this->assertSame('/authorize?redirect_uri=https%3A%2F%2Fapp%2Fcb&state=a%26b', $this->sanitize('/authorize?redirect_uri=https%3A%2F%2Fapp%2Fcb&state=a%26b'));
    }
}
