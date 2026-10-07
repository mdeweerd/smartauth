<?php

/**
 * Copyright (c) 2026 Eric Seigne <eric.seigne@cap-rel.fr>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Affero General Public License as
 * published by the Free Software Foundation, either version 3 of the
 * License, or (at your option) any later version.
 */

namespace SmartAuth\Tests\IntegrationDolibarr\OAuth2;

use SmartAuth\Api\OAuth2\LoginController;
use SmartAuth\Tests\IntegrationDolibarr\DolibarrRealTestCase;

dol_include_once('/smartauth/api/OAuth2/LoginController.php');

/**
 * The SSO login lock must not let a stranger lock a known login out.
 *
 * @covers \SmartAuth\Api\OAuth2\LoginController
 */
class LoginThrottleTest extends DolibarrRealTestCase
{
    /** @var LoginController */
    private $controller;

    protected function setUp(): void
    {
        parent::setUp();
        $this->db->query("DELETE FROM " . MAIN_DB_PREFIX . "smartauth_ratelimit");
        $this->controller = new LoginController($this->db);
    }

    protected function tearDown(): void
    {
        $this->db->query("DELETE FROM " . MAIN_DB_PREFIX . "smartauth_ratelimit");
        parent::tearDown();
    }

    private function recordFailures(string $ip, string $login, int $times): void
    {
        $m = new \ReflectionMethod(LoginController::class, 'recordLoginAttempt');
        $m->setAccessible(true);
        for ($i = 0; $i < $times; $i++) {
            $m->invoke($this->controller, $ip, $login, false);
        }
    }

    private function throttled(string $ip, string $login): bool
    {
        $m = new \ReflectionMethod(LoginController::class, 'isThrottled');
        $m->setAccessible(true);
        return $m->invoke($this->controller, $ip, $login);
    }

    public function testFailuresFromOneAddressDoNotLockTheLoginElsewhere(): void
    {
        $this->recordFailures('203.0.113.10', 'victim@example.test', LoginController::RATE_LIMIT_USER_MAX);

        $this->assertTrue($this->throttled('203.0.113.10', 'victim@example.test'), 'the guessing address is locked');
        $this->assertFalse($this->throttled('198.51.100.20', 'Victim@example.test'), 'the owner, elsewhere, can still sign in');
    }

    /**
     * A distributed guess (many addresses, one login) still hits a ceiling.
     */
    public function testALoginWideCeilingBoundsDistributedGuessing(): void
    {
        $perIp = LoginController::RATE_LIMIT_USER_MAX - 1;
        $ips = (int) ceil(LoginController::RATE_LIMIT_LOGIN_MAX / $perIp);
        for ($i = 0; $i < $ips; $i++) {
            $this->recordFailures('192.0.2.' . ($i + 1), 'target@example.test', $perIp);
        }

        $this->assertTrue($this->throttled('198.51.100.99', 'target@example.test'));
    }
}
