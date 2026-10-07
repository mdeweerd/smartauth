<?php

namespace SmartAuth\Tests\IntegrationDolibarr\OAuth2;

use SmartAuth\Api\OAuth2\AuthorizationController;
use SmartAuth\Tests\IntegrationDolibarr\DolibarrRealTestCase;

/**
 * prompt=login forces a new authentication, once. The login page sends the
 * user back to the authorize URL it received: if that URL still carries
 * prompt=login, the fresh session is cleared again and the user loops
 * between /login and /authorize forever.
 *
 * Copyright (c) 2026 Eric Seigne <eric.seigne@cap-rel.fr>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Affero General Public License as
 * published by the Free Software Foundation, either version 3 of the
 * License, or (at your option) any later version.
 *
 * @covers \SmartAuth\Api\OAuth2\AuthorizationController
 */
class AuthorizationPromptLoginTest extends DolibarrRealTestCase
{
    protected function tearDown(): void
    {
        unset($_SERVER['REQUEST_URI'], $_SERVER['HTTP_HOST']);
        parent::tearDown();
    }

    private function loginUrl(bool $afterPromptLogin): string
    {
        dol_include_once('/smartauth/api/OAuth2/AuthorizationController.php');
        $controller = new AuthorizationController($this->db);
        $method = new \ReflectionMethod(AuthorizationController::class, 'loginUrl');
        $method->setAccessible(true);
        return $method->invoke($controller, $afterPromptLogin);
    }

    public function testPromptLoginIsNotSentBackToAuthorize(): void
    {
        $_SERVER['HTTP_HOST'] = 'idp.example';
        $_SERVER['REQUEST_URI'] = '/authorize?client_id=app&prompt=login&state=s1&scope=openid%20email';

        parse_str((string) parse_url($this->loginUrl(true), PHP_URL_QUERY), $loginQuery);
        parse_str((string) parse_url($loginQuery['continue'], PHP_URL_QUERY), $continueQuery);

        $this->assertArrayNotHasKey('prompt', $continueQuery, 'prompt=login must not survive the login round trip');
        $this->assertSame('app', $continueQuery['client_id']);
        $this->assertSame('s1', $continueQuery['state']);
        $this->assertSame('openid email', $continueQuery['scope']);
    }

    public function testOrdinaryLoginKeepsTheWholeRequest(): void
    {
        $_SERVER['HTTP_HOST'] = 'idp.example';
        $_SERVER['REQUEST_URI'] = '/authorize?client_id=app&state=s2';

        parse_str((string) parse_url($this->loginUrl(false), PHP_URL_QUERY), $loginQuery);

        $this->assertSame('http://idp.example/authorize?client_id=app&state=s2', $loginQuery['continue']);
    }
}
