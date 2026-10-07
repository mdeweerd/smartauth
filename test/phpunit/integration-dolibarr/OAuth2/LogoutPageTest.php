<?php

namespace SmartAuth\Tests\IntegrationDolibarr\OAuth2;

use SmartAuth\Api\OAuth2\LogoutController;
use SmartAuth\Tests\IntegrationDolibarr\DolibarrRealTestCase;

/**
 * The logout page tells the user whether their tokens were revoked: the
 * template must see the variables of the controller.
 *
 * Copyright (c) 2026 Eric Seigne <eric.seigne@cap-rel.fr>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Affero General Public License as
 * published by the Free Software Foundation, either version 3 of the
 * License, or (at your option) any later version.
 *
 * @covers \SmartAuth\Api\OAuth2\LogoutController
 */
class LogoutPageTest extends DolibarrRealTestCase
{
    public function testRevokedTokensAreAnnounced(): void
    {
        dol_include_once('/smartauth/api/OAuth2/LogoutController.php');
        $controller = new LogoutController($this->db);
        $method = new \ReflectionMethod(LogoutController::class, 'renderLogoutPage');
        $method->setAccessible(true);

        $html = $method->invoke($controller, true);

        $this->assertStringContainsString('tokens d\'accès ont été révoqués', $html);
    }
}
