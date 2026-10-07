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

use SmartAuth\Api\JwtKeyHelper;
use SmartAuth\Api\OAuth2\LogoutController;
use SmartAuth\Api\OAuth2\OAuthConfig;
use SmartAuth\Api\OAuth2\SessionManager;
use SmartAuth\Tests\IntegrationDolibarr\DolibarrRealTestCase;

dol_include_once('/smartauth/api/OAuth2/SessionManager.php');
dol_include_once('/smartauth/api/OAuth2/LogoutController.php');

/**
 * The session cookie and the id_token_hint are checked like the tokens of
 * TokenService: RS256, typ JWT, key looked up by kid, and our issuer.
 *
 * @covers \SmartAuth\Api\OAuth2\SessionManager
 * @covers \SmartAuth\Api\OAuth2\LogoutController
 */
class SignedJwtCheckTest extends DolibarrRealTestCase
{
    /** @var array<string,mixed> */
    private $savedServer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->savedServer = $_SERVER;
    }

    protected function tearDown(): void
    {
        global $conf;

        $_SERVER = $this->savedServer;
        unset($_COOKIE[SessionManager::COOKIE_NAME_HOST], $_COOKIE[SessionManager::COOKIE_NAME_PLAIN]);
        unset($conf->global->SMARTAUTH_OAUTH_COOKIE_DOMAIN);
        parent::tearDown();
    }

    private function sign(array $payload, array $header = []): string
    {
        $header = array_merge(['alg' => 'RS256', 'typ' => 'JWT', 'kid' => JwtKeyHelper::getRsaKeyId()], $header);
        $data = JwtKeyHelper::base64UrlEncode(json_encode($header)) . '.' . JwtKeyHelper::base64UrlEncode(json_encode($payload));
        $signature = '';
        $this->assertTrue(openssl_sign($data, $signature, JwtKeyHelper::getRsaPrivateKey(), OPENSSL_ALGO_SHA256));
        return $data . '.' . JwtKeyHelper::base64UrlEncode($signature);
    }

    private function sessionPayload(int $userId, array $override = []): array
    {
        $now = time();
        return array_merge([
            'iss' => OAuthConfig::getIssuer(),
            'sub' => 'usr:' . $userId,
            'iat' => $now,
            'exp' => $now + 600,
            'auth_time' => $now,
            'tok' => 'session',
        ], $override);
    }

    private function validate(string $cookie)
    {
        $_COOKIE[SessionManager::COOKIE_NAME_PLAIN] = $cookie;
        return (new SessionManager($this->db))->validateSession();
    }

    public function testAWellFormedSessionIsAccepted(): void
    {
        $user = $this->createTestUser(['login' => 'sess_' . uniqid()]);
        $this->assertNotNull($this->validate($this->sign($this->sessionPayload((int) $user->id))));
    }

    public function testASessionFromAnotherIssuerIsRejected(): void
    {
        $user = $this->createTestUser(['login' => 'sess_' . uniqid()]);
        $cookie = $this->sign($this->sessionPayload((int) $user->id, ['iss' => 'https://other.example']));
        $this->assertNull($this->validate($cookie));
    }

    public function testASessionWithAnotherMediaTypeIsRejected(): void
    {
        $user = $this->createTestUser(['login' => 'sess_' . uniqid()]);
        $cookie = $this->sign($this->sessionPayload((int) $user->id), ['typ' => 'at+jwt']);
        $this->assertNull($this->validate($cookie));
    }

    public function testAnIdTokenHintWithAnotherMediaTypeIsIgnored(): void
    {
        $hint = $this->sign(['iss' => OAuthConfig::getIssuer(), 'sub' => 'usr:1', 'aud' => 'c'], ['typ' => 'at+jwt']);
        $m = new \ReflectionMethod(LogoutController::class, 'decodeIdTokenHint');
        $m->setAccessible(true);
        $result = $m->invoke(new LogoutController($this->db), $hint);
        $this->assertNull($result['subject']);
    }

    /**
     * Without an explicit cookie domain the session cookie is host-only, so
     * over https it can carry the __Host- prefix.
     */
    public function testHttpsWithoutConfiguredDomainUsesHostPrefix(): void
    {
        $_SERVER['HTTPS'] = 'on';
        $m = new \ReflectionMethod(SessionManager::class, 'resolveCookieName');
        $m->setAccessible(true);
        $this->assertSame(SessionManager::COOKIE_NAME_HOST, $m->invoke(new SessionManager($this->db)));
    }

    public function testHttpsWithConfiguredDomainKeepsPlainName(): void
    {
        global $conf;

        $_SERVER['HTTPS'] = 'on';
        $conf->global->SMARTAUTH_OAUTH_COOKIE_DOMAIN = 'example.test';
        $m = new \ReflectionMethod(SessionManager::class, 'resolveCookieName');
        $m->setAccessible(true);
        $this->assertSame(SessionManager::COOKIE_NAME_PLAIN, $m->invoke(new SessionManager($this->db)));
    }
}
