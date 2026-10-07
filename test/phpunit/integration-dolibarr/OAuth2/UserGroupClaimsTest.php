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

use SmartAuth\Api\OAuth2\TokenService;
use SmartAuth\Api\OAuth2\UserGroupClaims;
use SmartAuth\Api\OAuth2\UserinfoController;
use SmartAuth\Tests\IntegrationDolibarr\DolibarrRealTestCase;

require_once DOL_DOCUMENT_ROOT . '/user/class/usergroup.class.php';
dol_include_once('/smartauth/api/OAuth2/UserGroupClaims.php');
dol_include_once('/smartauth/api/OAuth2/TokenService.php');
dol_include_once('/smartauth/api/OAuth2/UserinfoController.php');

/**
 * groups / roles claims, shared by the ID token and the userinfo endpoint.
 *
 * @covers \SmartAuth\Api\OAuth2\UserGroupClaims
 */
class UserGroupClaimsTest extends DolibarrRealTestCase
{
    public function testGroupsAndMappedRolesAreAddedForGrantedScopes(): void
    {
        global $conf;

        $member = $this->createTestUser(['login' => 'grp_' . uniqid()]);
        $group = new \UserGroup($this->db);
        $group->name = 'Bureau';
        $group->entity = $conf->entity;
        $groupId = $group->create();
        $this->assertGreaterThan(0, $groupId);
        $this->assertGreaterThan(0, $member->SetInGroup($groupId, $conf->entity));

        $reloaded = new \User($this->db);
        $reloaded->fetch($member->id);
        $claims = UserGroupClaims::add(['sub' => 'usr:' . $member->id], $this->db, $reloaded, ['openid', 'groups', 'roles']);

        $this->assertSame(['Bureau'], $claims['groups']);
        $this->assertContains('ROLE_USER', $claims['roles']);
        $this->assertContains('ROLE_BUREAU', $claims['roles']);

        $none = UserGroupClaims::add(['sub' => 'x'], $this->db, $reloaded, ['openid']);
        $this->assertSame(['sub' => 'x'], $none);
    }

    public function testCustomRoleMappingOverridesDefaults(): void
    {
        global $conf;

        $conf->global->SMARTAUTH_OAUTH_ROLE_MAPPING = '{"Bureau":"ROLE_BOARD"}';
        try {
            $mapping = UserGroupClaims::roleMapping();
        } finally {
            unset($conf->global->SMARTAUTH_OAUTH_ROLE_MAPPING);
        }
        $this->assertSame('ROLE_BOARD', $mapping['Bureau']);
        $this->assertSame('ROLE_ADMIN', $mapping['Administrateurs']);
    }

    /**
     * One implementation: neither the token service nor the userinfo
     * endpoint keeps its own copy.
     */
    public function testControllersNoLongerCarryTheirOwnCopy(): void
    {
        foreach ([TokenService::class, UserinfoController::class] as $class) {
            foreach (['getUserGroups', 'getUserRoles', 'getRoleMapping'] as $method) {
                $this->assertFalse(method_exists($class, $method), "$class::$method duplicates UserGroupClaims");
            }
        }
    }

    /**
     * The Authorization header must never reach the logs, not even a prefix.
     */
    public function testUserinfoDoesNotLogTheAuthorizationHeader(): void
    {
        $src = (string) file_get_contents(dirname(__DIR__, 4) . '/api/OAuth2/UserinfoController.php');
        $this->assertStringNotContainsString('substr($authHeader, 0', $src);
        $this->assertDoesNotMatchRegularExpression('/dol_syslog\([^;]*\.\s*\$(authHeader|maskedHeader|accessToken|token)\s*[.)]/', $src);
    }
}
