<?php

/**
 * Integration tests for RegistrationService::startRegistration
 * (Lot 5 of the SSO spec).
 *
 * Asserts that a successful registration creates:
 *   - a thirdparty in prospect mode (client=0, prospect=1)
 *   - a contact attached to that thirdparty
 *   - an external user (statut=0, fk_soc set)
 *   - a row in llx_smartauth_email_validation with the right purpose
 *
 * Uses an injected emailSender callable so no real SMTP is reached.
 *
 * @covers \SmartAuth\Api\Account\RegistrationService
 */

namespace SmartAuth\Tests\IntegrationDolibarr\Account;

use SmartAuth\Tests\IntegrationDolibarr\DolibarrRealTestCase;
use SmartAuth\Api\Account\RegistrationService;

dol_include_once('/smartauth/api/Account/EmailValidationToken.php');
dol_include_once('/smartauth/api/Account/RegistrationService.php');
dol_include_once('/smartauth/api/OAuth2/OAuthConfig.php');

class RegistrationServiceTest extends DolibarrRealTestCase
{
    /** @var RegistrationService */
    private $service;

    /** @var array<int, array{to:string,subject:string,text:string,html:string}> */
    private $sentEmails = [];

    protected function setUp(): void
    {
        parent::setUp();

        global $conf;
        $conf->global->SMARTAUTH_OAUTH_ISSUER = 'https://auth.test.example.com';
        $conf->global->SMARTAUTH_REGISTER_TOKEN_TTL = 86400;
        $conf->global->SMARTAUTH_DEFAULT_USER = 1;
        // The default leopard module ships incomplete in the SQLite test
        // package (missing prefixIsRequired). Use monkey which works fine.
        $conf->global->SOCIETE_CODECLIENT_ADDON = 'mod_codeclient_monkey';
        $conf->global->SOCIETE_CODEFOURNISSEUR_ADDON = 'mod_codefournisseur_panda';

        $this->sentEmails = [];
        $this->service = new RegistrationService($this->db, function ($to, $subject, $text, $html) {
            $this->sentEmails[] = compact('to', 'subject', 'text', 'html');
            return true;
        });

        // Make sure the email_validation table exists. The bootstrap already
        // runs the module init, but be defensive in case the SQLite test DB
        // is reused without the new schema.
        $this->ensureEmailValidationTable();

        // Clean rows possibly left by previous tests
        $this->db->query("DELETE FROM " . MAIN_DB_PREFIX . "smartauth_email_validation");
    }

    public function testStartRegistrationCreatesProspectContactAndInactiveAccount(): void
    {
        $email = 'newuser_' . uniqid() . '@example.com';
        $result = $this->service->startRegistration(
            $email,
            'SuperLong1Password',
            'Marie',
            'Dupont',
            null,
            '203.0.113.7'
        );

        $this->assertArrayNotHasKey('error', $result, 'Registration should succeed');
        $this->assertArrayHasKey('account_id', $result);
        $this->assertSame('account', $result['subject_type']);
        $this->assertSame($email, $result['token_sent_to_email']);

        $accountId = (int) $result['account_id'];
        $this->assertGreaterThan(0, $accountId);

        // Portal account: inactive, login = email, site smartauth, fk_soc set,
        // password verifiable.
        $acc = $this->fetchAccountRow($accountId);
        $this->assertNotNull($acc);
        $this->assertSame(0, (int) $acc['status'], 'New account must be inactive (status=0)');
        $this->assertSame($email, strtolower((string) $acc['login']));
        $this->assertSame('smartauth', (string) $acc['site']);
        $this->assertGreaterThan(0, (int) $acc['fk_soc'], 'Account must be linked to its thirdparty');
        $this->assertTrue(dol_verifyHash('SuperLong1Password', (string) $acc['pass_crypted']), 'Stored password must verify');

        // thirdparty in prospect mode (Dolibarr encodes that as client=2)
        $thirdpartyId = (int) $acc['fk_soc'];
        $thirdparty = $this->fetchSocieteRow($thirdpartyId);
        $this->assertNotNull($thirdparty);
        $this->assertSame(2, (int) $thirdparty['client'], 'Thirdparty must be flagged as prospect (client=2)');

        // a contact exists for that thirdparty with the registered email
        $contactCount = $this->getTableCount('socpeople', [
            'fk_soc' => $thirdpartyId,
            'email' => $email,
        ]);
        $this->assertGreaterThanOrEqual(1, $contactCount, 'Contact must be attached to the thirdparty');

        // a register token row exists, keyed to the account subject
        $tokenRows = $this->getTableCount('smartauth_email_validation', [
            'fk_societe_account' => $accountId,
            'subject_type' => 'account',
            'purpose' => 'register',
        ]);
        $this->assertSame(1, $tokenRows, 'Exactly one account register token must be stored');

        // email was dispatched (via the injected sender)
        $this->assertCount(1, $this->sentEmails);
        $this->assertSame($email, $this->sentEmails[0]['to']);
        $this->assertStringContainsString('/register/confirm', (string) $this->sentEmails[0]['text']);
    }

    public function testStartRegistrationDoesNotCreateAccountOnEmailFailure(): void
    {
        // Force the email sender to fail; the service must rollback so no
        // partial thirdparty / account remains.
        $this->sentEmails = [];
        $service = new RegistrationService($this->db, function () {
            return false;
        });

        $email = 'failuser_' . uniqid() . '@example.com';
        $result = $service->startRegistration(
            $email,
            'SuperLong1Password',
            'Bob',
            'Failed',
            null,
            '127.0.0.1'
        );

        $this->assertSame(['error' => RegistrationService::ERR_EMAIL_FAILED], $result);

        // No portal account matches that login after rollback
        $sql = "SELECT COUNT(*) AS cnt FROM " . MAIN_DB_PREFIX . "societe_account WHERE login = '" . $this->db->escape($email) . "'";
        $resql = $this->db->query($sql);
        $obj = $this->db->fetch_object($resql);
        $this->assertSame(0, (int) $obj->cnt, 'Failed registration must not leave a societe_account row behind');
    }

    public function testStartRegistrationRefusesAlreadyKnownEmail(): void
    {
        // Pre-existing active user with the email
        $email = 'taken_' . uniqid() . '@example.com';
        $this->createTestUser(['email' => $email, 'pass' => 'SuperLong1Password']);

        $result = $this->service->startRegistration(
            $email,
            'SuperLong1Password',
            'Marie',
            'Dupont',
            null,
            '127.0.0.1'
        );

        $this->assertSame(['error' => RegistrationService::ERR_EMAIL_TAKEN], $result);
        $this->assertCount(0, $this->sentEmails);
    }

    private function fetchAccountRow(int $accountId): ?array
    {
        $sql = "SELECT rowid, login, pass_crypted, fk_soc, site, status";
        $sql .= " FROM " . MAIN_DB_PREFIX . "societe_account WHERE rowid = " . ((int) $accountId);
        $resql = $this->db->query($sql);
        if (!$resql) {
            return null;
        }
        $obj = $this->db->fetch_object($resql);
        if (!$obj) {
            return null;
        }
        return [
            'rowid' => (int) $obj->rowid,
            'login' => (string) $obj->login,
            'pass_crypted' => (string) $obj->pass_crypted,
            'fk_soc' => (int) $obj->fk_soc,
            'site' => (string) $obj->site,
            'status' => (int) $obj->status,
        ];
    }

    private function fetchSocieteRow(int $thirdpartyId): ?array
    {
        // The Dolibarr SQLite test schema only stores client/prospect status
        // in the `client` column (bit 1 = customer, bit 2 = prospect).
        $sql = "SELECT rowid, nom, client FROM " . MAIN_DB_PREFIX . "societe WHERE rowid = " . ((int) $thirdpartyId);
        $resql = $this->db->query($sql);
        if (!$resql) {
            return null;
        }
        $obj = $this->db->fetch_object($resql);
        if (!$obj) {
            return null;
        }
        return [
            'rowid' => (int) $obj->rowid,
            'nom' => (string) $obj->nom,
            'client' => (int) $obj->client,
        ];
    }

    private function ensureEmailValidationTable(): void
    {
        $sql = "SELECT name FROM sqlite_master WHERE type='table' AND name='" . MAIN_DB_PREFIX . "smartauth_email_validation'";
        $resql = $this->db->query($sql);
        if ($resql && $this->db->num_rows($resql) > 0) {
            return;
        }
        // Fallback: create the table from the install SQL file. The bootstrap
        // normally does this via _load_tables, but be defensive.
        $createSql = file_get_contents(dirname(__DIR__, 4) . '/sql/llx_smartauth_email_validation.sql');
        if ($createSql !== false) {
            $this->db->query($createSql);
        }
    }

    private function insertPortalAccount(string $login, string $site): void
    {
        $sql = "INSERT INTO " . MAIN_DB_PREFIX . "societe_account (entity, login, site, status, fk_soc, fk_user_creat, date_creation)"
            . " VALUES (1, '" . $this->db->escape($login) . "', '" . $this->db->escape($site) . "', 1, 0, 1, '" . $this->db->idate(dol_now()) . "')";
        $this->db->query($sql);
        $this->assertSame(1, $this->getTableCount('societe_account', ['login' => $login, 'site' => $site]), $this->db->lasterror());
    }

    /**
     * An account of another website (a site SmartAuth does not authenticate
     * on) is another identity: it does not make the address taken here.
     */
    public function testAnAccountOfAnotherSiteDoesNotTakeTheAddress(): void
    {
        $email = 'othersite_' . uniqid() . '@example.com';
        $this->insertPortalAccount($email, 'some_other_website');

        $result = $this->service->startRegistration($email, 'SuperLong1Password', 'Ann', 'Other', null, '203.0.113.8');

        $this->assertArrayNotHasKey('error', $result, json_encode($result));
    }

    /**
     * A registration in progress for the same address holds a claim: a second
     * one must be refused instead of creating a duplicate account.
     */
    public function testAConcurrentRegistrationOfTheSameAddressIsRefused(): void
    {
        $email = 'claimed_' . uniqid() . '@example.com';
        $this->db->query("INSERT INTO " . MAIN_DB_PREFIX . "smartauth_registration_claim (entity, email_key, datec)"
            . " VALUES (1, '" . $this->db->escape($email) . "', '" . $this->db->idate(dol_now()) . "')");

        $result = $this->service->startRegistration($email, 'SuperLong1Password', 'Ann', 'Twice', null, '203.0.113.8');

        $this->assertSame(RegistrationService::ERR_EMAIL_TAKEN, $result['error'] ?? null);
    }

    public function testTheClaimIsReleasedOnceTheRegistrationIsDone(): void
    {
        $email = 'released_' . uniqid() . '@example.com';

        $this->service->startRegistration($email, 'SuperLong1Password', 'Ann', 'Once', null, '203.0.113.8');

        $this->assertSame(0, $this->getTableCount('smartauth_registration_claim', ['email_key' => $email]));
    }

    /**
     * A taken login is a taken address: no "address+1" login that the
     * password reset, which looks accounts up by address, cannot find.
     */
    public function testATakenLoginIsNotSuffixed(): void
    {
        $email = 'suffix_' . uniqid() . '@example.com';
        $this->insertPortalAccount($email, 'smartauth');

        $method = new \ReflectionMethod(RegistrationService::class, 'createInactivePortalAccount');
        $method->setAccessible(true);
        $accountId = $method->invoke($this->service, 0, 0, $email, 'SuperLong1Password');

        $this->assertLessThanOrEqual(0, $accountId);
        $this->assertSame(0, $this->getTableCount('societe_account', ['login' => $email . '+1']));
    }
}
