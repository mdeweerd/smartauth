<?php

/**
 * Copyright (c) 2026 Eric Seigne <eric.seigne@cap-rel.fr>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Affero General Public License as
 * published by the Free Software Foundation, either version 3 of the
 * License, or (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU Affero General Public License for more details.
 *
 * You should have received a copy of the GNU Affero General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 */

/**
 * \file        test/phpunit/integration-dolibarr/OAuthEntityAccessTest.php
 * \ingroup     smartauth
 * \brief       Entity gate of the OAuth2 login handler
 */

namespace SmartAuth\Tests\IntegrationDolibarr;

/**
 * The multi-entity branch of smartauth_handle_callback() used to call
 * $user->getListOfEntities(), which no version of Dolibarr defines. Any SSO
 * login on an instance running multicompany therefore died on a "Call to
 * undefined method" instead of accepting or refusing the entity.
 *
 * These cases pin the rule that replaced it.
 */
class OAuthEntityAccessTest extends DolibarrRealTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        require_once dirname(__DIR__, 3) . '/core/login/functions_smartauthoauth.php';
    }

    /**
     * Build a stand-in carrying just the property the gate reads.
     *
     * @param  int $entity
     * @return object
     */
    private function userOnEntity($entity)
    {
        $user = new \stdClass();
        $user->entity = $entity;

        return $user;
    }

    public function testUserOfTheSameEntityIsAccepted(): void
    {
        $this->assertTrue(smartauth_user_can_access_entity($this->userOnEntity(2), 2));
    }

    public function testUserOfAnotherEntityIsRefused(): void
    {
        $this->assertFalse(smartauth_user_can_access_entity($this->userOnEntity(2), 3));
    }

    /**
     * Entity 0 is the shared scope: superadmins and cross-entity users carry
     * it, and Dolibarr reads it as "every entity" in its own SQL guards.
     */
    public function testUserOfTheSharedEntityIsAcceptedEverywhere(): void
    {
        $this->assertTrue(smartauth_user_can_access_entity($this->userOnEntity(0), 7));
    }

    /**
     * No entity requested means nothing to restrict; the caller already guarded
     * on $entity > 0 before, and the rule keeps that behaviour.
     */
    public function testNoEntityRequestedRestrictsNothing(): void
    {
        $this->assertTrue(smartauth_user_can_access_entity($this->userOnEntity(2), 0));
    }

    /**
     * The entity columns come back as strings from the database, so the gate
     * must compare them as numbers and not by identity.
     */
    public function testEntityComparisonIsNumeric(): void
    {
        $user = new \stdClass();
        $user->entity = '2';

        $this->assertTrue(smartauth_user_can_access_entity($user, '2'));
        $this->assertFalse(smartauth_user_can_access_entity($user, '3'));
    }
}
