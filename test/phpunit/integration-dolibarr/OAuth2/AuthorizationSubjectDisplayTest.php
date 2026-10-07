<?php

namespace SmartAuth\Tests\IntegrationDolibarr\OAuth2;

use SmartAuth\Api\OAuth2\AuthorizationController;
use SmartAuth\Api\OAuth2\TokenSubject;
use SmartAuth\Tests\IntegrationDolibarr\DolibarrRealTestCase;

/**
 * The consent page names the subject being logged in. A member (mbr:) lives
 * in llx_adherent: reading llx_societe_account with its id showed the login
 * and company of an unrelated portal account.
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
class AuthorizationSubjectDisplayTest extends DolibarrRealTestCase
{
    /**
     * @return array{0:string,1:string}
     */
    private function displayOf(TokenSubject $subject): array
    {
        dol_include_once('/smartauth/api/OAuth2/AuthorizationController.php');
        $controller = new AuthorizationController($this->db);
        $property = new \ReflectionProperty(AuthorizationController::class, 'subject');
        $property->setAccessible(true);
        $property->setValue($controller, $subject);
        $method = new \ReflectionMethod(AuthorizationController::class, 'subjectDisplay');
        $method->setAccessible(true);
        return $method->invoke($controller);
    }

    public function testMemberIsReadFromTheAdherentTable(): void
    {
        $this->db->query("INSERT INTO " . MAIN_DB_PREFIX . "adherent (ref, entity, lastname, firstname, login, fk_adherent_type, morphy, statut, datec)"
            . " VALUES ('MBR-" . uniqid() . "', 1, 'Martin', 'Alice', 'alice.member', 1, 'phy', 1, '" . $this->db->idate(dol_now()) . "')");
        $memberId = (int) $this->db->last_insert_id(MAIN_DB_PREFIX . 'adherent');
        // A portal account carrying the same rowid, the row the bug displayed.
        $this->db->query("INSERT INTO " . MAIN_DB_PREFIX . "societe_account (rowid, entity, login, site, status, date_creation)"
            . " VALUES (" . $memberId . ", 1, 'someone.else', 'smartauth', 1, '" . $this->db->idate(dol_now()) . "')");

        list($name, $login) = $this->displayOf(TokenSubject::member($memberId, 0));

        $this->assertSame('alice.member', $login);
        $this->assertStringContainsString('Alice', $name);
        $this->assertStringContainsString('Martin', $name);
    }
}
