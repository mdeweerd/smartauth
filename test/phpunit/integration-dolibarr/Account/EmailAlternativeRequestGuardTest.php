<?php

namespace SmartAuth\Tests\IntegrationDolibarr\Account;

use ReflectionMethod;
use SmartAuth\Api\Account\AccountController;
use SmartAuth\Tests\IntegrationDolibarr\DolibarrRealTestCase;

/**
 * Asking to register an alternative e-mail sends a mail to an address the
 * caller chooses: it must be limited per user and per IP, and restricted to
 * the OAuth clients the user has actually consented to.
 *
 * Copyright (c) 2026 Eric Seigne <eric.seigne@cap-rel.fr>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Affero General Public License as
 * published by the Free Software Foundation, either version 3 of the
 * License, or (at your option) any later version.
 *
 * @covers \SmartAuth\Api\Account\AccountController
 */
class EmailAlternativeRequestGuardTest extends DolibarrRealTestCase
{
    /** @var AccountController */
    private $controller;

    /** @var \SmartAuthOAuthClient */
    private $client;

    protected function setUp(): void
    {
        parent::setUp();
        $this->controller = new AccountController($this->db);
        $this->db->query("DELETE FROM " . MAIN_DB_PREFIX . "smartauth_ratelimit");

        $client = new \SmartAuthOAuthClient($this->db);
        $client->ref = 'ALT-' . uniqid();
        $client->client_id = 'alt-' . uniqid();
        $client->name = 'Alt client';
        $client->setRedirectUrisArray(['https://app.example.com/cb']);
        $client->setAllowedScopesArray(['openid']);
        $client->setAllowedGrantsArray(['authorization_code']);
        $client->is_confidential = 1;
        $client->status = 1;
        $this->assertGreaterThan(0, $client->create($this->testUser));
        $this->client = $client;
    }

    private function refusal(int $userId, string $ip): ?string
    {
        $method = new ReflectionMethod(AccountController::class, 'emailAlternativeRefusal');
        $method->setAccessible(true);
        return $method->invoke($this->controller, $userId, $this->client, $ip);
    }

    private function grantConsent(int $userId): void
    {
        $this->db->query("INSERT INTO " . MAIN_DB_PREFIX . "smartauth_oauth_consents (fk_client, fk_user, scopes, granted_at, entity)"
            . " VALUES (" . (int) $this->client->id . ", " . $userId . ", '[\"openid\"]', '" . $this->db->idate(dol_now()) . "', 1)");
    }

    public function testRefusedForAClientTheUserNeverConsentedTo(): void
    {
        $this->assertNotNull($this->refusal((int) $this->testUser->id, '10.1.1.1'), 'No consent, no alternative e-mail for that client');
    }

    public function testAllowedWithAConsent(): void
    {
        $this->grantConsent((int) $this->testUser->id);

        $this->assertNull($this->refusal((int) $this->testUser->id, '10.1.1.2'));
    }

    public function testLimitedPerUser(): void
    {
        $this->grantConsent((int) $this->testUser->id);

        $answers = array();
        for ($i = 0; $i < 8; $i++) {
            $answers[] = $this->refusal((int) $this->testUser->id, '10.2.2.' . $i);
        }

        $this->assertNull($answers[0]);
        $this->assertNotNull(end($answers), 'Repeated requests of one user must be throttled');
    }
}
