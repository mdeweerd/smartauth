<?php

/**
 * Integration tests for PasswordResetController.
 *
 * The reset flow is subject-aware: it resolves an email to a TokenSubject
 * across the enabled sources (account / member / user), stores a single-use
 * token in llx_smartauth_email_validation (no longer in llx_user.pass_temp),
 * and writes the new password on the right backing table.
 *
 * Copyright (c) 2025 Eric Seigne <eric.seigne@cap-rel.fr>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Affero General Public License as
 * published by the Free Software Foundation, either version 3 of the
 * License, or (at your option) any later version.
 */

namespace SmartAuth\Tests\IntegrationDolibarr;

use SmartAuth\Api\PasswordResetController;
use SmartAuth\Api\Account\EmailValidationToken;

/**
 * @covers \SmartAuth\Api\PasswordResetController
 */
class PasswordResetControllerTest extends DolibarrRealTestCase
{
    private PasswordResetController $controller;

    protected function setUp(): void
    {
        parent::setUp();
        $this->controller = new PasswordResetController();

        // Clean rate limit + reset tokens for password reset tests.
        $this->db->query("DELETE FROM " . MAIN_DB_PREFIX . "smartauth_ratelimit WHERE action LIKE 'password_reset%'");
        $this->db->query("DELETE FROM " . MAIN_DB_PREFIX . "smartauth_email_validation WHERE purpose = 'password_reset'");
    }

    protected function tearDown(): void
    {
        global $conf;
        unset($conf->global->SMARTAUTH_AUTH_SOURCE_ACCOUNT);
        unset($conf->global->SMARTAUTH_AUTH_SOURCE_ADHERENT);
        unset($conf->global->SMARTAUTH_AUTH_SOURCE_USER);
        parent::tearDown();
    }

    // ==================== requestReset() validation ====================

    public function testRequestResetWithEmptyEmailReturns400(): void
    {
        $result = $this->controller->requestReset(['email' => '']);
        $this->assertEquals(400, $result[1]);
        $this->assertEquals('Email is required', $result[0]['message']);
    }

    public function testRequestResetWithNullEmailReturns400(): void
    {
        $result = $this->controller->requestReset([]);
        $this->assertEquals(400, $result[1]);
        $this->assertEquals('Email is required', $result[0]['message']);
    }

    public function testRequestResetWithInvalidEmailFormatReturns400(): void
    {
        $result = $this->controller->requestReset(['email' => 'not-an-email']);
        $this->assertEquals(400, $result[1]);
        $this->assertEquals('Invalid email format', $result[0]['message']);
    }

    public function testRequestResetWithMissingDomainReturns400(): void
    {
        $result = $this->controller->requestReset(['email' => 'test@']);
        $this->assertEquals(400, $result[1]);
        $this->assertEquals('Invalid email format', $result[0]['message']);
    }

    public function testRequestResetWithWhitespaceEmailReturns400(): void
    {
        $result = $this->controller->requestReset(['email' => '   ']);
        $this->assertEquals(400, $result[1]);
        $this->assertEquals('Email is required', $result[0]['message']);
    }

    public function testRequestResetWithNonExistentEmailReturns200(): void
    {
        $result = $this->controller->requestReset(['email' => 'nonexistent@example.com']);
        $this->assertEquals(200, $result[1]);
        $this->assertStringContainsString('If this email exists', $result[0]['message']);
    }

    public function testRequestResetRateLimitingBlocks(): void
    {
        $email = 'ratelimit@example.com';
        for ($i = 0; $i < 3; $i++) {
            $result = $this->controller->requestReset(['email' => $email]);
            $this->assertEquals(200, $result[1], "Request $i should succeed");
        }
        $result = $this->controller->requestReset(['email' => $email]);
        $this->assertEquals(429, $result[1]);
        $this->assertStringContainsString('Too many requests', $result[0]['message']);
        $this->assertArrayHasKey('retry_after', $result[0]);
    }

    /**
     * The address lookup ignores case: so must the rate-limit bucket, or
     * varying the case of the same address bypasses the limit.
     */
    public function testRequestResetRateLimitIgnoresCase(): void
    {
        foreach (array('casebucket@example.com', 'CaseBucket@example.com', 'CASEBUCKET@EXAMPLE.COM') as $variant) {
            $this->assertEquals(200, $this->controller->requestReset(['email' => $variant])[1]);
        }

        $this->assertEquals(429, $this->controller->requestReset(['email' => 'cAsEbUcKeT@example.com'])[1]);
    }

    /**
     * Portal logins are stored lowercase: an address typed with capitals must
     * still find its account.
     */
    public function testRequestResetFindsAPortalAccountWhateverTheCase(): void
    {
        $soc = $this->createTestSociete();
        $accountId = $this->createPortalAccount('mixedcase@example.com', (int) $soc->id);

        $this->controller->requestReset(['email' => 'MixedCase@Example.com']);

        $this->assertSame(1, $this->countResetTokens('account', $accountId, 'fk_societe_account'));
    }

    public function testRequestResetRecordsAttempt(): void
    {
        $email = 'record@example.com';
        $this->controller->requestReset(['email' => $email]);

        $sql = "SELECT COUNT(*) as cnt FROM " . MAIN_DB_PREFIX . "smartauth_ratelimit";
        $sql .= " WHERE identifier = '" . $this->db->escape($email) . "'";
        $sql .= " AND action = 'password_reset'";
        $obj = $this->db->fetch_object($this->db->query($sql));
        $this->assertGreaterThan(0, (int) $obj->cnt);
    }

    // ==================== requestReset() per subject ====================

    public function testRequestResetWithExistingUserStoresToken(): void
    {
        $testUser = $this->createTestUser(['email' => 'resettest@example.com', 'statut' => 1]);

        $result = $this->controller->requestReset(['email' => 'resettest@example.com']);
        $this->assertEquals(200, $result[1]);

        $this->assertSame(1, $this->countResetTokens('user', (int) $testUser->id));
    }

    public function testRequestResetTrimsEmailWhitespace(): void
    {
        $testUser = $this->createTestUser(['email' => 'trimtest@example.com', 'statut' => 1]);

        $result = $this->controller->requestReset(['email' => '  trimtest@example.com  ']);
        $this->assertEquals(200, $result[1]);

        $this->assertSame(1, $this->countResetTokens('user', (int) $testUser->id));
    }

    public function testRequestResetWithInactiveUserDoesNotStoreToken(): void
    {
        $testUser = $this->createTestUser(['email' => 'inactive@example.com', 'statut' => 0]);

        $result = $this->controller->requestReset(['email' => 'inactive@example.com']);
        $this->assertEquals(200, $result[1]); // anti-enumeration

        $this->assertSame(0, $this->countResetTokens('user', (int) $testUser->id));
    }

    /**
     * The address of the linked contact (often a shared mailbox) does not
     * reach the account: only the user's own address does.
     */
    public function testRequestResetIgnoresTheContactEmail(): void
    {
        $contactEmail = 'contactonly_' . uniqid() . '@example.com';

        $testUser = $this->createTestUser(['email' => 'placeholder_' . uniqid() . '@example.com', 'statut' => 1]);
        $this->db->query("UPDATE " . MAIN_DB_PREFIX . "user SET email = '' WHERE rowid = " . (int) $testUser->id);

        $contactId = $this->createContactWithEmail($contactEmail);
        $this->db->query("UPDATE " . MAIN_DB_PREFIX . "user SET fk_socpeople = " . (int) $contactId . " WHERE rowid = " . (int) $testUser->id);

        $result = $this->controller->requestReset(['email' => $contactEmail]);
        $this->assertEquals(200, $result[1]);

        // Same generic answer, but no reset link for the account.
        $this->assertSame(0, $this->countResetTokens('user', (int) $testUser->id));
    }

    public function testRequestResetWithPortalAccountStoresAccountToken(): void
    {
        $soc = $this->createTestSociete();
        $accountId = $this->createPortalAccount('portalreset@example.com', (int) $soc->id);

        $result = $this->controller->requestReset(['email' => 'portalreset@example.com']);
        $this->assertEquals(200, $result[1]);

        $this->assertSame(1, $this->countResetTokens('account', $accountId, 'fk_societe_account'));
    }

    public function testRequestResetWithMemberStoresMemberTokenWhenEnabled(): void
    {
        global $conf;
        $conf->global->SMARTAUTH_AUTH_SOURCE_ADHERENT = '1';

        $adherentId = $this->createAdherent('memberreset@example.com', 1);

        $result = $this->controller->requestReset(['email' => 'memberreset@example.com']);
        $this->assertEquals(200, $result[1]);

        $this->assertSame(1, $this->countResetTokens('member', $adherentId, 'fk_adherent'));
    }

    public function testRequestResetIgnoresMemberWhenAdherentToggleOff(): void
    {
        global $conf;
        $conf->global->SMARTAUTH_AUTH_SOURCE_ACCOUNT = '1';
        $conf->global->SMARTAUTH_AUTH_SOURCE_ADHERENT = '0';
        $conf->global->SMARTAUTH_AUTH_SOURCE_USER = '1';

        $adherentId = $this->createAdherent('memberoff@example.com', 1);

        $result = $this->controller->requestReset(['email' => 'memberoff@example.com']);
        $this->assertEquals(200, $result[1]); // anti-enumeration

        $this->assertSame(0, $this->countResetTokens('member', $adherentId, 'fk_adherent'));
    }

    // ==================== confirmReset() ====================

    public function testConfirmResetWithMissingFieldsReturns400(): void
    {
        $result = $this->controller->confirmReset([]);
        $this->assertEquals(400, $result[1]);
        $this->assertArrayHasKey('error', $result[0]);
    }

    public function testConfirmResetWithInvalidEmailReturns400(): void
    {
        $result = $this->controller->confirmReset([
            'email' => 'not-valid',
            'token' => 'sometoken',
            'password' => 'newpassword123',
        ]);
        $this->assertEquals(400, $result[1]);
        $this->assertStringContainsString('email', strtolower($result[0]['error']));
    }

    public function testConfirmResetWithShortPasswordReturns400(): void
    {
        $result = $this->controller->confirmReset([
            'email' => 'test@example.com',
            'token' => 'whatever',
            'password' => 'short',
        ]);
        $this->assertEquals(400, $result[1]);
        $this->assertStringContainsString('password', strtolower($result[0]['error']));
    }

    public function testConfirmResetWithUnknownTokenReturns400(): void
    {
        $result = $this->controller->confirmReset([
            'email' => 'test@example.com',
            'token' => 'a-token-that-was-never-issued',
            'password' => 'newpassword123',
        ]);
        $this->assertEquals(400, $result[1]);
    }

    public function testConfirmResetWithExpiredTokenReturns410(): void
    {
        $testUser = $this->createTestUser(['email' => 'expired@example.com', 'statut' => 1]);
        $plain = 'expired-plain-token';
        // Seed an already-expired token.
        $this->seedResetToken($plain, 'user', (int) $testUser->id, null, null, -3600);

        $result = $this->controller->confirmReset([
            'email' => 'expired@example.com',
            'token' => $plain,
            'password' => 'newpassword123',
        ]);
        $this->assertEquals(410, $result[1]);
        $this->assertStringContainsString('expired', strtolower($result[0]['error']));
    }

    public function testConfirmResetSingleUseTokenCannotBeReused(): void
    {
        $testUser = $this->createTestUser(['email' => 'singleuse@example.com', 'statut' => 1, 'pass' => 'oldpassword']);
        $plain = 'single-use-plain';
        $this->seedResetToken($plain, 'user', (int) $testUser->id, null, null, 3600);

        $first = $this->controller->confirmReset([
            'email' => 'singleuse@example.com',
            'token' => $plain,
            'password' => 'newpassword123',
        ]);
        $this->assertEquals(200, $first[1]);

        // Re-using the now-consumed token must fail.
        $second = $this->controller->confirmReset([
            'email' => 'singleuse@example.com',
            'token' => $plain,
            'password' => 'evennewerpass123',
        ]);
        $this->assertEquals(400, $second[1]);
    }

    /**
     * The token is consumed BEFORE the password is written: if it cannot be
     * consumed, nothing changes, otherwise it would stay replayable.
     */
    public function testConfirmResetChangesNothingWhenTheTokenCannotBeConsumed(): void
    {
        $testUser = $this->createTestUser(['email' => 'unconsumable@example.com', 'statut' => 1, 'pass' => 'oldpassword']);
        $plain = 'unconsumable-token';
        $this->seedResetToken($plain, 'user', (int) $testUser->id, null, null, 3600);
        $hashBefore = $this->db->fetch_object($this->db->query("SELECT pass_crypted FROM " . MAIN_DB_PREFIX . "user WHERE rowid = " . (int) $testUser->id))->pass_crypted;

        $this->db->query("CREATE TRIGGER smartauth_test_block_token_use BEFORE UPDATE ON " . MAIN_DB_PREFIX . "smartauth_email_validation"
            . " BEGIN SELECT RAISE(ABORT, 'forced failure'); END");
        try {
            $result = $this->controller->confirmReset([
                'email' => 'unconsumable@example.com',
                'token' => $plain,
                'password' => 'newpassword123',
            ]);
        } finally {
            $this->db->query("DROP TRIGGER IF EXISTS smartauth_test_block_token_use");
        }

        $this->assertNotEquals(200, $result[1]);
        $hashAfter = $this->db->fetch_object($this->db->query("SELECT pass_crypted FROM " . MAIN_DB_PREFIX . "user WHERE rowid = " . (int) $testUser->id))->pass_crypted;
        $this->assertSame($hashBefore, $hashAfter, 'The password changed although the token stays usable');
    }

    public function testConfirmResetUserUpdatesPasswordAndConsumesToken(): void
    {
        $testUser = $this->createTestUser(['email' => 'validreset@example.com', 'statut' => 1, 'pass' => 'oldpassword']);
        $plain = 'valid-user-token';
        $this->seedResetToken($plain, 'user', (int) $testUser->id, null, null, 3600);

        $result = $this->controller->confirmReset([
            'email' => 'validreset@example.com',
            'token' => $plain,
            'password' => 'newpassword123',
        ]);
        $this->assertEquals(200, $result[1]);
        $this->assertStringContainsString('success', strtolower($result[0]['message']));

        // Token consumed (used_at set).
        $this->assertSame(0, $this->countActiveResetTokens('user', (int) $testUser->id, 'fk_user'));
    }

    public function testConfirmResetMatchesViaContactEmail(): void
    {
        $contactEmail = 'contactconfirm_' . uniqid() . '@example.com';
        $testUser = $this->createTestUser(['email' => 'placeholder_' . uniqid() . '@example.com', 'statut' => 1, 'pass' => 'oldpassword']);
        $this->db->query("UPDATE " . MAIN_DB_PREFIX . "user SET email = '' WHERE rowid = " . (int) $testUser->id);
        $contactId = $this->createContactWithEmail($contactEmail);
        $this->db->query("UPDATE " . MAIN_DB_PREFIX . "user SET fk_socpeople = " . (int) $contactId . " WHERE rowid = " . (int) $testUser->id);

        $plain = 'contact-user-token';
        $this->seedResetToken($plain, 'user', (int) $testUser->id, null, null, 3600);

        $result = $this->controller->confirmReset([
            'email' => $contactEmail,
            'token' => $plain,
            'password' => 'newpassword123',
        ]);
        $this->assertEquals(200, $result[1]);
    }

    public function testConfirmResetAccountWritesVerifiablePassword(): void
    {
        $soc = $this->createTestSociete();
        $accountId = $this->createPortalAccount('accountconfirm@example.com', (int) $soc->id);

        $plain = 'account-token';
        $this->seedResetToken($plain, 'account', 0, $accountId, null, 3600);

        $result = $this->controller->confirmReset([
            'email' => 'accountconfirm@example.com',
            'token' => $plain,
            'password' => 'BrandNewPass1',
        ]);
        $this->assertEquals(200, $result[1]);

        // The stored pass_crypted must verify against the new password.
        $obj = $this->db->fetch_object($this->db->query(
            "SELECT pass_crypted FROM " . MAIN_DB_PREFIX . "societe_account WHERE rowid = " . (int) $accountId
        ));
        $this->assertTrue(dol_verifyHash('BrandNewPass1', (string) $obj->pass_crypted));
    }

    public function testConfirmResetMemberWritesVerifiablePassword(): void
    {
        $adherentId = $this->createAdherent('memberconfirm@example.com', 1);

        $plain = 'member-token';
        $this->seedResetToken($plain, 'member', 0, null, $adherentId, 3600);

        $result = $this->controller->confirmReset([
            'email' => 'memberconfirm@example.com',
            'token' => $plain,
            'password' => 'MemberNewPass1',
        ]);
        $this->assertEquals(200, $result[1]);

        $obj = $this->db->fetch_object($this->db->query(
            "SELECT pass_crypted FROM " . MAIN_DB_PREFIX . "adherent WHERE rowid = " . (int) $adherentId
        ));
        $this->assertTrue(dol_verifyHash('MemberNewPass1', (string) $obj->pass_crypted));
    }

    // ============ confirmReset() on linked identities ============
    //
    // Dolibarr stores one password per connectable identity, not per person:
    // llx_adherent.pass_crypted for the member space, llx_user.pass_crypted for
    // everything authenticating through checkLoginPassEntity() - including the
    // mobile applications. A club member holding a user account owns both,
    // linked by llx_user.fk_member.
    //
    // The reset used to write the member row in raw SQL, leaving the user row
    // on the old password: the member chose a new one, was told it worked, and
    // the application kept answering "bad password". These tests pin the way
    // out - go through the Dolibarr object, which synchronises the pair.

    public function testConfirmResetOnAMemberAlsoUpdatesTheLinkedUserAccount(): void
    {
        $adherentId = $this->createAdherent('linkedmember@example.com', 1);
        $user = $this->createTestUser(['pass' => 'OldUserPass1']);
        $this->linkUserToMember((int) $user->id, $adherentId);

        $plain = 'linked-member-token';
        $this->seedResetToken($plain, 'member', 0, null, $adherentId, 3600);

        $result = $this->controller->confirmReset([
            'email' => 'linkedmember@example.com',
            'token' => $plain,
            'password' => 'LinkedNewPass1',
        ]);
        $this->assertEquals(200, $result[1]);

        $this->assertTrue(
            dol_verifyHash('LinkedNewPass1', $this->storedHash('adherent', $adherentId)),
            'the member row carries the new password'
        );
        $this->assertTrue(
            dol_verifyHash('LinkedNewPass1', $this->storedHash('user', (int) $user->id)),
            'the linked user account must carry it too, it is the one the applications check'
        );
    }

    public function testAfterAMemberResetTheNewPasswordOpensTheSession(): void
    {
        // The end of the story, told the way the login endpoint tells it:
        // AuthController::login() delegates to checkLoginPassEntity(), so this
        // is literally what a member gets after clicking the mailed link.
        // Asserting on hashes alone would have missed the bug - the member hash
        // was perfectly correct, it just was not the one being read.
        require_once DOL_DOCUMENT_ROOT . '/core/lib/security2.lib.php';

        $adherentId = $this->createAdherent('loginafterreset@example.com', 1);
        $user = $this->createTestUser(['pass' => 'OldUserPass1']);
        $this->linkUserToMember((int) $user->id, $adherentId);

        $plain = 'login-after-reset-token';
        $this->seedResetToken($plain, 'member', 0, null, $adherentId, 3600);

        $this->assertEquals(200, $this->controller->confirmReset([
            'email' => 'loginafterreset@example.com',
            'token' => $plain,
            'password' => 'AfterResetPass1',
        ])[1]);

        $this->assertSame(
            $user->login,
            checkLoginPassEntity($user->login, 'AfterResetPass1', 1, ['dolibarr'], 'api'),
            'the password just chosen must open the session'
        );
        $this->assertNotSame(
            $user->login,
            checkLoginPassEntity($user->login, 'OldUserPass1', 1, ['dolibarr'], 'api'),
            'and the previous one must stop working'
        );
    }

    public function testAMemberResetClearsTheLegacyClearTextPassword(): void
    {
        // check_user_password_dolibarr() still accepts the clear-text `pass`
        // column "for compatibility with very old versions". A reset rewriting
        // pass_crypted alone therefore leaves the OLD password working on an
        // installation carrying such values.
        $adherentId = $this->createAdherent('clearpass@example.com', 1);
        $this->db->query(
            "UPDATE " . MAIN_DB_PREFIX . "adherent SET pass = 'OldClearPass1' WHERE rowid = " . (int) $adherentId
        );

        $plain = 'clear-pass-token';
        $this->seedResetToken($plain, 'member', 0, null, $adherentId, 3600);

        $this->assertEquals(200, $this->controller->confirmReset([
            'email' => 'clearpass@example.com',
            'token' => $plain,
            'password' => 'ReplacedPass1',
        ])[1]);

        $obj = $this->db->fetch_object($this->db->query(
            "SELECT pass FROM " . MAIN_DB_PREFIX . "adherent WHERE rowid = " . (int) $adherentId
        ));
        $this->assertEmpty($obj->pass, 'the clear-text column must not keep the old password alive');
    }

    public function testBothIdentitiesLoseTheirLiveSessions(): void
    {
        // Dolibarr synchronised the passwords, but it knows nothing about the
        // sessions smartauth issued: a token minted for the linked user would
        // otherwise survive a reset meant to lock an intruder out.
        $adherentId = $this->createAdherent('sessions@example.com', 1);
        $user = $this->createTestUser(['pass' => 'OldUserPass1']);
        $this->linkUserToMember((int) $user->id, $adherentId);

        $this->seedLiveAuth('adherent', $adherentId);
        $this->seedLiveAuth('user', (int) $user->id);

        $plain = 'sessions-token';
        $this->seedResetToken($plain, 'member', 0, null, $adherentId, 3600);

        $this->assertEquals(200, $this->controller->confirmReset([
            'email' => 'sessions@example.com',
            'token' => $plain,
            'password' => 'SessionsPass1',
        ])[1]);

        $this->assertSame(0, $this->countLiveAuth('adherent', $adherentId), 'member sessions revoked');
        $this->assertSame(0, $this->countLiveAuth('user', (int) $user->id), 'linked user sessions revoked too');
    }

    public function testConfirmResetOnAUserAlsoUpdatesTheLinkedMember(): void
    {
        // Same pair, resolved from the other end: whichever source answered
        // first, the person ends up with a single password.
        $adherentId = $this->createAdherent('userside@example.com', 1);
        $user = $this->createTestUser(['pass' => 'OldUserPass1', 'email' => 'userside@example.com']);
        $this->linkUserToMember((int) $user->id, $adherentId);

        $plain = 'user-side-token';
        $this->seedResetToken($plain, 'user', (int) $user->id, null, null, 3600);

        $this->assertEquals(200, $this->controller->confirmReset([
            'email' => 'userside@example.com',
            'token' => $plain,
            'password' => 'UserSidePass1',
        ])[1]);

        $this->assertTrue(
            dol_verifyHash('UserSidePass1', $this->storedHash('user', (int) $user->id)),
            'the user account carries the new password'
        );
        $this->assertTrue(
            dol_verifyHash('UserSidePass1', $this->storedHash('adherent', $adherentId)),
            'and the member space stops answering to the replaced one'
        );
    }

    public function testAMemberWithoutAUserAccountIsUnaffected(): void
    {
        // The pairing must not invent an identity: a member with no user
        // account still resets, alone, without an error.
        $adherentId = $this->createAdherent('lonemember@example.com', 1);

        $plain = 'lone-member-token';
        $this->seedResetToken($plain, 'member', 0, null, $adherentId, 3600);

        $this->assertEquals(200, $this->controller->confirmReset([
            'email' => 'lonemember@example.com',
            'token' => $plain,
            'password' => 'LoneMemberPass1',
        ])[1]);

        $this->assertTrue(dol_verifyHash('LoneMemberPass1', $this->storedHash('adherent', $adherentId)));
    }

    // ==================== changePassword() ====================

    public function testChangePasswordWithoutUserReturns401(): void
    {
        $result = $this->controller->changePassword([
            'current_password' => 'oldpass',
            'new_password' => 'newpass123',
        ]);
        $this->assertEquals(401, $result[1]);
    }

    public function testChangePasswordWithMissingFieldsReturns400(): void
    {
        $result = $this->controller->changePassword(['user' => $this->testUser]);
        $this->assertEquals(400, $result[1]);
    }

    public function testChangePasswordWithShortNewPasswordReturns400(): void
    {
        $result = $this->controller->changePassword([
            'user' => $this->testUser,
            'current_password' => 'currentpass',
            'new_password' => 'short',
        ]);
        $this->assertEquals(400, $result[1]);
        $this->assertStringContainsString('password', strtolower($result[0]['error']));
    }

    public function testChangePasswordWithWrongCurrentPasswordReturns403(): void
    {
        $testUser = $this->createTestUser(['email' => 'changepass@example.com', 'statut' => 1, 'pass' => 'correctpassword']);

        $result = $this->controller->changePassword([
            'user' => $testUser,
            'current_password' => 'wrongpassword',
            'new_password' => 'newpassword123',
        ]);
        $this->assertEquals(403, $result[1]);
        $this->assertStringContainsString('incorrect', strtolower($result[0]['error']));
    }

    public function testChangePasswordWithCorrectCurrentPasswordSucceeds(): void
    {
        $testUser = $this->createTestUser(['email' => 'changepass2@example.com', 'statut' => 1, 'pass' => 'correctpassword']);

        $result = $this->controller->changePassword([
            'user' => $testUser,
            'current_password' => 'correctpassword',
            'new_password' => 'newpassword123',
        ]);
        $this->assertEquals(200, $result[1]);
        $this->assertStringContainsString('success', strtolower($result[0]['message']));
    }

    public function testConfirmResetLogsOutTheSessionsAndRevokesTheirFamilies(): void
    {
        $testUser = $this->createTestUser(['email' => 'familyreset@example.com', 'statut' => 1, 'pass' => 'oldpassword']);
        list($familyId, $tokenId) = $this->seedSession((int) $testUser->id);
        $plain = 'family-reset-token';
        $this->seedResetToken($plain, 'user', (int) $testUser->id, null, null, 3600);

        $result = $this->controller->confirmReset(['email' => 'familyreset@example.com', 'token' => $plain, 'password' => 'newpassword123']);

        $this->assertEquals(200, $result[1]);
        $this->assertSame(9, $this->tokenStatus($tokenId), 'A reset logs the session out (status 9), it does not draft it');
        $this->assertSame(1, $this->familyRevoked($familyId), 'The family must be revoked too');
    }

    /**
     * The OAuth2 access tokens ended by a reset are published on the
     * revoked-jti list, so resource servers stop accepting them before exp.
     */
    public function testConfirmResetPublishesTheRevokedAccessTokens(): void
    {
        dol_include_once('/smartauth/class/smartauthoauthtoken.class.php');
        dol_include_once('/smartauth/api/OAuth2/TokenService.php');

        $testUser = $this->createTestUser(['email' => 'jtireset@example.com', 'statut' => 1, 'pass' => 'oldpassword']);
        $token = new \SmartAuthOAuthToken($this->db);
        $token->token_hash = \SmartAuthOAuthToken::hashToken(\SmartAuthOAuthToken::generateRefreshToken());
        $token->token_type = \SmartAuthOAuthToken::TOKEN_TYPE_ACCESS;
        $token->fk_client = 1;
        $token->subject_type = 'user';
        $token->fk_user = (int) $testUser->id;
        $token->setScopesArray(['openid']);
        $token->jti = bin2hex(random_bytes(16));
        $token->expires_at = dol_now() + 3600;
        $this->assertGreaterThan(0, $token->create($testUser));

        $plain = 'jti-reset-token';
        $this->seedResetToken($plain, 'user', (int) $testUser->id, null, null, 3600);
        $result = $this->controller->confirmReset(['email' => 'jtireset@example.com', 'token' => $plain, 'password' => 'newpassword123']);
        $this->assertEquals(200, $result[1]);

        $tokenService = new \SmartAuth\Api\OAuth2\TokenService($this->db);
        $this->assertContains($token->jti, array_column((array) $tokenService->listRevokedJtiSince(0), 'jti'));
    }

    public function testChangePasswordLogsOutTheOtherSessions(): void
    {
        $testUser = $this->createTestUser(['email' => 'othersessions@example.com', 'statut' => 1, 'pass' => 'correctpassword']);
        list($currentFamily, $currentToken) = $this->seedSession((int) $testUser->id);
        list($otherFamily, $otherToken) = $this->seedSession((int) $testUser->id);

        $result = $this->controller->changePassword([
            'user' => $testUser,
            'current_password' => 'correctpassword',
            'new_password' => 'newpassword123',
            'jwt_family_id' => $currentFamily,
        ]);

        $this->assertEquals(200, $result[1]);
        $this->assertSame(9, $this->tokenStatus($otherToken), 'Another session must be logged out');
        $this->assertSame(1, $this->familyRevoked($otherFamily));
        $this->assertSame(1, $this->tokenStatus($currentToken), 'The session that changed the password stays open');
    }

    // ==================== helpers ====================

    /**
     * One token family with one active token of $userId.
     *
     * @return array{0:int,1:int} family id, token id
     */
    private function seedSession(int $userId): array
    {
        $this->db->query("INSERT INTO " . MAIN_DB_PREFIX . "smartauth_token_family (fk_user, created_at, last_refresh_at) VALUES (" . $userId . ", " . time() . ", " . time() . ")");
        $familyId = (int) $this->db->last_insert_id(MAIN_DB_PREFIX . 'smartauth_token_family');
        $this->db->query("INSERT INTO " . MAIN_DB_PREFIX . "smartauth_auth (appuid, salt, date_creation, fk_user_creat, fk_authid, auth_element, family_id, status, entity, fk_device_id)"
            . " VALUES (1, 's', '" . $this->db->idate(dol_now()) . "', " . $userId . ", " . $userId . ", 'user', " . $familyId . ", 1, 1, 0)");
        return array($familyId, (int) $this->db->last_insert_id(MAIN_DB_PREFIX . 'smartauth_auth'));
    }

    private function tokenStatus(int $tokenId): int
    {
        return (int) $this->db->fetch_object($this->db->query("SELECT status FROM " . MAIN_DB_PREFIX . "smartauth_auth WHERE rowid = " . $tokenId))->status;
    }

    private function familyRevoked(int $familyId): int
    {
        return (int) $this->db->fetch_object($this->db->query("SELECT revoked FROM " . MAIN_DB_PREFIX . "smartauth_token_family WHERE rowid = " . $familyId))->revoked;
    }

    /**
     * Count active (unused, non-expired) + used reset tokens for a subject.
     * $idColumn defaults to fk_user; pass fk_societe_account / fk_adherent for
     * external subjects.
     */
    private function countResetTokens(string $subjectType, int $id, string $idColumn = 'fk_user'): int
    {
        $sql = "SELECT COUNT(*) AS cnt FROM " . MAIN_DB_PREFIX . "smartauth_email_validation";
        $sql .= " WHERE purpose = 'password_reset'";
        $sql .= " AND subject_type = '" . $this->db->escape($subjectType) . "'";
        $sql .= " AND " . $idColumn . " = " . (int) $id;
        $obj = $this->db->fetch_object($this->db->query($sql));
        return (int) $obj->cnt;
    }

    private function countActiveResetTokens(string $subjectType, int $id, string $idColumn = 'fk_user'): int
    {
        $sql = "SELECT COUNT(*) AS cnt FROM " . MAIN_DB_PREFIX . "smartauth_email_validation";
        $sql .= " WHERE purpose = 'password_reset'";
        $sql .= " AND subject_type = '" . $this->db->escape($subjectType) . "'";
        $sql .= " AND " . $idColumn . " = " . (int) $id;
        $sql .= " AND used_at IS NULL";
        $obj = $this->db->fetch_object($this->db->query($sql));
        return (int) $obj->cnt;
    }

    /**
     * Insert a password_reset token row directly (the plain token is hashed,
     * as requestReset would). $ttl can be negative to seed an expired token.
     */
    private function seedResetToken(string $plain, string $subjectType, int $fkUser, ?int $fkSocieteAccount, ?int $fkAdherent, int $ttl): void
    {
        $now = dol_now();
        $expires = $this->db->idate($now + $ttl);
        $hash = EmailValidationToken::hashToken($plain);

        $sql = "INSERT INTO " . MAIN_DB_PREFIX . "smartauth_email_validation";
        $sql .= " (token_hash, fk_user, subject_type, fk_societe_account, fk_adherent, purpose, expires_at, used_at, datec, entity)";
        $sql .= " VALUES ('" . $this->db->escape($hash) . "', " . (int) $fkUser . ",";
        $sql .= " '" . $this->db->escape($subjectType) . "',";
        $sql .= " " . ($fkSocieteAccount !== null ? (int) $fkSocieteAccount : 'NULL') . ",";
        $sql .= " " . ($fkAdherent !== null ? (int) $fkAdherent : 'NULL') . ",";
        $sql .= " 'password_reset', '" . $expires . "', NULL, '" . $this->db->idate($now) . "', 1)";

        if (!$this->db->query($sql)) {
            throw new \Exception('Failed to seed reset token: ' . $this->db->lasterror());
        }
    }

    /**
     * Link a user account to a member, the way Dolibarr does: the foreign key
     * lives on the USER row (llx_adherent has no fk_user).
     */
    private function linkUserToMember(int $userId, int $adherentId): void
    {
        $sql = "UPDATE " . MAIN_DB_PREFIX . "user SET fk_member = " . (int) $adherentId;
        $sql .= " WHERE rowid = " . (int) $userId;
        if (!$this->db->query($sql)) {
            throw new \Exception('Failed to link user to member: ' . $this->db->lasterror());
        }
    }

    /**
     * Stored password hash of an identity.
     *
     * @param string $table adherent or user
     */
    private function storedHash(string $table, int $id): string
    {
        $obj = $this->db->fetch_object($this->db->query(
            "SELECT pass_crypted FROM " . MAIN_DB_PREFIX . $table . " WHERE rowid = " . (int) $id
        ));

        return $obj ? (string) $obj->pass_crypted : '';
    }

    /**
     * A live mobile session for an identity (llx_smartauth_auth).
     *
     * @param string $authElement adherent, user or societe_account
     */
    private function seedLiveAuth(string $authElement, int $id): void
    {
        $sql = "INSERT INTO " . MAIN_DB_PREFIX . "smartauth_auth";
        $sql .= " (fk_authid, auth_element, status, entity, fk_user_creat, fk_device_id, date_creation)";
        $sql .= " VALUES (" . (int) $id . ", '" . $this->db->escape($authElement) . "', 1, 1,";
        $sql .= " " . (int) $this->testUser->id . ", 0, '" . $this->db->idate(dol_now()) . "')";
        if (!$this->db->query($sql)) {
            throw new \Exception('Failed to seed auth row: ' . $this->db->lasterror());
        }
    }

    private function countLiveAuth(string $authElement, int $id): int
    {
        $sql = "SELECT COUNT(*) as cnt FROM " . MAIN_DB_PREFIX . "smartauth_auth";
        $sql .= " WHERE fk_authid = " . (int) $id;
        $sql .= " AND auth_element = '" . $this->db->escape($authElement) . "'";
        $sql .= " AND status = 1";
        $obj = $this->db->fetch_object($this->db->query($sql));

        return (int) $obj->cnt;
    }

    private function createContactWithEmail(string $email): int
    {
        require_once DOL_DOCUMENT_ROOT . '/contact/class/contact.class.php';

        $contact = new \Contact($this->db);
        $contact->lastname = 'ResetContact';
        $contact->firstname = 'Test';
        $contact->email = $email;
        $contact->statut = 1;
        $contact->entity = 1;

        $id = $contact->create($this->testUser);
        if ($id <= 0) {
            throw new \Exception('Failed to create test contact: ' . $contact->error);
        }
        $this->db->query("UPDATE " . MAIN_DB_PREFIX . "socpeople SET email = '" . $this->db->escape($email) . "' WHERE rowid = " . (int) $id);
        return (int) $id;
    }

    private function createPortalAccount(string $login, int $fkSoc): int
    {
        $now = $this->db->idate(dol_now());
        $sql = 'INSERT INTO ' . MAIN_DB_PREFIX . 'societe_account';
        $sql .= ' (entity, login, fk_soc, site, status, fk_user_creat, date_creation)';
        $sql .= " VALUES (1, '" . $this->db->escape($login) . "', " . (int) $fkSoc . ",";
        $sql .= " 'smartauth', 1, " . (int) $this->testUser->id . ", '" . $now . "')";
        if (!$this->db->query($sql)) {
            throw new \Exception('Failed to insert societe_account: ' . $this->db->lasterror());
        }
        return (int) $this->db->last_insert_id(MAIN_DB_PREFIX . 'societe_account');
    }

    /**
     * A member type, created once per run.
     *
     * Adherent::fetch() joins llx_adherent_type, so a member pointing at a
     * type that does not exist cannot be loaded as an object - which the
     * password reset now does, to let Dolibarr synchronise the linked user.
     * A member without a valid type does not exist in production (the column
     * is a NOT NULL foreign key), so the fixture has to carry one.
     */
    private function ensureAdherentType(): int
    {
        $obj = $this->db->fetch_object($this->db->query(
            "SELECT rowid FROM " . MAIN_DB_PREFIX . "adherent_type WHERE entity = 1 ORDER BY rowid LIMIT 1"
        ));
        if ($obj) {
            return (int) $obj->rowid;
        }

        $sql = 'INSERT INTO ' . MAIN_DB_PREFIX . 'adherent_type (entity, libelle, morphy, statut, subscription)';
        $sql .= " VALUES (1, 'Reset test type', 'phy', 1, 1)";
        if (!$this->db->query($sql)) {
            throw new \Exception('Failed to insert adherent_type: ' . $this->db->lasterror());
        }

        return (int) $this->db->last_insert_id(MAIN_DB_PREFIX . 'adherent_type');
    }

    private function createAdherent(string $email, int $statut): int
    {
        $uniq = uniqid();
        $now = $this->db->idate(dol_now());
        $typeId = $this->ensureAdherentType();
        $sql = 'INSERT INTO ' . MAIN_DB_PREFIX . 'adherent';
        $sql .= ' (ref, entity, fk_adherent_type, morphy, statut, login, email, firstname, lastname, datec)';
        $sql .= " VALUES ('MBR_" . $uniq . "', 1, " . $typeId . ", 'phy', " . (int) $statut . ",";
        $sql .= " 'login_" . $uniq . "', '" . $this->db->escape($email) . "', 'Test', 'Member', '" . $now . "')";
        if (!$this->db->query($sql)) {
            throw new \Exception('Failed to insert adherent: ' . $this->db->lasterror());
        }
        return (int) $this->db->last_insert_id(MAIN_DB_PREFIX . 'adherent');
    }

    /**
     * Without MAIN_MAIL_EMAIL_FROM the sender used to be built from the
     * request host: whoever sent the request chose the From domain.
     */
    public function testDefaultSenderDoesNotComeFromTheRequestHost(): void
    {
        global $conf;

        $savedFrom = $conf->global->MAIN_MAIL_EMAIL_FROM ?? null;
        $savedIssuer = $conf->global->SMARTAUTH_OAUTH_ISSUER ?? null;
        $conf->global->MAIN_MAIL_EMAIL_FROM = '';
        $conf->global->SMARTAUTH_OAUTH_ISSUER = 'https://auth.example.org';
        $_SERVER['SERVER_NAME'] = 'evil.example';
        try {
            $method = new \ReflectionMethod(PasswordResetController::class, 'defaultSender');
            $method->setAccessible(true);
            $this->assertSame('noreply@auth.example.org', $method->invoke($this->controller));
        } finally {
            $conf->global->MAIN_MAIL_EMAIL_FROM = $savedFrom;
            $conf->global->SMARTAUTH_OAUTH_ISSUER = $savedIssuer;
            unset($_SERVER['SERVER_NAME']);
        }
    }
}
