<?php

namespace SmartAuth\Tests\IntegrationDolibarr\OAuth2;

use SmartAuth\Api\RouteController;

/**
 * The 'oauth2' protection of RouteController must re-validate the subject at
 * every call, as the JWT path does: a disabled or expired service user, or a
 * user of another entity than the client, must not reach the API.
 *
 * Copyright (c) 2026 Eric Seigne <eric.seigne@cap-rel.fr>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Affero General Public License as
 * published by the Free Software Foundation, either version 3 of the
 * License, or (at your option) any later version.
 *
 * @covers \SmartAuth\Api\RouteController
 */
class RouteOAuth2SubjectTest extends OAuthTestCase
{
    /** @var \SmartAuthOAuthClient */
    private $client;

    /** @var int */
    private $savedEntity;

    protected function setUp(): void
    {
        global $conf;

        parent::setUp();
        require_once dirname(__DIR__, 4) . '/api/RouteController.php';

        $this->savedEntity = (int) $conf->entity;
        $this->client = $this->createTestClient(['allowed_grants' => ['client_credentials']]);
        $conf->global->SMARTAUTH_API_AUDIENCE = $this->client->client_id;
    }

    protected function tearDown(): void
    {
        global $conf;

        unset($_SERVER['HTTP_AUTHORIZATION'], $conf->global->SMARTAUTH_API_AUDIENCE);
        $conf->entity = $this->savedEntity;
        parent::tearDown();
    }

    /**
     * Run the OAuth2 authentication of a route with a Bearer minted for $userId.
     *
     * @return array|false The authentication context, false when refused
     */
    private function authenticateAs(int $userId)
    {
        global $db, $conf, $mysoc;

        $token = $this->tokenService->createAccessToken($userId, $this->client->client_id, ['openid']);
        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $token['token'];

        $method = new \ReflectionMethod(RouteController::class, 'handleOAuth2Authentication');
        $method->setAccessible(true);
        // json_reply() opens its own buffer: drop every buffer opened here.
        $level = ob_get_level();
        ob_start();
        try {
            return $method->invoke(null, $db, $conf, $mysoc);
        } catch (\JsonReplyEmittedError $e) {
            return false;
        } finally {
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
        }
    }

    public function testActiveServiceUserIsAccepted(): void
    {
        $user = $this->createTestUser(['login' => 'oauth_active_' . uniqid()]);

        $context = $this->authenticateAs((int) $user->id);

        $this->assertIsArray($context, 'An active user of the client entity must be accepted');
        $this->assertSame((int) $user->id, (int) $context[0]->id);
    }

    public function testDisabledServiceUserIsRefused(): void
    {
        $user = $this->createTestUser(['login' => 'oauth_disabled_' . uniqid()]);
        $this->db->query("UPDATE " . MAIN_DB_PREFIX . "user SET statut = 0 WHERE rowid = " . (int) $user->id);

        $this->assertFalse($this->authenticateAs((int) $user->id), 'A disabled user must lose the API at once');
    }

    public function testExpiredServiceUserIsRefused(): void
    {
        $user = $this->createTestUser(['login' => 'oauth_expired_' . uniqid()]);
        $this->db->query("UPDATE " . MAIN_DB_PREFIX . "user SET dateendvalidity = '" . $this->db->idate(dol_now() - 86400)
            . "' WHERE rowid = " . (int) $user->id);

        $this->assertFalse($this->authenticateAs((int) $user->id), 'A user past its validity date must be refused');
    }

    /**
     * Same answer as the JWT path: an external user whose thirdparty cannot
     * be loaded is refused instead of running without its company scope.
     */
    public function testUserWithAnUnloadableThirdpartyIsRefused(): void
    {
        $user = $this->createTestUser(['login' => 'oauth_buyer_' . uniqid()]);
        $this->db->query("UPDATE " . MAIN_DB_PREFIX . "user SET fk_soc = 999999 WHERE rowid = " . (int) $user->id);

        $this->assertFalse($this->authenticateAs((int) $user->id), 'An external user without its thirdparty must be refused');
    }

    public function testUserOfAnotherEntityIsRefused(): void
    {
        $user = $this->createTestUser(['login' => 'oauth_entity2_' . uniqid()]);
        $this->db->query("UPDATE " . MAIN_DB_PREFIX . "user SET entity = 2 WHERE rowid = " . (int) $user->id);

        $this->assertFalse($this->authenticateAs((int) $user->id), 'A user of entity 2 must not act in the entity of the client');
    }

    /**
     * The legacy RouteController::route() entry point dropped the OAuth2
     * context: an 'oauth2' route served through it never saw its scopes.
     */
    public function testLegacyRouteHandsTheOAuthContextToTheController(): void
    {
        require_once dirname(__DIR__) . '/RoutePayloadReservedKeysTest.php';
        $serviceUser = $this->createTestUser(['login' => 'oauth_route_' . uniqid()]);
        $token = $this->tokenService->createAccessToken((int) $serviceUser->id, $this->client->client_id, ['openid', 'email']);
        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $token['token'];
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/custom/probe/api.php/probe-legacy';
        \SmartAuth\Tests\IntegrationDolibarr\PayloadRecorderController::$payload = array();

        // route() makes the authenticated subject the global $user: restore it.
        global $user;
        $savedGlobalUser = $user;
        $level = ob_get_level();
        ob_start();
        try {
            RouteController::route('GET', 'probe-legacy', \SmartAuth\Tests\IntegrationDolibarr\PayloadRecorderController::class, 'record', 'oauth2');
        } catch (\JsonReplyEmittedError $e) {
            // json_reply() ends the flow in test mode
        } finally {
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
            unset($_SERVER['REQUEST_METHOD'], $_SERVER['REQUEST_URI']);
            $user = $savedGlobalUser;
        }

        $payload = \SmartAuth\Tests\IntegrationDolibarr\PayloadRecorderController::$payload;
        $this->assertSame((int) $serviceUser->id, (int) ($payload['user_id'] ?? 0), 'The route must reach the controller');
        $this->assertSame(['openid', 'email'], $payload['oauth_scopes']);
        $this->assertSame($this->client->client_id, $payload['oauth_client_id']);
    }
}
