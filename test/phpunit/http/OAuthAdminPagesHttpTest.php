<?php

namespace SmartAuth\Tests\Http;

/**
 * Behaviour of the OAuth2 admin pages: the setup form saves its constants,
 * the client list shows, filters, sorts and toggles the registered clients,
 * and both refuse a request without CSRF token or from a non-admin.
 *
 * Copyright (c) 2026 Eric Seigne <eric.seigne@cap-rel.fr>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Affero General Public License as
 * published by the Free Software Foundation, either version 3 of the
 * License, or (at your option) any later version.
 *
 * @requires PHP >= 8.2
 * @coversNothing
 */
class OAuthAdminPagesHttpTest extends SmartAuthSessionTestCase
{
    /** User holding smartauth->read, not admin */
    private const READER = 'oauthadmin_reader';

    private const SETUP_URL = '/custom/smartauth/admin/smartauth_oauth_setup.php';

    private const CLIENTS_URL = '/custom/smartauth/admin/smartauth_oauth_clients.php';

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        self::setUpSharedState(static function (): void {
            self::createSessionUser(self::READER, self::smartauthRights(['read']));
        });
    }

    private static function constValue(string $name): ?string
    {
        $stmt = self::databaseHandle()->prepare('SELECT value FROM llx_const WHERE name = ? AND entity = 1');
        $stmt->execute([$name]);
        $value = $stmt->fetchColumn();
        return $value === false ? null : (string) $value;
    }

    private static function seedClient(string $clientId, string $name, int $status = 1, int $entity = 1): int
    {
        $pdo = self::databaseHandle();
        $pdo->exec("INSERT INTO llx_smartauth_oauth_clients (ref, client_id, name, redirect_uris, allowed_scopes, allowed_grants,"
            . " is_confidential, require_pkce, status, datec, entity)"
            . " VALUES (" . $pdo->quote(strtoupper($clientId)) . ", " . $pdo->quote($clientId) . ", " . $pdo->quote($name) . ","
            . " '[]', '[]', '[]', 1, 0, " . $status . ", '2026-01-01 00:00:00', " . $entity . ")");
        return (int) $pdo->lastInsertId();
    }

    private static function clientStatus(int $rowid): ?int
    {
        $value = self::databaseHandle()->query('SELECT status FROM llx_smartauth_oauth_clients WHERE rowid = ' . $rowid)->fetchColumn();
        return $value === false ? null : (int) $value;
    }

    /**
     * client_id values rendered by the client list, in display order.
     *
     * @return string[]
     */
    private function listedClientIds(array $query): array
    {
        $query += ['limit' => '500'];
        $response = $this->get(self::CLIENTS_URL . '?' . http_build_query($query));
        $this->assertSame(200, $response['statusCode'], 'The client list did not render');
        $this->assertStringContainsString('name="search_client_id"', $response['body'], 'The client list did not render its filters');
        preg_match_all('#<code>([^<]+)</code>#', $response['body'], $m);
        return $m[1];
    }

    /**
     * @return array<string,string>
     */
    private static function setupForm(array $overrides = []): array
    {
        return $overrides + [
            'action' => 'update',
            'oauth_enabled' => '1',
            'oauth_issuer' => 'https://issuer.example.test',
            'access_ttl' => '1800',
            'refresh_ttl' => '7200',
            'code_ttl' => '120',
            'consent_remember' => '1',
        ];
    }

    // Setup page

    public function testSetupFormSavesTheConstants(): void
    {
        $fields = self::setupForm();
        $fields['token'] = self::csrfToken(self::adminLogin(), self::SETUP_URL);
        $response = self::requestAs(self::adminLogin(), 'POST', self::SETUP_URL, $fields);

        $this->assertSame(302, $response['statusCode'], 'The setup form must redirect after saving');
        $this->assertSame('1', self::constValue('SMARTAUTH_OAUTH_ENABLED'));
        $this->assertSame('https://issuer.example.test', self::constValue('SMARTAUTH_OAUTH_ISSUER'));
        $this->assertSame('1800', self::constValue('SMARTAUTH_OAUTH_ACCESS_TTL'));
        $this->assertSame('7200', self::constValue('SMARTAUTH_OAUTH_REFRESH_TTL'));
        $this->assertSame('120', self::constValue('SMARTAUTH_OAUTH_CODE_TTL'));
        $this->assertSame('0', self::constValue('SMARTAUTH_OAUTH_REQUIRE_PKCE'), 'An unchecked box must save 0');
        $this->assertSame('1', self::constValue('SMARTAUTH_OAUTH_CONSENT_REMEMBER'));

        $page = $this->get(self::SETUP_URL)['body'];
        $this->assertStringContainsString('value="https://issuer.example.test"', $page, 'The saved issuer is not shown back');
        $this->assertStringContainsString('name="access_ttl" value="1800"', $page, 'The saved access TTL is not shown back');
    }

    /**
     * The scope downscoping checkbox saves 1 when checked and 0 when left
     * unchecked, like the other options of the security section.
     */
    public function testSetupFormSavesTheDownscopingOption(): void
    {
        $on = self::setupForm();
        $on['scope_downscoping'] = '1';
        $on['token'] = self::csrfToken(self::adminLogin(), self::SETUP_URL);
        self::requestAs(self::adminLogin(), 'POST', self::SETUP_URL, $on);
        $this->assertSame('1', self::constValue('SMARTAUTH_OAUTH_DOWNSCOPING'));

        $off = self::setupForm();
        $off['token'] = self::csrfToken(self::adminLogin(), self::SETUP_URL);
        self::requestAs(self::adminLogin(), 'POST', self::SETUP_URL, $off);
        $this->assertSame('0', self::constValue('SMARTAUTH_OAUTH_DOWNSCOPING'), 'An unchecked downscoping box must save 0');
    }

    public function testSetupFormReplacesTooShortLifetimesByDefaults(): void
    {
        $fields = self::setupForm(['access_ttl' => '10', 'refresh_ttl' => '100', 'code_ttl' => '5']);
        $fields['token'] = self::csrfToken(self::adminLogin(), self::SETUP_URL);
        self::requestAs(self::adminLogin(), 'POST', self::SETUP_URL, $fields);

        $this->assertSame('3600', self::constValue('SMARTAUTH_OAUTH_ACCESS_TTL'));
        $this->assertSame('2592000', self::constValue('SMARTAUTH_OAUTH_REFRESH_TTL'));
        $this->assertSame('600', self::constValue('SMARTAUTH_OAUTH_CODE_TTL'));
    }

    public function testSetupFormWithoutCsrfTokenIsRefused(): void
    {
        $before = self::constValue('SMARTAUTH_OAUTH_ISSUER');

        $response = self::requestAs(self::adminLogin(), 'POST', self::SETUP_URL, self::setupForm(['oauth_issuer' => 'https://csrf.example.test']));

        $this->assertSame(403, $response['statusCode']);
        $this->assertSame($before, self::constValue('SMARTAUTH_OAUTH_ISSUER'), 'A POST without CSRF token changed the issuer');
    }

    public function testSetupFormRefusedToNonAdmin(): void
    {
        $before = self::constValue('SMARTAUTH_OAUTH_ISSUER');
        $fields = self::setupForm(['oauth_issuer' => 'https://reader.example.test']);
        $fields['token'] = self::csrfToken(self::READER, '/custom/smartauth/auth_list.php');

        $response = self::requestAs(self::READER, 'POST', self::SETUP_URL, $fields);

        $this->assertStringContainsString('Access denied', $response['body']);
        $this->assertSame($before, self::constValue('SMARTAUTH_OAUTH_ISSUER'), 'A non-admin changed the issuer');
    }

    public function testSetupCreatesTheDolibarrClientOnce(): void
    {
        $pdo = self::databaseHandle();
        $pdo->exec("DELETE FROM llx_smartauth_oauth_clients WHERE client_id = 'dolibarr-erp'");
        $count = static function () use ($pdo): int {
            return (int) $pdo->query("SELECT COUNT(*) FROM llx_smartauth_oauth_clients WHERE client_id = 'dolibarr-erp' AND entity = 1")->fetchColumn();
        };

        foreach ([1, 2] as $attempt) {
            self::requestAs(self::adminLogin(), 'POST', self::SETUP_URL, [
                'action' => 'create_dolibarr_client',
                'redirect_uri' => 'https://erp.example.test/index.php?afteroauthloginreturn=1',
                'token' => self::csrfToken(self::adminLogin(), self::SETUP_URL),
            ]);
            $this->assertSame(1, $count(), 'Attempt ' . $attempt . ': exactly one Dolibarr client must exist');
        }

        $uris = (string) $pdo->query("SELECT redirect_uris FROM llx_smartauth_oauth_clients WHERE client_id = 'dolibarr-erp'")->fetchColumn();
        $this->assertSame(['https://erp.example.test/index.php?afteroauthloginreturn=1'], json_decode($uris, true));
        $pdo->exec("DELETE FROM llx_smartauth_oauth_clients WHERE client_id = 'dolibarr-erp'");
    }

    // Client list

    public function testClientListShowsEnabledAndDisabledClientsWithoutFilter(): void
    {
        self::seedClient('probe-list-enabled', 'Probe list enabled', 1);
        self::seedClient('probe-list-disabled', 'Probe list disabled', 0);

        $ids = $this->listedClientIds([]);

        $this->assertContains('probe-list-enabled', $ids);
        $this->assertContains('probe-list-disabled', $ids, 'A disabled client must be listed without status filter');
    }

    public function testClientListFiltersOnName(): void
    {
        self::seedClient('probe-name-crm', 'Probe name CRM');
        self::seedClient('probe-name-wiki', 'Probe name Wiki');

        $ids = $this->listedClientIds(['search_name' => 'name CRM']);

        $this->assertContains('probe-name-crm', $ids);
        $this->assertNotContains('probe-name-wiki', $ids, 'The name filter is ignored');
    }

    public function testClientListFiltersOnClientId(): void
    {
        self::seedClient('probe-cid-alpha', 'Probe cid one');
        self::seedClient('probe-cid-beta', 'Probe cid two');

        $ids = $this->listedClientIds(['search_client_id' => 'cid-beta']);

        $this->assertSame(['probe-cid-beta'], $ids, 'The client_id filter is ignored');
    }

    public function testClientListFiltersOnStatus(): void
    {
        self::seedClient('probe-status-on', 'Probe status filter', 1);
        self::seedClient('probe-status-off', 'Probe status filter', 0);

        $disabled = $this->listedClientIds(['search_name' => 'Probe status filter', 'search_status' => '0']);
        $enabled = $this->listedClientIds(['search_name' => 'Probe status filter', 'search_status' => '1']);

        $this->assertSame(['probe-status-off'], $disabled, 'Filtering on disabled clients is ignored');
        $this->assertSame(['probe-status-on'], $enabled, 'Filtering on enabled clients is ignored');
    }

    public function testClientListFollowsTheRequestedSort(): void
    {
        self::seedClient('probe-sort-a', 'Probe sort A');
        self::seedClient('probe-sort-z', 'Probe sort Z');

        $asc = $this->listedClientIds(['search_name' => 'Probe sort', 'sortfield' => 't.name', 'sortorder' => 'ASC']);
        $desc = $this->listedClientIds(['search_name' => 'Probe sort', 'sortfield' => 't.name', 'sortorder' => 'DESC']);

        $this->assertSame(['probe-sort-a', 'probe-sort-z'], $asc);
        $this->assertSame(['probe-sort-z', 'probe-sort-a'], $desc);
    }

    public function testClientListDoesNotShowOtherEntity(): void
    {
        self::seedClient('probe-entity-one', 'Probe entity client', 1, 1);
        self::seedClient('probe-entity-two', 'Probe entity client', 1, 2);

        $ids = $this->listedClientIds(['search_name' => 'Probe entity client']);

        $this->assertSame(['probe-entity-one'], $ids, 'A client of entity 2 is listed in entity 1');
    }

    public function testClientListRefusedToNonAdmin(): void
    {
        self::seedClient('probe-reader-hidden', 'Probe reader hidden');

        $response = self::requestAs(self::READER, 'GET', self::CLIENTS_URL);

        $this->assertStringContainsString('Access denied', $response['body']);
        $this->assertStringNotContainsString('probe-reader-hidden', $response['body']);
    }

    public function testClientListDisablesAndEnablesAClient(): void
    {
        $client = self::seedClient('probe-toggle', 'Probe toggle');

        $this->get(self::CLIENTS_URL . '?action=disable&id=' . $client . '&token=' . self::csrfToken(self::adminLogin(), self::CLIENTS_URL));
        $this->assertSame(0, self::clientStatus($client), 'The disable link did not disable the client');

        $this->get(self::CLIENTS_URL . '?action=enable&id=' . $client . '&token=' . self::csrfToken(self::adminLogin(), self::CLIENTS_URL));
        $this->assertSame(1, self::clientStatus($client), 'The enable link did not enable the client');
    }

    public function testClientListDisableWithoutCsrfTokenIsRefused(): void
    {
        $client = self::seedClient('probe-toggle-csrf', 'Probe toggle csrf');

        $response = $this->get(self::CLIENTS_URL . '?action=disable&id=' . $client);

        $this->assertSame(403, $response['statusCode']);
        $this->assertSame(1, self::clientStatus($client), 'A cross-site GET disabled a client');
    }

    public function testClientListDeletesAClientAfterConfirmation(): void
    {
        $deleted = self::seedClient('probe-delete', 'Probe delete');
        $kept = self::seedClient('probe-delete-keep', 'Probe delete keep');

        $confirm = $this->get(self::CLIENTS_URL . '?action=delete&id=' . $deleted . '&token=' . self::csrfToken(self::adminLogin(), self::CLIENTS_URL));
        $this->assertStringContainsString('confirm_delete', $confirm['body'], 'Deleting must ask for a confirmation first');
        $this->assertSame(1, self::clientStatus($deleted), 'The client was deleted before confirmation');

        self::requestAs(self::adminLogin(), 'POST', self::CLIENTS_URL . '?id=' . $deleted, [
            'action' => 'confirm_delete',
            'confirm' => 'yes',
            'token' => self::csrfToken(self::adminLogin(), self::CLIENTS_URL),
        ]);

        $this->assertNull(self::clientStatus($deleted), 'The confirmed client must be deleted');
        $this->assertSame(1, self::clientStatus($kept), 'Another client was deleted');
    }

    public function testClientListCannotToggleAClientOfAnotherEntity(): void
    {
        $foreign = self::seedClient('probe-foreign-toggle', 'Probe foreign toggle', 1, 2);

        $this->get(self::CLIENTS_URL . '?action=disable&id=' . $foreign . '&token=' . self::csrfToken(self::adminLogin(), self::CLIENTS_URL));

        $this->assertSame(1, self::clientStatus($foreign), 'An admin of entity 1 disabled a client of entity 2');
    }

    public function testClientListCannotDeleteAClientOfAnotherEntity(): void
    {
        $foreign = self::seedClient('probe-foreign-delete', 'Probe foreign delete', 1, 2);

        self::requestAs(self::adminLogin(), 'POST', self::CLIENTS_URL . '?id=' . $foreign, [
            'action' => 'confirm_delete',
            'confirm' => 'yes',
            'token' => self::csrfToken(self::adminLogin(), self::CLIENTS_URL),
        ]);

        $this->assertSame(1, self::clientStatus($foreign), 'An admin of entity 1 deleted a client of entity 2');
    }

    // Client card

    /**
     * Scopes, grant types and service user each open with a top border, and
     * the scope and grant blocks end with their machine-to-machine help.
     */
    private function assertClientFormBlocksAreSeparated(string $body, string $form): void
    {
        $this->assertStringNotContainsString('SmartAuthOAuthScopesHelp', $body, $form . ': the scope help key has no translation');
        $this->assertStringNotContainsString('SmartAuthOAuthGrantsHelp', $body, $form . ': the grant help key has no translation');

        $this->assertMatchesRegularExpression(
            '#<td class="tdtop bordertop">[^<]+</td><td class="bordertop">(?:(?!</td>).)*name="allowed_scopes\[\]"(?:(?!</td>).)*'
            . '<span class="opacitymedium small">[^<]*\(client_credentials\)[^<]*</span></td></tr>#s',
            $body,
            $form . ': the scope block has no separator or no machine-to-machine help'
        );
        $this->assertMatchesRegularExpression(
            '#<td class="tdtop bordertop">[^<]+</td><td class="bordertop">(?:(?!</td>).)*name="allowed_grants\[\]"(?:(?!</td>).)*'
            . '<span class="opacitymedium small">[^<]*client_credentials[^<]*</span></td></tr>#s',
            $body,
            $form . ': the grant block has no separator or no machine-to-machine help'
        );
        $this->assertMatchesRegularExpression(
            '#<td class="bordertop">[^<]+</td><td class="bordertop">(?:(?!</td>).)*name="fk_service_user"#s',
            $body,
            $form . ': the service user block has no separator'
        );
    }

    public function testCreateFormSeparatesScopesGrantsAndServiceUser(): void
    {
        $response = $this->get('/custom/smartauth/admin/smartauth_oauth_client_card.php?action=create');

        $this->assertSame(200, $response['statusCode'], 'The client creation form did not render');
        $this->assertClientFormBlocksAreSeparated($response['body'], 'Creation form');
    }

    public function testEditFormSeparatesScopesGrantsAndServiceUser(): void
    {
        $client = self::seedClient('probe-edit-blocks', 'Probe edit blocks');

        $response = $this->get('/custom/smartauth/admin/smartauth_oauth_client_card.php?action=edit&id=' . $client);

        $this->assertSame(200, $response['statusCode'], 'The client edit form did not render');
        $this->assertClientFormBlocksAreSeparated($response['body'], 'Edit form');
    }
    /**
     * A redirect_uris value posted with a real newline is stored as separate
     * URIs, and the edit page afterwards shows them on separate real lines:
     * the textarea must not escape the newlines into a literal "\n".
     */
    public function testClientCardKeepsRealNewlinesInRedirectUris(): void
    {
        $pdo = self::databaseHandle();
        $stmt = $pdo->prepare("INSERT INTO llx_smartauth_oauth_clients (ref, client_id, client_secret, name, description, redirect_uris, allowed_scopes, allowed_grants,"
            . " is_confidential, require_pkce, access_token_lifetime, refresh_token_lifetime, status, datec, entity)"
            . " VALUES (?, ?, ?, ?, ?, '[]', '[]', '[]', 1, 0, 3600, 2592000, 1, '2026-01-01 00:00:00', 1)");
        $stmt->execute([
            'PROBE-REALNL', 'probe-real-nl', 'probe-secret', 'Probe real newline',
            'Seeded by testClientCardKeepsRealNewlinesInRedirectUris',
        ]);
        $client = (int) $pdo->lastInsertId();
        $this->assertGreaterThan(0, $client, 'The probe OAuth client was not seeded');

        $card = '/custom/smartauth/admin/smartauth_oauth_client_card.php';

        // (a) POST with a real newline between the two URIs: stored as two URIs.
        $postResponse = self::requestAs(self::adminLogin(), 'POST', $card, [
            'token' => self::csrfToken(self::adminLogin(), $card . '?id=' . $client . '&action=edit'),
            'action' => 'update',
            'id' => (string) $client,
            'name' => 'Probe real newline',
            'description' => '',
            'redirect_uris' => "http://localhost/cb\nhttps://example.com/cb",
            'allowed_scopes' => ['openid'],
            'allowed_grants' => ['authorization_code'],
            'fk_service_user' => '0',
            'require_pkce' => '0',
            'access_token_lifetime' => '3600',
            'refresh_token_lifetime' => '2592000',
        ]);
        $this->assertSame(302, $postResponse['statusCode'], 'The update did not redirect (HTTP ' . $postResponse['statusCode'] . ')');

        $stored = json_decode((string) $pdo->query("SELECT redirect_uris FROM llx_smartauth_oauth_clients WHERE rowid = " . $client)->fetchColumn(), true);
        $this->assertSame(
            ['http://localhost/cb', 'https://example.com/cb'],
            $stored,
            'The posted real newline was not split into separate URIs'
        );

        // (b) The edit page shows the two URIs on separate real lines, not a literal "\n".
        $response = $this->get($card . '?action=edit&id=' . $client);
        $this->assertSame(200, $response['statusCode'], 'The client edit form did not render');
        $this->assertSame(
            1,
            preg_match('~<textarea[^>]*name="redirect_uris"[^>]*>(.*?)</textarea>~s', $response['body'], $m),
            'The edit page has no redirect_uris textarea'
        );
        $this->assertStringContainsString(
            "http://localhost/cb\nhttps://example.com/cb",
            $m[1],
            'The edit textarea does not show the URIs on separate real lines'
        );
        $this->assertStringNotContainsString('\\n', $m[1], 'The edit textarea escapes the newlines into a literal backslash-n');

        $pdo->exec("DELETE FROM llx_smartauth_oauth_clients WHERE rowid = " . $client);
    }
}
