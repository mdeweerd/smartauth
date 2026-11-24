<?php

namespace SmartAuth\Tests\Http;

/**
 * Access control and entity isolation of the server-rendered pages of the
 * module (dashboard, lists, cards), exercised through real Dolibarr sessions
 * of users holding different permissions.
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
class PageSecurityHttpTest extends SmartAuthSessionTestCase
{
    /** User without any SmartAuth permission */
    private const NORIGHT = 'pagesec_noright';

    /** User holding smartauth->read only */
    private const READER = 'pagesec_reader';

    /** Marker e-mail of a user living in entity 2 */
    private const OTHER_ENTITY_EMAIL = 'leak-entity2@example.test';

    private static int $readerId = 0;
    private static int $otherEntityUserId = 0;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        self::setUpSharedState(static function (): void {
            self::createSessionUser(self::NORIGHT);
            self::$readerId = self::createSessionUser(self::READER, self::smartauthRights(['read']));
            self::seedOtherEntity();
        });
    }

    /**
     * A user of entity 2 with an active token, which no page of entity 1 may show.
     */
    private static function seedOtherEntity(): void
    {
        $pdo = self::databaseHandle();
        $pdo->exec("INSERT INTO llx_user (entity, login, lastname, firstname, email, statut, datec, admin)"
            . " VALUES (2, 'pagesec_entity2', 'Entity2', 'User', " . $pdo->quote(self::OTHER_ENTITY_EMAIL)
            . ", 1, '2026-01-01 00:00:00', 0)");
        self::$otherEntityUserId = (int) $pdo->lastInsertId();

        $pdo->exec("INSERT INTO llx_smartauth_auth"
            . " (appuid, salt, date_creation, date_lastused, date_eol, fk_user_creat, fk_authid,"
            . "  auth_element, token_type, ip, fk_device_id, status, entity)"
            . " VALUES (" . self::MODULE_NUMERO . ", 'salt', '2026-01-01 00:00:00', '2026-01-01 00:00:00',"
            . " '2099-01-01 00:00:00', " . self::$otherEntityUserId . ", " . self::$otherEntityUserId . ","
            . " 'user', 'access', '10.2.2.2', 0, 1, 2)");
    }

    private static function assertForbidden(array $response, string $message): void
    {
        self::assertTrue(strpos($response['body'], 'Access denied') !== false, $message);
    }

    /**
     * POST on the token list in the session of $login (null = admin).
     *
     * @return array{statusCode:int,headers:array<string,string>,headers_all:array<string,string[]>,body:string,json:mixed}
     */
    private static function postAuthList(?string $login, array $fields): array
    {
        $login = $login ?? self::adminLogin();
        $fields['token'] = self::csrfToken($login, '/custom/smartauth/auth_list.php');
        return self::requestAs($login, 'POST', '/custom/smartauth/auth_list.php', $fields);
    }

    public function testAuthListMassDisableSkipsTokensOfOtherUsers(): void
    {
        $foreign = self::seedToken(1);

        self::postAuthList(self::READER, [
            'massaction' => 'disable',
            'confirmmassaction' => '1',
            'toselect' => [$foreign],
        ]);

        $this->assertSame(1, self::tokenStatus($foreign), 'A reader must not disable the token of another user');
    }

    public function testAuthListMassDisableActsOnOwnToken(): void
    {
        $own = self::seedToken(self::$readerId);

        self::postAuthList(self::READER, [
            'massaction' => 'disable',
            'confirmmassaction' => '1',
            'toselect' => [$own],
        ]);

        $this->assertNotSame(1, self::tokenStatus($own), 'The owner must still be able to disable their token');
        $this->assertNotNull(self::tokenStatus($own), 'Disabling must keep the row');
    }

    public function testAuthListMassDeleteRefusedToNonAdmin(): void
    {
        $own = self::seedToken(self::$readerId);

        self::postAuthList(self::READER, [
            'action' => 'delete',
            'confirm' => 'yes',
            'toselect' => [$own],
        ]);

        $this->assertSame(1, self::tokenStatus($own), 'Deleting tokens is reserved to admins');
    }

    public function testAuthListMassDeleteSkipsOtherEntity(): void
    {
        $foreignEntity = self::seedToken(self::$otherEntityUserId, 2);

        self::postAuthList(null, [
            'action' => 'delete',
            'confirm' => 'yes',
            'toselect' => [$foreignEntity],
        ]);

        $this->assertSame(1, self::tokenStatus($foreignEntity), 'An admin of entity 1 must not delete a token of entity 2');
    }

    /**
     * @return array{statusCode:int,headers:array<string,string>,headers_all:array<string,string[]>,body:string,json:mixed}
     */
    private static function postAuthCard(string $login, array $fields, string $query = ''): array
    {
        $fields['token'] = self::csrfToken($login, '/custom/smartauth/auth_list.php');
        return self::requestAs($login, 'POST', '/custom/smartauth/auth_card.php' . $query, $fields);
    }

    private static function countTokensWithElement(string $authElement): int
    {
        $stmt = self::databaseHandle()->prepare("SELECT COUNT(*) FROM llx_smartauth_auth WHERE auth_element = ?");
        $stmt->execute([$authElement]);
        return (int) $stmt->fetchColumn();
    }

    /**
     * fk_device_id is NOT NULL in the table: a token row needs a real device.
     */
    private static function seededDeviceId(): string
    {
        $token = self::seedToken(1);
        return (string) self::databaseHandle()->query("SELECT fk_device_id FROM llx_smartauth_auth WHERE rowid = " . $token)->fetchColumn();
    }

    public function testAuthCardAddWorksForAdmin(): void
    {
        $fields = [
            'action' => 'add',
            'appuid' => '1',
            'fk_authid' => '1',
            'auth_element' => 'added-by-admin',
            'fk_device_id' => self::seededDeviceId(),
            'status' => '1',
            'date_creationday' => '1', 'date_creationmonth' => '1', 'date_creationyear' => '2026',
            'date_creationhour' => '0', 'date_creationmin' => '0',
            'token' => self::csrfToken(self::adminLogin(), '/custom/smartauth/auth_list.php'),
        ];
        self::requestAs(self::adminLogin(), 'POST', '/custom/smartauth/auth_card.php', $fields);

        $this->assertSame(1, self::countTokensWithElement('added-by-admin'), 'The add form must work for an admin');
    }

    public function testAuthCardAddRefusedToNonAdmin(): void
    {
        self::postAuthCard(self::READER, [
            'action' => 'add',
            'appuid' => '1',
            'fk_authid' => '1',
            'auth_element' => 'forged-by-reader',
            'fk_device_id' => self::seededDeviceId(),
            'status' => '1',
            'date_creationday' => '1', 'date_creationmonth' => '1', 'date_creationyear' => '2026',
            'date_creationhour' => '0', 'date_creationmin' => '0',
        ]);

        $this->assertSame(0, self::countTokensWithElement('forged-by-reader'), 'A reader must not create token rows');
    }

    /**
     * Tokens have no validation step: the generic confirm_validate action
     * must be ignored, not end in a fatal error on a missing method.
     */
    public function testAuthCardIgnoresTheGenericValidateAction(): void
    {
        $token = self::seedToken(1);
        $response = self::requestAs(self::adminLogin(), 'POST', '/custom/smartauth/auth_card.php?id=' . $token, [
            'action' => 'confirm_validate',
            'confirm' => 'yes',
            'token' => self::csrfToken(self::adminLogin(), '/custom/smartauth/auth_list.php'),
        ]);

        $this->assertLessThan(500, $response['statusCode']);
        $this->assertStringNotContainsString('Fatal error', $response['body']);
        $this->assertSame(1, self::tokenStatus($token));
    }

    public function testAuthCardShowsOwnTokenToItsOwner(): void
    {
        $own = self::seedToken(self::$readerId);

        $response = self::requestAs(self::READER, 'GET', '/custom/smartauth/auth_card.php?id=' . $own);

        $this->assertFalse(strpos($response['body'], 'Access denied') !== false, 'The owner must be able to open their token');
    }

    public function testAuthCardUpdateRefusedToOwner(): void
    {
        $own = self::seedToken(self::$readerId);
        self::databaseHandle()->exec("UPDATE llx_smartauth_auth SET status = 9 WHERE rowid = " . $own);

        self::postAuthCard(self::READER, [
            'action' => 'update',
            'id' => (string) $own,
            'appuid' => '1',
            'fk_authid' => (string) self::$readerId,
            'auth_element' => 'user',
            'status' => '1',
            'date_creationday' => '1', 'date_creationmonth' => '1', 'date_creationyear' => '2026',
            'date_creationhour' => '0', 'date_creationmin' => '0',
        ], '?id=' . $own);

        $this->assertSame(9, self::tokenStatus($own), 'The owner must not resurrect a revoked token');
    }

    public function testLogsListRefusesUserWithoutReadRight(): void
    {
        $response = self::requestAs(self::NORIGHT, 'GET', '/custom/smartauth/logs_list.php');

        self::assertForbidden($response, 'The API logs must require smartauth->read');
    }

    public function testLogsListShowsAReaderTheLogsOfTheirTokensOnly(): void
    {
        self::seedLog(self::seedToken(self::$readerId), 1, '/probe-log-reader');
        self::seedLog(self::seedToken(1), 1, '/probe-log-admin');

        $body = self::requestAs(self::READER, 'GET', '/custom/smartauth/logs_list.php')['body'];

        $this->assertTrue(strpos($body, '/probe-log-reader') !== false, 'A reader must see the logs of their own tokens');
        $this->assertFalse(strpos($body, '/probe-log-admin') !== false, 'A reader must not see the logs of other users');
    }

    public function testLogsListDoesNotShowOtherEntity(): void
    {
        self::seedLog(self::seedToken(self::$otherEntityUserId, 2), 2, '/probe-log-entity2');
        self::seedLog(self::seedToken(1), 1, '/probe-log-entity1');

        $body = $this->get('/custom/smartauth/logs_list.php')['body'];

        $this->assertTrue(strpos($body, '/probe-log-entity1') !== false, 'The admin must see the logs of the entity');
        $this->assertFalse(strpos($body, '/probe-log-entity2') !== false, 'Logs of entity 2 must not be listed in entity 1');
    }

    public function testLogsListDeleteRefusedToNonAdmin(): void
    {
        $logId = self::seedLog(self::seedToken(self::$readerId), 1, '/probe-log-keep');

        self::requestAs(self::READER, 'POST', '/custom/smartauth/logs_list.php', [
            'action' => 'delete',
            'confirm' => 'yes',
            'toselect' => [$logId],
            'token' => self::csrfToken(self::READER, '/custom/smartauth/logs_list.php'),
        ]);

        $remaining = (int) self::databaseHandle()->query("SELECT COUNT(*) FROM llx_smartauth_logs WHERE rowid = " . $logId)->fetchColumn();
        $this->assertSame(1, $remaining, 'Purging the audit trail is reserved to admins');
    }

    public function testPushLogsListDoesNotShowOtherEntity(): void
    {
        $pdo = self::databaseHandle();
        foreach ([1 => 'Probe push entity1', 2 => 'Probe push entity2'] as $entity => $title) {
            $pdo->exec("INSERT INTO llx_smartauth_push_logs (subject_type, fk_user, entity, notification_title, success, date_creation)"
                . " VALUES ('user', 1, " . $entity . ", " . $pdo->quote($title) . ", 1, '2026-01-01 00:00:00')");
        }

        $body = $this->get('/custom/smartauth/push_logs_list.php')['body'];

        $this->assertTrue(strpos($body, 'Probe push entity1') !== false, 'The push logs of the entity must be listed');
        $this->assertFalse(strpos($body, 'Probe push entity2') !== false, 'Push logs of entity 2 must not be listed in entity 1');
    }

    public function testDevicesListShowsAReaderTheirOwnDevicesOnly(): void
    {
        self::seedDevice(self::$readerId, 1, 'Probe device of reader');
        self::seedDevice(1, 1, 'Probe device of admin');

        $body = self::requestAs(self::READER, 'GET', '/custom/smartauth/smartauthdevices_list.php')['body'];

        $this->assertTrue(strpos($body, 'Probe device of reader') !== false, 'A reader must see their own devices');
        $this->assertFalse(strpos($body, 'Probe device of admin') !== false, 'A reader must not see the devices of other users');
    }

    public function testDevicesListRefusesUserWithoutReadRight(): void
    {
        self::assertForbidden(
            self::requestAs(self::NORIGHT, 'GET', '/custom/smartauth/smartauthdevices_list.php'),
            'The device list must require smartauth->read'
        );
    }

    public function testDeviceCardRefusesTheDeviceOfAnotherUser(): void
    {
        $adminDevice = self::seedDevice(1, 1, 'Probe admin device card');

        $body = self::requestAs(self::READER, 'GET', '/custom/smartauth/smartauthdevices_card.php?id=' . $adminDevice)['body'];

        $this->assertFalse(strpos($body, 'Probe admin device card') !== false, 'A reader must not open the device of another user');
    }

    public function testDeviceCardRefusesADeviceOfAnotherEntity(): void
    {
        $foreign = self::seedDevice(self::$otherEntityUserId, 2, 'Probe entity2 device card');

        $body = $this->get('/custom/smartauth/smartauthdevices_card.php?id=' . $foreign)['body'];

        $this->assertFalse(strpos($body, 'Probe entity2 device card') !== false, 'An admin of entity 1 must not open a device of entity 2');
    }

    public function testDeviceCardDeleteRefusedToItsOwner(): void
    {
        $own = self::seedDevice(self::$readerId, 1, 'Probe device kept');

        self::requestAs(self::READER, 'POST', '/custom/smartauth/smartauthdevices_card.php?id=' . $own, [
            'action' => 'confirm_delete',
            'confirm' => 'yes',
            'id' => (string) $own,
            'token' => self::csrfToken(self::READER, '/custom/smartauth/smartauthdevices_list.php'),
        ]);

        $remaining = (int) self::databaseHandle()->query("SELECT COUNT(*) FROM llx_smartauth_devices WHERE rowid = " . $own)->fetchColumn();
        $this->assertSame(1, $remaining, 'Deleting a device (and its tokens) is reserved to admins');
    }

    public function testDeviceDocumentRefusesTheDeviceOfAnotherUser(): void
    {
        $adminDevice = self::seedDevice(1, 1, 'Probe admin device doc');

        $body = self::requestAs(self::READER, 'GET', '/custom/smartauth/smartauthdevices_document.php?id=' . $adminDevice)['body'];

        self::assertForbidden(['status' => 200, 'body' => $body], 'A reader must not reach the files of the device of another user');
    }

    public function testOAuthClientListShowsEnabledClientsByDefault(): void
    {
        $pdo = self::databaseHandle();
        $pdo->exec("INSERT INTO llx_smartauth_oauth_clients (ref, client_id, name, redirect_uris, allowed_scopes, allowed_grants,"
            . " is_confidential, require_pkce, status, datec, entity)"
            . " VALUES ('PROBE-EN', 'probe-enabled-client', 'Probe enabled client', '[]', '[]', '[]', 1, 0, 1, '2026-01-01 00:00:00', 1)");

        $body = $this->get('/custom/smartauth/admin/smartauth_oauth_clients.php')['body'];

        $this->assertTrue(strpos($body, 'probe-enabled-client') !== false, 'An enabled client must be listed without any filter');
    }

    /**
     * @dataProvider searchAllListProvider
     */
    public function testGlobalSearchDoesNotBreakTheList(string $page): void
    {
        // A term no row holds: with a single match, MAIN_SEARCH_DIRECT_OPEN_IF_ONLY_ONE
        // redirects to the card of that row instead of rendering the list.
        $response = $this->get('/custom/smartauth/' . $page . '?search_all=nomatchsearchall');

        $this->assertSame(200, $response['statusCode']);
        $this->assertFalse(strpos($response['body'], 'Fatal error') !== false || strpos($response['body'], 'TypeError') !== false, $page . ' fails on search_all');
        $this->assertTrue(strpos($response['body'], 'FilterOnInto') !== false || strpos($response['body'], 'divsearchfieldfilter') !== false, $page . ' must render the global filter');
    }

    /**
     * @return array<string,array{0:string}>
     */
    public function searchAllListProvider(): array
    {
        return [
            'tokens'  => ['auth_list.php'],
            'logs'    => ['logs_list.php'],
            'devices' => ['smartauthdevices_list.php'],
        ];
    }

    /**
     * A token whose owner no longer exists must still render all its cells,
     * otherwise every following column of the row shifts left.
     */
    public function testAuthListKeepsTheColumnsOfATokenWithoutOwner(): void
    {
        $orphan = self::seedToken(999999);
        self::seedToken(1);

        $body = $this->get('/custom/smartauth/auth_list.php?limit=500')['body'];

        $this->assertSame(1, preg_match('#<tr data-rowid="' . $orphan . '" class="oddeven">(.*?)</tr>#s', $body, $orphanRow), 'The orphan token must be listed');
        $this->assertSame(1, preg_match('#<tr data-rowid="(?!' . $orphan . '")\d+" class="oddeven">(.*?)</tr>#s', $body, $otherRow));
        $this->assertSame(substr_count($otherRow[1], '<td'), substr_count($orphanRow[1], '<td'), 'The row of an orphan token lacks cells');
    }

    public function testLogsListFollowsTheRequestedSort(): void
    {
        $token = self::seedToken(1);
        $pdo = self::databaseHandle();
        foreach (array('10.0.0.1' => '/probe-sort-first', '10.0.0.9' => '/probe-sort-last') as $ip => $url) {
            $logId = self::seedLog($token, 1, $url);
            $pdo->exec("UPDATE llx_smartauth_logs SET ip = " . $pdo->quote($ip) . " WHERE rowid = " . $logId);
        }

        $asc = $this->get('/custom/smartauth/logs_list.php?limit=500&sortfield=t.ip&sortorder=ASC')['body'];
        $desc = $this->get('/custom/smartauth/logs_list.php?limit=500&sortfield=t.ip&sortorder=DESC')['body'];

        $this->assertLessThan(strpos($asc, '/probe-sort-last'), strpos($asc, '/probe-sort-first'), 'Sorting by IP ascending is ignored');
        $this->assertLessThan(strpos($desc, '/probe-sort-first'), strpos($desc, '/probe-sort-last'), 'Sorting by IP descending is ignored');
        $this->assertStringNotContainsString('logs_card.php', $asc, 'Link to a page that does not exist');
    }

    /**
     * The salt is part of the signing key of the token: no screen shows it.
     */
    public function testTokenCardDoesNotShowTheSalt(): void
    {
        $token = self::seedToken(1);
        self::databaseHandle()->exec("UPDATE llx_smartauth_auth SET salt = 'saltprobe0123456789abcdef0123456' WHERE rowid = " . $token);

        $body = $this->get('/custom/smartauth/auth_card.php?id=' . $token)['body'];

        $this->assertTrue(strpos($body, 'smartAuthLastIP') !== false || strpos($body, '10.9.9.9') !== false, 'The card must render');
        $this->assertFalse(strpos($body, 'saltprobe0123456789abcdef0123456') !== false, 'The token salt is displayed');
    }

    /**
     * The setup page instantiated the class named by ?object= (ModuleBuilder
     * document-model code, unused by this module).
     */
    public function testSetupPageDoesNotInstantiateARequestedClass(): void
    {
        $response = $this->get('/custom/smartauth/admin/setup.php?action=specimen&module=x&object=SplFileObject');

        $this->assertSame(200, $response['statusCode'], 'The setup page failed on a crafted object parameter');
        $this->assertFalse(strpos($response['body'], 'TypeError') !== false || strpos($response['body'], 'Fatal error') !== false, 'The requested class was instantiated');
    }

    private static function constValue(string $name): ?string
    {
        $stmt = self::databaseHandle()->prepare("SELECT value FROM llx_const WHERE name = ?");
        $stmt->execute([$name]);
        $value = $stmt->fetchColumn();
        return $value === false ? null : (string) $value;
    }

    public function testVapidRotationWithoutCsrfTokenIsRefused(): void
    {
        $before = self::constValue('SMARTAUTH_VAPID_PUBLIC_KEY');
        $this->assertNotEmpty($before, 'The module activation generates the VAPID keys');

        $this->get('/custom/smartauth/admin/setup.php?action=vapidregenerate');

        $this->assertSame($before, self::constValue('SMARTAUTH_VAPID_PUBLIC_KEY'), 'A cross-site GET rotated the VAPID keys');
    }

    public function testApiAudienceGrantWithoutCsrfTokenIsRefused(): void
    {
        $pdo = self::databaseHandle();
        $pdo->exec("INSERT INTO llx_smartauth_oauth_clients (ref, client_id, name, redirect_uris, allowed_scopes, allowed_grants,"
            . " is_confidential, require_pkce, status, datec, entity)"
            . " VALUES ('PROBE-AUD', 'probe-audience-client', 'Probe audience', '[]', '[]', '[]', 1, 0, 1, '2026-01-01 00:00:00', 1)");
        $clientPk = (int) $pdo->lastInsertId();

        $this->get('/custom/smartauth/admin/smartauth_oauth_client_card.php?id=' . $clientPk . '&action=grant_api_audience');

        $this->assertStringNotContainsString('probe-audience-client', (string) self::constValue('SMARTAUTH_API_AUDIENCE'), 'A cross-site GET opened the first-party API to a client');
    }

    public function testGeoipDownloadWithoutCsrfTokenIsRefused(): void
    {
        $this->get('/custom/smartauth/admin/geoip.php?action=download');

        $this->assertNull(self::constValue('MAIN_MODULE_GEOIPMAXMIND'), 'A cross-site GET enabled GeoIP');
    }

    public function testOAuthClientCardCancelDoesNotRedirectOutside(): void
    {
        $response = $this->get('/custom/smartauth/admin/smartauth_oauth_client_card.php?action=create&cancel=1&backtopage=' . rawurlencode('https://evil.example/phish'));

        $this->assertStringNotContainsString('evil.example', (string) ($response['headers']['location'] ?? ''), 'backtopage redirects to another site');
    }

    public function testOAuthClientCardOfAnUnknownIdIsNotRendered(): void
    {
        $body = $this->get('/custom/smartauth/admin/smartauth_oauth_client_card.php?id=999999')['body'];

        $this->assertTrue(strpos($body, 'Access denied') !== false || strpos($body, 'Record not found') !== false, 'An unknown client id renders an empty card');
    }

    public function testOAuthClientCardUpdatesAClient(): void
    {
        $pdo = self::databaseHandle();
        $pdo->exec("INSERT INTO llx_smartauth_oauth_clients (ref, client_id, name, redirect_uris, allowed_scopes, allowed_grants,"
            . " is_confidential, require_pkce, access_token_lifetime, refresh_token_lifetime, status, datec, entity)"
            . " VALUES ('PROBE-UPD', 'probe-update-client', 'Before update', '[\"https://app.example/cb\"]', '[\"openid\"]',"
            . " '[\"authorization_code\"]', 1, 0, 3600, 2592000, 1, '2026-01-01 00:00:00', 1)");
        $clientPk = (int) $pdo->lastInsertId();
        $page = '/custom/smartauth/admin/smartauth_oauth_client_card.php?id=' . $clientPk;

        self::requestAs(self::adminLogin(), 'POST', $page, array(
            'token' => self::csrfToken(self::adminLogin(), $page . '&action=edit'),
            'action' => 'update',
            'id' => (string) $clientPk,
            'name' => 'After update',
            'redirect_uris' => "https://app.example/cb\nhttps://app.example/cb2",
            'allowed_scopes' => array('openid', 'email'),
            'access_token_lifetime' => '1800',
            'refresh_token_lifetime' => '86400',
        ));

        $row = $pdo->query("SELECT name, redirect_uris, allowed_scopes, access_token_lifetime FROM llx_smartauth_oauth_clients WHERE rowid = " . $clientPk)->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame('After update', $row['name']);
        $this->assertSame(array('https://app.example/cb', 'https://app.example/cb2'), array_values(json_decode($row['redirect_uris'], true)));
        $this->assertSame(array('openid', 'email'), json_decode($row['allowed_scopes'], true));
        $this->assertSame(1800, (int) $row['access_token_lifetime']);
    }

    /**
     * The internal Dolibarr client of entity 2 must not stop entity 1 from
     * creating its own.
     */
    public function testOAuthSetupLooksForTheDolibarrClientOfItsEntity(): void
    {
        $pdo = self::databaseHandle();
        $pdo->exec("DELETE FROM llx_smartauth_oauth_clients WHERE client_id = 'dolibarr-erp'");
        $pdo->exec("INSERT INTO llx_smartauth_oauth_clients (ref, client_id, name, redirect_uris, allowed_scopes, allowed_grants,"
            . " is_confidential, require_pkce, status, datec, entity)"
            . " VALUES ('DOLIBARR-INTERNAL', 'dolibarr-erp', 'Dolibarr ERP', '[]', '[]', '[]', 0, 1, 1, '2026-01-01 00:00:00', 2)");

        $pdo->exec("DELETE FROM llx_const WHERE name = 'SMARTAUTH_OAUTH_ENABLED'");
        $pdo->exec("INSERT INTO llx_const (name, entity, value, type, visible) VALUES ('SMARTAUTH_OAUTH_ENABLED', 1, '1', 'chaine', 0)");

        $body = $this->get('/custom/smartauth/admin/smartauth_oauth_setup.php')['body'];
        $pdo->exec("DELETE FROM llx_smartauth_oauth_clients WHERE client_id = 'dolibarr-erp'");
        $pdo->exec("DELETE FROM llx_const WHERE name = 'SMARTAUTH_OAUTH_ENABLED'");

        $this->assertStringContainsString('Create Dolibarr Client', $body, 'The client of entity 2 is taken for the one of entity 1');
    }

    public function testAboutPageShowsTheChangelog(): void
    {
        $changelog = (string) file_get_contents(self::config()->projectRoot() . '/ChangeLog.md');
        $this->assertSame(1, preg_match('/^## (.+)$/m', $changelog, $m), 'ChangeLog.md has a version heading');

        $body = $this->get('/custom/smartauth/admin/about.php')['body'];

        $this->assertStringContainsString('<h3>' . htmlspecialchars(trim($m[1]), ENT_COMPAT) . '</h3>', $body, 'The changelog is not shown');
    }

    public function testDashboardRefusesUserWithoutReadRight(): void
    {
        $response = self::requestAs(self::NORIGHT, 'GET', '/custom/smartauth/index.php');

        self::assertForbidden($response, 'The security dashboard must require smartauth->read');
        $this->assertStringNotContainsString('info-box-number', $response['body']);
    }

    public function testDashboardOpensForReader(): void
    {
        $response = self::requestAs(self::READER, 'GET', '/custom/smartauth/index.php');

        $this->assertSame(200, $response['statusCode']);
        $this->assertStringContainsString('info-box-number', $response['body']);
    }

    public function testDashboardDoesNotShowOtherEntity(): void
    {
        $response = $this->get('/custom/smartauth/index.php');

        $this->assertSame(200, $response['statusCode']);
        $this->assertStringContainsString('info-box-number', $response['body']);
        $this->assertFalse(
            strpos($response['body'], self::OTHER_ENTITY_EMAIL) !== false,
            'A token of entity 2 must not appear on the dashboard of entity 1'
        );
    }
}
