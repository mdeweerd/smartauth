<?php

/**
 * Pure-policy tests for RegistrationService that don't need Dolibarr.
 *
 * Covers:
 *  - password policy (12 chars, mixed case, digits)
 *  - email-format validation
 *  - emailAlreadyKnown lookup behavior on the DB
 *
 * Tests that exercise thirdparty/contact/user creation against a real
 * Dolibarr install live in test/phpunit/integration-dolibarr/.
 *
 * @covers \SmartAuth\Api\Account\RegistrationService
 */

namespace SmartAuth\Tests\Unit\Account;

use PHPUnit\Framework\TestCase;
use SmartAuth\Api\Account\RegistrationService;
use SmartAuth\Tests\Mocks\MockDatabase;

class RegistrationServicePolicyTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // Restore a Dolibarr-shaped $conf: emailAlreadyKnown() reaches into
        // getEntity() which reads $conf->entity. When an earlier unit test
        // resets $conf to a bare stdClass, this property goes missing and
        // PHP 8.2 turns the implicit access into a fatal Undefined property.
        smartauth_test_reset_conf();
    }

    public function testPasswordTooShort(): void
    {
        $this->assertFalse(RegistrationService::isPasswordStrongEnough('Aa1aa'));
    }

    public function testPasswordMissingDigit(): void
    {
        $this->assertFalse(RegistrationService::isPasswordStrongEnough('SuperLongPassword'));
    }

    public function testPasswordMissingUppercase(): void
    {
        $this->assertFalse(RegistrationService::isPasswordStrongEnough('superlong1pass'));
    }

    public function testPasswordMissingLowercase(): void
    {
        $this->assertFalse(RegistrationService::isPasswordStrongEnough('SUPERLONG1PASS'));
    }

    public function testPasswordValidWhenMixedAndLongEnough(): void
    {
        $this->assertTrue(RegistrationService::isPasswordStrongEnough('SuperLong1Pass'));
    }

    public function testStartRegistrationRejectsInvalidEmail(): void
    {
        $db = new MockDatabase();
        $service = new RegistrationService($db, function () {
            return true;
        });

        $result = $service->startRegistration(
            'not-an-email',
            'Marie',
            'Dupont',
            null,
            '127.0.0.1'
        );

        $this->assertSame(['error' => RegistrationService::ERR_INVALID_EMAIL], $result);
    }

    /**
     * The password of a portal account is chosen on confirmation: a weak one
     * is refused there and nothing is consumed or activated.
     */
    public function testConfirmRegistrationOfAPortalAccountRejectsAWeakPassword(): void
    {
        $db = new MockDatabase();
        // findActive() -> an active 'account' register token
        $db->setQueryResult(true, [[
            'rowid' => 5, 'token_hash' => 'h', 'fk_user' => 0, 'subject_type' => 'account',
            'fk_societe_account' => 9, 'fk_adherent' => null, 'purpose' => 'register',
            'expires_at' => date('Y-m-d H:i:s', time() + 3600), 'used_at' => null,
            'context' => null, 'entity' => 1,
        ]]);
        $service = new RegistrationService($db, function () {
            return true;
        });

        $this->assertSame(['error' => RegistrationService::ERR_WEAK_PASSWORD], $service->confirmRegistration('plain', 'too-short'));
        $this->assertCount(1, $db->getExecutedQueries(), 'only the token lookup ran: nothing consumed, nothing activated');
    }

    public function testStartRegistrationRejectsWhenEmailAlreadyKnown(): void
    {
        $db = new MockDatabase();
        // The address claim goes through, then the first lookup
        // (llx_user.email) returns a row -> taken
        $db->setQueryResult(true)->setQueryResult(true, [['1' => 1]]);

        $service = new RegistrationService($db, function () {
            return true;
        });

        $result = $service->startRegistration(
            'marie@example.com',
            'Marie',
            'Dupont',
            null,
            '127.0.0.1'
        );

        $this->assertSame(['error' => RegistrationService::ERR_EMAIL_TAKEN], $result);
    }

    public function testEmailAlreadyKnownChecksUserAndContactTables(): void
    {
        $db = new MockDatabase();
        // user lookup misses, contact lookup hits
        $db->setQueryResult(true, [])    // user table
            ->setQueryResult(true, [['1' => 1]]); // socpeople table

        $service = new RegistrationService($db, function () {
            return true;
        });

        $this->assertTrue($service->emailAlreadyKnown('marie@example.com'));

        $queries = $db->getExecutedQueries();
        $this->assertNotEmpty($queries);
        $this->assertStringContainsString(MAIN_DB_PREFIX . 'user', $queries[0]);
        $this->assertStringContainsString(MAIN_DB_PREFIX . 'socpeople', $queries[1] ?? '');
    }

    public function testEmailAlreadyKnownReturnsFalseWhenAbsentFromBothTables(): void
    {
        $db = new MockDatabase();
        $db->setQueryResult(true, [])->setQueryResult(true, []);

        $service = new RegistrationService($db, function () {
            return true;
        });

        $this->assertFalse($service->emailAlreadyKnown('marie@example.com'));
    }
}
