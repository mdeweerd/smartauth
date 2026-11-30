<?php

namespace SmartAuth\Tests\Http;

/**
 * Behaviour of the list pages of the module (tokens, API logs, push logs,
 * devices): column filters, sort order and mass actions, checked on the rows
 * actually rendered and on the database.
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
class ListPagesHttpTest extends SmartAuthSessionTestCase
{
    /** User holding smartauth->read only */
    private const READER = 'listpages_reader';

    private const MODULE_URL = '/custom/smartauth';

    private static int $readerId = 0;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        self::setUpSharedState(static function (): void {
            self::$readerId = self::createSessionUser(self::READER, self::smartauthRights(['read']));
        });
    }

    /**
     * rowids of the records rendered by a list page, in display order.
     *
     * @return int[]
     */
    private static function listedRowIds(string $body): array
    {
        preg_match_all('/<tr data-rowid="(\d+)"/', $body, $m);
        return array_map('intval', $m[1]);
    }

    /**
     * @return array{statusCode:int,headers:array<string,string>,headers_all:array<string,string[]>,body:string,json:mixed}
     */
    private function listPage(string $page, array $query): array
    {
        $query += ['limit' => '500'];
        $response = $this->get(self::MODULE_URL . '/' . $page . '?' . http_build_query($query));
        // A redirect or an empty body would make every absence assertion pass.
        $this->assertSame(200, $response['statusCode'], $page . ' did not render');
        $this->assertStringContainsString('searchFormList', $response['body'], $page . ' did not render its list form');
        return $response;
    }

    /**
     * POST on a list page in the session of $login (null = admin). The CSRF
     * token is read from the page first unless $token is given ('' = none).
     *
     * @return array{statusCode:int,headers:array<string,string>,headers_all:array<string,string[]>,body:string,json:mixed}
     */
    private static function postList(?string $login, string $page, array $fields, ?string $token = null): array
    {
        $login = $login ?? self::adminLogin();
        $path = self::MODULE_URL . '/' . $page;
        if ($token === null) {
            $token = self::csrfToken($login, $path);
        }
        if ($token !== '') {
            $fields['token'] = $token;
        }
        return self::requestAs($login, 'POST', $path, $fields);
    }

    private static function rowExists(string $table, int $rowid): bool
    {
        return (int) self::databaseHandle()->query('SELECT COUNT(*) FROM llx_' . $table . ' WHERE rowid = ' . $rowid)->fetchColumn() === 1;
    }

    private static function setColumn(string $table, int $rowid, string $column, $value): void
    {
        $pdo = self::databaseHandle();
        $pdo->exec('UPDATE llx_' . $table . ' SET ' . $column . ' = ' . $pdo->quote((string) $value) . ' WHERE rowid = ' . $rowid);
    }

    private static function seedPushLog(int $userId, string $title, int $success = 1): int
    {
        $pdo = self::databaseHandle();
        $pdo->exec("INSERT INTO llx_smartauth_push_logs (subject_type, fk_user, entity, notification_type, notification_title,"
            . " notification_body, http_status, success, date_creation)"
            . " VALUES ('user', " . $userId . ", 1, 'probe', " . $pdo->quote($title) . ", 'Probe body', "
            . ($success ? 201 : 410) . ", " . $success . ", '2026-01-01 00:00:00')");
        return (int) $pdo->lastInsertId();
    }

    // Tokens (auth_list.php)

    public function testTokenListFiltersOnIp(): void
    {
        $kept = self::seedToken(1, 1, '10.41.0.1');
        $filtered = self::seedToken(1, 1, '10.41.0.2');

        $ids = self::listedRowIds($this->listPage('auth_list.php', ['search_ip' => '10.41.0.1'])['body']);

        $this->assertContains($kept, $ids, 'The token matching the IP filter must be listed');
        $this->assertNotContains($filtered, $ids, 'The IP filter is ignored');
    }

    public function testTokenListFiltersOnStatus(): void
    {
        $active = self::seedToken(1, 1, '10.42.0.1');
        $revoked = self::seedToken(1, 1, '10.42.0.1');
        self::setColumn('smartauth_auth', $revoked, 'status', 9);

        $ids = self::listedRowIds($this->listPage('auth_list.php', ['search_ip' => '10.42.0.1', 'search_status' => '9'])['body']);

        $this->assertSame([$revoked], $ids, 'Only the disabled token must be listed with status=9');
    }

    /**
     * Every label of the status column is a choice of the filter: Draft
     * (value 0, which a filter easily mistakes for "no filter") and Disabled,
     * which covers both stored statuses shown so (9 canceled, 10 disabled).
     */
    public function testTokenListFiltersOnDraftAndOnBothDisabledStatuses(): void
    {
        $ip = '10.45.0.1';
        $active = self::seedToken(1, 1, $ip);
        $draft = self::seedToken(1, 1, $ip);
        self::setColumn('smartauth_auth', $draft, 'status', '0');
        $canceled = self::seedToken(1, 1, $ip);
        self::setColumn('smartauth_auth', $canceled, 'status', '9');
        $disabled = self::seedToken(1, 1, $ip);
        self::setColumn('smartauth_auth', $disabled, 'status', '10');

        $page = $this->listPage('auth_list.php', ['search_ip' => $ip]);
        $this->assertSame(1, preg_match('/<select[^>]*name="search_status".*?<\/select>/s', $page['body'], $select));
        foreach (['0', '1', '8', '9'] as $value) {
            $this->assertStringContainsString('<option value="' . $value . '"', $select[0], 'The status filter must offer the value ' . $value);
        }

        $draftPage = $this->listPage('auth_list.php', ['search_ip' => $ip, 'search_status' => '0']);
        $this->assertSame([$draft], self::listedRowIds($draftPage['body']), 'Draft must list only the draft token');
        $this->assertMatchesRegularExpression('/<option value="0" selected/', $draftPage['body'], 'Draft must stay selected after the search');

        $disabledIds = self::listedRowIds($this->listPage('auth_list.php', ['search_ip' => $ip, 'search_status' => '9'])['body']);
        sort($disabledIds);
        $this->assertSame([$canceled, $disabled], $disabledIds, 'Disabled must list the canceled and the disabled tokens');

        $this->assertNotContains($active, $disabledIds);
    }

    public function testTokenListFiltersOnExpired(): void
    {
        $active = self::seedToken(1, 1, '10.44.0.1');
        $expired = self::seedToken(1, 1, '10.44.0.1');
        self::setColumn('smartauth_auth', $expired, 'date_eol', '2020-01-01 00:00:00');

        $page = $this->listPage('auth_list.php', ['search_ip' => '10.44.0.1']);
        $this->assertMatchesRegularExpression('/<select[^>]*name="search_status".*?<option value="8"/s', $page['body'], 'The status filter must offer Expired');

        $expiredIds = self::listedRowIds($this->listPage('auth_list.php', ['search_ip' => '10.44.0.1', 'search_status' => '8'])['body']);
        $this->assertSame([$expired], $expiredIds, 'Only the token past its end of life must be listed as expired');

        $enabledIds = self::listedRowIds($this->listPage('auth_list.php', ['search_ip' => '10.44.0.1', 'search_status' => '1'])['body']);
        $this->assertSame([$active], $enabledIds, 'A token shown Expired must not be listed as enabled');
    }

    public function testTokenListFollowsTheRequestedSort(): void
    {
        $low = self::seedToken(1, 1, '10.43.0.1');
        $high = self::seedToken(1, 1, '10.43.0.9');

        $asc = self::listedRowIds($this->listPage('auth_list.php', ['search_ip' => '10.43.0', 'sortfield' => 't.ip', 'sortorder' => 'ASC'])['body']);
        $desc = self::listedRowIds($this->listPage('auth_list.php', ['search_ip' => '10.43.0', 'sortfield' => 't.ip', 'sortorder' => 'DESC'])['body']);

        $this->assertSame([$low, $high], $asc, 'Sorting tokens by IP ascending is ignored');
        $this->assertSame([$high, $low], $desc, 'Sorting tokens by IP descending is ignored');
    }

    public function testTokenListMassDisableRevokesTheWholeFamily(): void
    {
        $pdo = self::databaseHandle();
        $pdo->exec("INSERT INTO llx_smartauth_token_family (fk_user, created_at, last_refresh_at) VALUES (1, 1767225600, 1767225600)");
        $familyId = (int) $pdo->lastInsertId();
        $selected = self::seedToken(1);
        $sibling = self::seedToken(1);
        $unrelated = self::seedToken(1);
        self::setColumn('smartauth_auth', $selected, 'family_id', $familyId);
        self::setColumn('smartauth_auth', $sibling, 'family_id', $familyId);

        self::postList(null, 'auth_list.php', [
            'massaction' => 'disable',
            'confirmmassaction' => '1',
            'toselect' => [$selected],
        ]);

        $this->assertSame(9, self::tokenStatus($selected), 'The selected token must be disabled');
        $this->assertSame(9, self::tokenStatus($sibling), 'A token of the same family must be disabled too, or /refresh brings the session back');
        $this->assertSame(1, self::tokenStatus($unrelated), 'A token that was not selected must stay active');
        $this->assertSame(1, (int) $pdo->query('SELECT revoked FROM llx_smartauth_token_family WHERE rowid = ' . $familyId)->fetchColumn(), 'The family must be flagged revoked');
    }

    public function testTokenListMassDeleteRemovesTheSelectedTokensOnly(): void
    {
        $first = self::seedToken(1);
        $second = self::seedToken(1);
        $kept = self::seedToken(1);

        self::postList(null, 'auth_list.php', [
            'action' => 'delete',
            'confirm' => 'yes',
            'toselect' => [$first, $second],
        ]);

        $this->assertNull(self::tokenStatus($first), 'The first selected token must be deleted');
        $this->assertNull(self::tokenStatus($second), 'The second selected token must be deleted');
        $this->assertSame(1, self::tokenStatus($kept), 'A token that was not selected must not be deleted');
    }

    public function testTokenListMassDeleteWithoutCsrfTokenIsRefused(): void
    {
        $token = self::seedToken(1);

        $response = self::postList(null, 'auth_list.php', [
            'action' => 'delete',
            'confirm' => 'yes',
            'toselect' => [$token],
        ], '');

        $this->assertSame(403, $response['statusCode']);
        $this->assertStringContainsString('refused by CSRF protection', $response['body']);
        $this->assertSame(1, self::tokenStatus($token), 'A POST without CSRF token deleted a token');
    }

    public function testTokenListMassDisableWithForgedCsrfTokenIsIgnored(): void
    {
        $token = self::seedToken(1);

        self::postList(null, 'auth_list.php', [
            'massaction' => 'disable',
            'confirmmassaction' => '1',
            'toselect' => [$token],
        ], 'forgedtoken0123456789');

        $this->assertSame(1, self::tokenStatus($token), 'A POST with a forged CSRF token disabled a token');
    }

    public function testTokenListOffersDeleteToAdminOnly(): void
    {
        self::seedToken(self::$readerId);
        $reader = self::requestAs(self::READER, 'GET', self::MODULE_URL . '/auth_list.php');
        $admin = $this->listPage('auth_list.php', []);

        $this->assertSame(200, $reader['statusCode']);
        $this->assertStringContainsString('value="disable"', $reader['body'], 'A reader can disable their own tokens');
        $this->assertStringNotContainsString('value="predelete"', $reader['body'], 'Delete must not be offered to a reader');
        $this->assertStringContainsString('value="predelete"', $admin['body'], 'Delete must be offered to an admin');
    }

    // API logs (logs_list.php)

    public function testLogsListShowsTranslatedTitleAndColumns(): void
    {
        $body = $this->listPage('logs_list.php', [])['body'];

        $this->assertStringContainsString('SmartAuth API logs', $body, 'the list title is a raw string');
        foreach (['Method', 'HTTP status', 'Bytes sent', 'Requested URL', 'User agent', 'Device'] as $label) {
            $this->assertStringContainsString('>' . $label . '<', $body, 'column "' . $label . '" is not translated');
        }
        $this->assertStringNotContainsString('byes_sent', $body, 'a raw field name is shown as a column label');
    }

    public function testLogsListFiltersOnRequestedUrl(): void
    {
        $token = self::seedToken(1);
        $kept = self::seedLog($token, 1, '/probe-filter-keep');
        $filtered = self::seedLog($token, 1, '/probe-filter-other');

        $ids = self::listedRowIds($this->listPage('logs_list.php', ['search_url_requested' => 'probe-filter-keep'])['body']);

        $this->assertContains($kept, $ids, 'The log matching the URL filter must be listed');
        $this->assertNotContains($filtered, $ids, 'The URL filter is ignored');
    }

    public function testLogsListFiltersOnHttpStatus(): void
    {
        $token = self::seedToken(1);
        $notFound = self::seedLog($token, 1, '/probe-status-404');
        $ok = self::seedLog($token, 1, '/probe-status-200');
        self::setColumn('smartauth_logs', $notFound, 'http_status', 404);

        $body = $this->listPage('logs_list.php', ['search_http_status' => '404'])['body'];
        $ids = self::listedRowIds($body);

        $this->assertContains($notFound, $ids, 'The 404 log must be listed');
        $this->assertNotContains($ok, $ids, 'The HTTP status filter is ignored');
    }

    public function testLogsListMassDeleteRemovesTheSelectedLogsOnly(): void
    {
        $token = self::seedToken(1);
        $deleted = self::seedLog($token, 1, '/probe-delete-me');
        $kept = self::seedLog($token, 1, '/probe-keep-me');

        self::postList(null, 'logs_list.php', [
            'action' => 'delete',
            'confirm' => 'yes',
            'toselect' => [$deleted],
        ]);

        $this->assertFalse(self::rowExists('smartauth_logs', $deleted), 'The selected log must be deleted');
        $this->assertTrue(self::rowExists('smartauth_logs', $kept), 'A log that was not selected must not be deleted');
    }

    public function testLogsListMassDeleteWithoutCsrfTokenIsRefused(): void
    {
        $logId = self::seedLog(self::seedToken(1), 1, '/probe-csrf-keep');

        $response = self::postList(null, 'logs_list.php', [
            'action' => 'delete',
            'confirm' => 'yes',
            'toselect' => [$logId],
        ], '');

        $this->assertSame(403, $response['statusCode']);
        $this->assertTrue(self::rowExists('smartauth_logs', $logId), 'A POST without CSRF token purged a log');
    }

    // Push logs (push_logs_list.php)

    public function testPushLogsListFiltersOnTitle(): void
    {
        $kept = self::seedPushLog(1, 'Probe push filter keep');
        $filtered = self::seedPushLog(1, 'Probe push filter other');

        $ids = self::listedRowIds($this->listPage('push_logs_list.php', ['search_notification_title' => 'filter keep'])['body']);

        $this->assertContains($kept, $ids, 'The push log matching the title filter must be listed');
        $this->assertNotContains($filtered, $ids, 'The title filter is ignored');
    }

    public function testPushLogsListFiltersOnFailedDeliveries(): void
    {
        $accepted = self::seedPushLog(1, 'Probe push delivery', 1);
        $failed = self::seedPushLog(1, 'Probe push delivery', 0);

        $ids = self::listedRowIds($this->listPage('push_logs_list.php', [
            'search_notification_title' => 'Probe push delivery',
            'search_success' => '0',
        ])['body']);

        $this->assertSame([$failed], $ids, 'Filtering on success=0 must list the failed delivery only');
        $this->assertNotContains($accepted, $ids);
    }

    public function testPushLogsListFollowsTheRequestedSort(): void
    {
        $alpha = self::seedPushLog(1, 'Probe push sort A');
        $omega = self::seedPushLog(1, 'Probe push sort Z');

        $query = ['search_notification_title' => 'Probe push sort', 'sortfield' => 't.notification_title'];
        $asc = self::listedRowIds($this->listPage('push_logs_list.php', $query + ['sortorder' => 'ASC'])['body']);
        $desc = self::listedRowIds($this->listPage('push_logs_list.php', $query + ['sortorder' => 'DESC'])['body']);

        $this->assertSame([$alpha, $omega], $asc, 'Sorting push logs by title ascending is ignored');
        $this->assertSame([$omega, $alpha], $desc, 'Sorting push logs by title descending is ignored');
    }

    public function testPushLogsListMassDeleteRefusedToReader(): void
    {
        $logId = self::seedPushLog(self::$readerId, 'Probe push reader keep');

        self::postList(self::READER, 'push_logs_list.php', [
            'action' => 'delete',
            'confirm' => 'yes',
            'toselect' => [$logId],
        ]);

        $this->assertTrue(self::rowExists('smartauth_push_logs', $logId), 'A reader purged a push log');
    }

    public function testPushLogsListMassDeleteByAdmin(): void
    {
        $deleted = self::seedPushLog(1, 'Probe push admin delete');
        $kept = self::seedPushLog(1, 'Probe push admin keep');

        $page = $this->listPage('push_logs_list.php', []);
        self::postList(null, 'push_logs_list.php', [
            'action' => 'delete',
            'confirm' => 'yes',
            'toselect' => [$deleted],
        ]);

        $this->assertTrue(self::rowExists('smartauth_push_logs', $kept), 'A push log that was not selected was deleted');
        $this->assertStringContainsString('value="predelete"', $page['body'], 'Delete must be offered to an admin');
        $this->assertFalse(self::rowExists('smartauth_push_logs', $deleted), 'The selected push log must be deleted');
    }

    // Devices (smartauthdevices_list.php)

    public function testDevicesListFiltersOnLabel(): void
    {
        $kept = self::seedDevice(1, 1, 'Probe filter tablet');
        $filtered = self::seedDevice(1, 1, 'Probe filter phone');

        $ids = self::listedRowIds($this->listPage('smartauthdevices_list.php', ['search_label' => 'filter tablet'])['body']);

        $this->assertContains($kept, $ids, 'The device matching the label filter must be listed');
        $this->assertNotContains($filtered, $ids, 'The label filter is ignored');
    }

    public function testDevicesListFollowsTheRequestedSort(): void
    {
        $alpha = self::seedDevice(1, 1, 'Probe sort device A');
        $omega = self::seedDevice(1, 1, 'Probe sort device Z');

        $query = ['search_label' => 'Probe sort device', 'sortfield' => 't.label'];
        $asc = self::listedRowIds($this->listPage('smartauthdevices_list.php', $query + ['sortorder' => 'ASC'])['body']);
        $desc = self::listedRowIds($this->listPage('smartauthdevices_list.php', $query + ['sortorder' => 'DESC'])['body']);

        $this->assertSame([$alpha, $omega], $asc, 'Sorting devices by label ascending is ignored');
        $this->assertSame([$omega, $alpha], $desc, 'Sorting devices by label descending is ignored');
    }

    public function testDevicesListMassDeleteRemovesTheSelectedDevicesOnly(): void
    {
        $deleted = self::seedDevice(1, 1, 'Probe device to delete');
        $kept = self::seedDevice(1, 1, 'Probe device to keep');

        self::postList(null, 'smartauthdevices_list.php', [
            'action' => 'delete',
            'confirm' => 'yes',
            'toselect' => [$deleted],
        ]);

        $this->assertFalse(self::rowExists('smartauth_devices', $deleted), 'The selected device must be deleted');
        $this->assertTrue(self::rowExists('smartauth_devices', $kept), 'A device that was not selected must not be deleted');
    }

    /**
     * The page states that deleting a device takes its tokens with it.
     */
    public function testDevicesListMassDeleteEndsTheSessionsOfTheDevice(): void
    {
        $token = self::seedToken(1);
        $deviceId = (int) self::databaseHandle()->query('SELECT fk_device_id FROM llx_smartauth_auth WHERE rowid = ' . $token)->fetchColumn();

        self::postList(null, 'smartauthdevices_list.php', [
            'action' => 'delete',
            'confirm' => 'yes',
            'toselect' => [$deviceId],
        ]);

        $this->assertFalse(self::rowExists('smartauth_devices', $deviceId), 'The selected device must be deleted');
        $this->assertNotSame(1, self::tokenStatus($token), 'The token of a deleted device is still active');
    }

    public function testDevicesListMassDeleteRefusedToReader(): void
    {
        $own = self::seedDevice(self::$readerId, 1, 'Probe reader own device');

        self::postList(self::READER, 'smartauthdevices_list.php', [
            'action' => 'delete',
            'confirm' => 'yes',
            'toselect' => [$own],
        ]);

        $this->assertTrue(self::rowExists('smartauth_devices', $own), 'Deleting devices is reserved to admins');
    }

    public function testDevicesListMassDeleteWithoutCsrfTokenIsRefused(): void
    {
        $device = self::seedDevice(1, 1, 'Probe device csrf');

        $response = self::postList(null, 'smartauthdevices_list.php', [
            'action' => 'delete',
            'confirm' => 'yes',
            'toselect' => [$device],
        ], '');

        $this->assertSame(403, $response['statusCode']);
        $this->assertTrue(self::rowExists('smartauth_devices', $device), 'A POST without CSRF token deleted a device');
    }
}
