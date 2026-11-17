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

    /**
     * @return int[]|null
     */
    private function reserve(string $ip, string $login): ?array
    {
        $m = new \ReflectionMethod(LoginController::class, 'reserveLoginAttempt');
        $m->setAccessible(true);
        return $m->invoke($this->controller, $ip, $login);
    }

    private function recordFailures(string $ip, string $login, int $times): void
    {
        for ($i = 0; $i < $times; $i++) {
            $this->assertNotNull($this->reserve($ip, $login), 'attempt ' . ($i + 1) . ' is under the ceiling');
        }
    }

    private function throttled(string $ip, string $login): bool
    {
        return $this->reserve($ip, $login) === null;
    }

    private function countAttemptRows(string $identifier): int
    {
        $resql = $this->db->query("SELECT COUNT(*) AS nb FROM " . MAIN_DB_PREFIX . "smartauth_ratelimit WHERE identifier = '" . $this->db->escape($identifier) . "'");
        $obj = $resql ? $this->db->fetch_object($resql) : null;
        return $obj ? (int) $obj->nb : -1;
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
        $left = LoginController::RATE_LIMIT_LOGIN_MAX;
        for ($i = 0; $left > 0; $i++) {
            $times = min($perIp, $left);
            $this->recordFailures('192.0.2.' . ($i + 1), 'target@example.test', $times);
            $left -= $times;
        }

        $this->assertTrue($this->throttled('198.51.100.99', 'target@example.test'));
    }

    /**
     * The attempt is counted before the password check, and a refused one is
     * not counted at all: the address bucket gets back the row it took when
     * a later bucket refuses.
     */
    public function testARefusedAttemptIsNotCountedInAnyBucket(): void
    {
        $this->recordFailures('203.0.113.30', 'locked@example.test', LoginController::RATE_LIMIT_USER_MAX);
        $this->assertSame(LoginController::RATE_LIMIT_USER_MAX, $this->countAttemptRows('203.0.113.30'));

        $this->assertTrue($this->throttled('203.0.113.30', 'locked@example.test'));
        $this->assertSame(LoginController::RATE_LIMIT_USER_MAX, $this->countAttemptRows('203.0.113.30'), 'the refused attempt left no row in the address bucket');
    }
}
