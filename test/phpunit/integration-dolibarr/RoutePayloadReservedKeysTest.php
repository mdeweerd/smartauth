<?php

namespace SmartAuth\Tests\IntegrationDolibarr;

use SmartAuth\Api\RouteController;

/**
 * Controller double recording the payload RouteController hands to it.
 */
class PayloadRecorderController
{
    /** @var array<string,mixed> */
    public static $payload = array();

    /**
     * @param array<string,mixed> $payload
     * @return array{0:mixed,1:int}
     */
    public function record($payload)
    {
        self::$payload = $payload;
        return array('ok', 200);
    }
}

/**
 * The keys RouteController injects (user, user_id, entity, oauth_*...) must
 * never be taken from the request body, even when their injected value is
 * null (public route, JWT route without OAuth2 context).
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
class RoutePayloadReservedKeysTest extends DolibarrRealTestCase
{
    /**
     * @param array<string,mixed> $body
     * @return array<string,mixed>
     */
    private function payloadFor(array $body, $user, $oauthContext = null): array
    {
        require_once dirname(__DIR__, 3) . '/api/RouteController.php';
        PayloadRecorderController::$payload = array();

        $method = new \ReflectionMethod(RouteController::class, 'executeAction');
        $method->setAccessible(true);
        $level = ob_get_level();
        ob_start();
        try {
            $method->invoke(null, PayloadRecorderController::class, 'record', $body, $user, 1, null, new \Societe($this->db), null, null, $oauthContext, array());
        } catch (\JsonReplyEmittedError $e) {
            // json_reply() ends the flow in test mode
        } finally {
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
        }
        return PayloadRecorderController::$payload;
    }

    public function testBodyCannotFillTheIdentityOfAPublicRoute(): void
    {
        $payload = $this->payloadFor(array('user_id' => 999, 'login' => 'admin', 'entity' => 7, 'note' => 'kept'), null);

        $this->assertNull($payload['user_id'], 'user_id of a public route must stay empty');
        $this->assertNull($payload['login']);
        $this->assertSame(1, $payload['entity']);
        $this->assertSame('kept', $payload['note'], 'Ordinary body keys must still reach the controller');
    }

    public function testBodyCannotForgeTheOAuthContextOfAJwtRoute(): void
    {
        $payload = $this->payloadFor(
            array('oauth_client_id' => 'forged', 'oauth_scopes' => array('admin'), 'oauth_grant_type' => 'client_credentials'),
            $this->testUser
        );

        $this->assertNull($payload['oauth_client_id'], 'A JWT route has no OAuth2 client');
        $this->assertSame(array(), $payload['oauth_scopes']);
        $this->assertNull($payload['oauth_grant_type']);
    }
}
