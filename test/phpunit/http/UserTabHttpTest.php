<?php

namespace SmartAuth\Tests\Http;

/**
 * Functional tests of the SmartAuth tab of the Dolibarr user card, loaded over
 * HTTP with a real Dolibarr session. The tab has one sub-tab per list:
 * devices (user_tab.php), tokens (auth_list.php?userid=) and API connections
 * (logs_list.php?userid=).
 *
 * What is locked here is the scope of the tab: it shows the SmartAuth data OF
 * THE DISPLAYED USER. The page used to filter on the browsing user instead,
 * and skipped the filter entirely for an admin -- so an admin opening anybody's
 * card was served every token and every log of the whole instance, while the
 * revoke buttons on those very rows refused to act on them (ownership in
 * SmartAuthUserTokenAdmin is scoped to the displayed user).
 *
 * Most tests run as the admin precisely because that was the broken path.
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
class UserTabHttpTest extends SmartAuthSessionTestCase
{
    /** Admin is rowid 1 in the shipped database. */
    private const ADMIN_ID = 1;

    /** Reads the other user cards and their SmartAuth lists, may not edit the cards. */
    private const VIEWER = 'usertab_viewer';

    /** No right on the users: their own card only. */
    private const NOREAD = 'usertab_noread';

    /** Reads the other user cards, without the right to read SmartAuth. */
    private const CARD_READER = 'usertab_cardreader';

    /** Owner of the logical devices of the device tests, may edit their own card. */
    private const OWNER = 'usertab_owner';

    /** @var int Second user created for the isolation tests */
    private static int $otherUserId = 0;

    /** @var int */
    private static int $ownerId = 0;

    /** @var int Token owned by the admin */
    private static int $adminTokenId = 0;

    /** @var int Token owned by the second user */
    private static int $otherTokenId = 0;

    /** Marker IPs, so a row can be spotted in the rendered HTML. */
    private const ADMIN_IP = '10.11.11.11';
    private const OTHER_IP = '10.22.22.22';

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        self::setUpSharedState(static function (): void {
            self::seedTwoUsersWithTokensAndLogs();
            self::createSessionUser(self::VIEWER, array_merge(array(self::rightIdOf('user', 'user', 'lire')), self::smartauthRights(['read'])));
            self::createSessionUser(self::NOREAD);
            self::createSessionUser(self::CARD_READER, array(self::rightIdOf('user', 'user', 'lire')));
            self::$ownerId = self::createSessionUser(self::OWNER, array(self::rightIdOf('user', 'self', 'creer')));
        });
    }

    /**
     * One extra user, then one device + one token + one log line for each of
     * the two users, all in the current entity.
     */
    private static function seedTwoUsersWithTokensAndLogs(): void
    {
        $pdo = self::databaseHandle();

        $pdo->exec("INSERT INTO llx_user (entity, login, lastname, firstname, statut, datec, admin)"
            . " VALUES (1, 'usertab_other', 'Other', 'User', 1, '2026-01-01 00:00:00', 0)");
        self::$otherUserId = (int) $pdo->lastInsertId();

        self::$adminTokenId = self::seedTokenFor($pdo, self::ADMIN_ID, self::ADMIN_IP, 'DeviceOfAdmin');
        self::$otherTokenId = self::seedTokenFor($pdo, self::$otherUserId, self::OTHER_IP, 'DeviceOfOther');
    }

    /**
     * @return int rowid of the created token
     */
    private static function seedTokenFor(\PDO $pdo, int $userId, string $ip, string $deviceLabel): int
    {
        $pdo->exec("INSERT INTO llx_smartauth_devices (entity, label, uuid, fk_user_creat, date_creation, status)"
            . " VALUES (1, " . $pdo->quote($deviceLabel) . ", " . $pdo->quote('uuid-' . $userId)
            . ", " . $userId . ", '2026-01-01 00:00:00', 1)");
        $deviceId = (int) $pdo->lastInsertId();

        $pdo->exec("INSERT INTO llx_smartauth_auth"
            . " (appuid, salt, date_creation, date_lastused, date_eol, fk_user_creat, fk_authid,"
            . "  auth_element, token_type, ip, fk_device_id, status, entity)"
            . " VALUES (" . self::MODULE_NUMERO . ", 'salt', '2026-01-01 00:00:00', '2026-01-01 00:00:00',"
            . " '2027-01-01 00:00:00', " . $userId . ", " . $userId . ", 'user', 'access',"
            . " " . $pdo->quote($ip) . ", " . $deviceId . ", 1, 1)");
        $tokenId = (int) $pdo->lastInsertId();

        $pdo->exec("INSERT INTO llx_smartauth_logs"
            . " (appuid, fk_key, entity, dol_element, ip, method, http_status, bytes_sent,"
            . "  content_type, url_requested, fk_device_id)"
            . " VALUES (" . self::MODULE_NUMERO . ", " . $tokenId . ", 1, 'user', " . $pdo->quote($ip) . ","
            . " 'GET', 200, 10, 'json', " . $pdo->quote('/probe-user-' . $userId) . ", " . $deviceId . ")");

        return $tokenId;
    }

    /**
     * Insert an active logical device of $userId.
     *
     * @return int rowid of the logical device
     */
    private static function seedUserDevice(int $userId, string $label): int
    {
        $pdo = self::databaseHandle();
        $pdo->exec("INSERT INTO llx_smartauth_user_devices (fk_user, label, icon, date_creation, date_lastseen, status, entity)"
            . " VALUES (" . $userId . ", " . $pdo->quote($label) . ", 'phone', '2026-01-01 00:00:00', '2026-01-02 00:00:00', 1, 1)");
        return (int) $pdo->lastInsertId();
    }

    /**
     * Status of a logical device, null when the row does not exist.
     */
    private static function userDeviceStatus(int $userDeviceId): ?int
    {
        $value = self::databaseHandle()->query("SELECT status FROM llx_smartauth_user_devices WHERE rowid = " . $userDeviceId)->fetchColumn();
        return $value === false ? null : (int) $value;
    }

    private static function userDeviceLabel(int $userDeviceId): string
    {
        return (string) self::databaseHandle()->query("SELECT label FROM llx_smartauth_user_devices WHERE rowid = " . $userDeviceId)->fetchColumn();
    }

    private static function deviceLabelOfToken(int $tokenId): string
    {
        return (string) self::databaseHandle()->query("SELECT d.label FROM llx_smartauth_devices as d"
            . " INNER JOIN llx_smartauth_auth as a ON a.fk_device_id = d.rowid WHERE a.rowid = " . $tokenId)->fetchColumn();
    }

    /**
     * The fields of the searchFormList form of a page, as the browser posts
     * them: every input and select it carries (an empty select posts its
     * first option, -1), checkboxes and buttons left to the test.
     *
     * @return array{0:string,1:array<string,string>} Action URL and fields
     */
    private static function listFormOf(string $login, string $path): array
    {
        $body = self::requestAs($login, 'GET', $path)['body'];
        $dom = new \DOMDocument();
        @$dom->loadHTML($body);
        $form = $dom->getElementById('searchFormList');
        self::assertNotNull($form, 'The list form must be rendered on ' . $path);

        $fields = array();
        foreach ($form->getElementsByTagName('input') as $input) {
            $type = strtolower($input->getAttribute('type'));
            if ($input->getAttribute('name') !== '' && !in_array($type, array('checkbox', 'submit', 'image', 'button'), true)) {
                $fields[$input->getAttribute('name')] = $input->getAttribute('value');
            }
        }
        foreach ($form->getElementsByTagName('select') as $select) {
            $value = '';
            foreach ($select->getElementsByTagName('option') as $position => $option) {
                if ($position === 0 || $option->hasAttribute('selected')) {
                    $value = $option->getAttribute('value');
                }
            }
            $fields[$select->getAttribute('name')] = $value;
        }
        return array($form->getAttribute('action'), $fields);
    }

    /**
     * Mass actions offered by a list page.
     *
     * @return string[]
     */
    private static function massActionsOf(string $login, string $path): array
    {
        $dom = new \DOMDocument();
        @$dom->loadHTML(self::requestAs($login, 'GET', $path)['body']);
        $actions = array();
        foreach ($dom->getElementsByTagName('select') as $select) {
            if ($select->getAttribute('name') === 'massaction') {
                foreach ($select->getElementsByTagName('option') as $option) {
                    $actions[] = $option->getAttribute('value');
                }
            }
        }
        return $actions;
    }

    private static function tokensOf(int $userId): string
    {
        return '/custom/smartauth/auth_list.php?userid=' . $userId;
    }

    private static function logsOf(int $userId): string
    {
        return '/custom/smartauth/logs_list.php?userid=' . $userId;
    }

    private function logUrlOf(int $userId): string
    {
        return '/probe-user-' . $userId;
    }

    /**
     * Every sub-tab must render: a Dolibarr technical error would make every
     * "absence" assertion below pass for the wrong reason.
     */
    public function testSubTabsRenderWithoutDatabaseError(): void
    {
        foreach (array(self::tokensOf(self::ADMIN_ID), self::logsOf(self::ADMIN_ID)) as $path) {
            $response = $this->get($path);

            $this->assertSame(200, $response['statusCode'], $path);
            $this->assertStringNotContainsString('technical error', $response['body'], $path . ' must render; a failing list query would void the isolation assertions');
            $this->assertStringContainsString('data-rowid', $response['body'], $path . ' must have rows');
        }

        $devices = self::requestAs(self::OWNER, 'GET', '/custom/smartauth/user_tab.php?id=' . self::$ownerId);
        $this->assertSame(200, $devices['statusCode']);
        $this->assertStringNotContainsString('technical error', $devices['body']);
    }

    /**
     * The SmartAuth tab of the card opens on its devices, and links its three
     * lists, each one for the displayed user.
     */
    public function testTabLinksOneSubTabPerList(): void
    {
        $body = $this->get('/custom/smartauth/user_tab.php?id=' . self::$otherUserId)['body'];

        $this->assertStringContainsString('user_tab.php?id=' . self::$otherUserId . '"', $body);
        $this->assertStringContainsString('auth_list.php?userid=' . self::$otherUserId . '"', $body);
        $this->assertStringContainsString('logs_list.php?userid=' . self::$otherUserId . '"', $body);
    }

    /**
     * Sorting a sub-tab keeps it on the displayed user.
     */
    public function testSortLinksOfTheTokensSubTabKeepTheDisplayedUser(): void
    {
        $body = $this->get(self::tokensOf(self::$otherUserId))['body'];

        $this->assertMatchesRegularExpression('#href="[^"]*sortfield=t\.ip[^"]*userid=' . self::$otherUserId . '[&"]#', $body);
    }

    /**
     * Own card: the admin's own token, and only it.
     */
    public function testOwnCardShowsOnlyOwnTokens(): void
    {
        $body = $this->get(self::tokensOf(self::ADMIN_ID))['body'];

        $this->assertStringContainsString(self::ADMIN_IP, $body, "The displayed user's own token must be listed");
        $this->assertStringNotContainsString(self::OTHER_IP, $body, 'Another user token leaked into the card');
    }

    /**
     * The regression that motivated the fix: an admin browsing somebody else's
     * card must see that user's tokens, not the whole instance's.
     */
    public function testOtherUserCardShowsOnlyThatUserTokens(): void
    {
        $body = $this->get(self::tokensOf(self::$otherUserId))['body'];

        $this->assertStringContainsString(self::OTHER_IP, $body, "The displayed user's token must be listed");
        $this->assertStringNotContainsString(self::ADMIN_IP, $body, "The browsing admin's own token must not appear on somebody else's card");
    }

    /**
     * Same scoping on the API connections.
     */
    public function testLogListIsScopedToDisplayedUser(): void
    {
        $ownCard = $this->get(self::logsOf(self::ADMIN_ID))['body'];
        $this->assertStringContainsString($this->logUrlOf(self::ADMIN_ID), $ownCard);
        $this->assertStringNotContainsString($this->logUrlOf(self::$otherUserId), $ownCard);

        $otherCard = $this->get(self::logsOf(self::$otherUserId))['body'];
        $this->assertStringContainsString($this->logUrlOf(self::$otherUserId), $otherCard);
        $this->assertStringNotContainsString($this->logUrlOf(self::ADMIN_ID), $otherCard);
    }

    /**
     * The history of a token is the list of the API connections made with it.
     */
    public function testHistoryOfATokenListsItsConnections(): void
    {
        $tokens = $this->get(self::tokensOf(self::ADMIN_ID))['body'];
        $this->assertStringContainsString('logs_list.php?search_fk_key=' . self::$adminTokenId . '&userid=' . self::ADMIN_ID . '"', $tokens, 'Each token row links its history');

        $body = $this->get(self::logsOf(self::ADMIN_ID) . '&search_fk_key=' . self::$adminTokenId)['body'];
        $this->assertStringContainsString($this->logUrlOf(self::ADMIN_ID), $body);
    }

    /**
     * The card of a user never shows the history of another user's token,
     * even to an admin asking for it.
     */
    public function testHistoryOfAForeignTokenIsEmpty(): void
    {
        $body = $this->get(self::logsOf(self::ADMIN_ID) . '&search_fk_key=' . self::$otherTokenId)['body'];

        $this->assertStringNotContainsString($this->logUrlOf(self::$otherUserId), $body);
    }

    /**
     * Submit the token mass action the way the browser does, from the form
     * of the tokens sub-tab.
     *
     * @group SMA-005
     */
    public function testTokenMassDisableFromTheRenderedForm(): void
    {
        $tokenId = self::seedToken(self::ADMIN_ID);
        list($url, $fields) = self::listFormOf(self::adminLogin(), self::tokensOf(self::ADMIN_ID));
        $fields['massaction'] = 'disable';
        $fields['confirmmassaction'] = 'Confirm';
        $fields['toselect'] = array($tokenId);

        self::requestAs(self::adminLogin(), 'POST', $url, $fields);

        $this->assertSame(9, self::tokenStatus($tokenId), 'The mass action of the tokens sub-tab must disable the selected token');
    }

    /**
     * A token of another user posted from a card is not acted on: the
     * selection is scoped to the displayed user.
     *
     * @group SMA-005
     */
    public function testTokenMassDisableIgnoresATokenOfAnotherUser(): void
    {
        $foreignTokenId = self::seedToken(self::$otherUserId);
        list($url, $fields) = self::listFormOf(self::adminLogin(), self::tokensOf(self::ADMIN_ID));
        $fields['massaction'] = 'disable';
        $fields['confirmmassaction'] = 'Confirm';
        $fields['toselect'] = array($foreignTokenId);

        self::requestAs(self::adminLogin(), 'POST', $url, $fields);

        $this->assertSame(1, self::tokenStatus($foreignTokenId), 'A token of another user was disabled from the admin card');
    }

    /**
     * Reading the cards of the other users is not editing them: the tokens
     * are listed, but cannot be disabled.
     */
    public function testViewerSeesButCannotDisableTheTokensOfAnotherCard(): void
    {
        $tokenId = self::seedToken(self::ADMIN_ID);
        $body = self::requestAs(self::VIEWER, 'GET', self::tokensOf(self::ADMIN_ID))['body'];
        $this->assertStringContainsString(self::ADMIN_IP, $body, 'The viewer reads the tokens of the card');
        $this->assertStringNotContainsString('value="disable"', $body, 'The viewer is offered the disable mass action');

        list($url, $fields) = self::listFormOf(self::VIEWER, self::tokensOf(self::ADMIN_ID));
        $fields['massaction'] = 'disable';
        $fields['confirmmassaction'] = 'Confirm';
        $fields['toselect'] = array($tokenId);
        self::requestAs(self::VIEWER, 'POST', $url, $fields);

        $this->assertSame(1, self::tokenStatus($tokenId), 'The viewer disabled a token of another user');
    }

    /**
     * Without the right to read the other users, their SmartAuth sub-tabs are
     * closed, as their card is; one's own card stays open.
     */
    public function testSubTabsOfAnotherCardNeedTheRightToReadUsers(): void
    {
        foreach (array('/custom/smartauth/user_tab.php?id=' . self::ADMIN_ID, self::tokensOf(self::ADMIN_ID), self::logsOf(self::ADMIN_ID)) as $path) {
            $body = self::requestAs(self::NOREAD, 'GET', $path)['body'];
            $this->assertStringContainsString('Access denied', $body, $path . ' is open to a user who may not read the other users');
            $this->assertStringNotContainsString(self::ADMIN_IP, $body);
        }

        $ownId = (int) self::databaseHandle()->query("SELECT rowid FROM llx_user WHERE login = '" . self::NOREAD . "'")->fetchColumn();
        $this->assertStringNotContainsString('Access denied', self::requestAs(self::NOREAD, 'GET', self::tokensOf($ownId))['body'], 'A user must read the tokens of their own card');
    }

    /**
     * The lists of the SmartAuth tab show the sessions of a user (IP addresses,
     * browsers, dates): reading the other users is not enough to see theirs,
     * the right to read SmartAuth is needed too. One's own lists stay open.
     *
     * @return void
     */
    public function testSubTabsOfAnotherCardNeedTheRightToReadSmartAuth(): void
    {
        foreach (array('/custom/smartauth/user_tab.php?id=' . self::ADMIN_ID, self::tokensOf(self::ADMIN_ID), self::logsOf(self::ADMIN_ID)) as $path) {
            $body = self::requestAs(self::CARD_READER, 'GET', $path)['body'];
            $this->assertStringContainsString('Access denied', $body, $path . ' is open to a reader of the users without the right to read SmartAuth');
            $this->assertStringNotContainsString(self::ADMIN_IP, $body);
        }

        $ownId = (int) self::databaseHandle()->query("SELECT rowid FROM llx_user WHERE login = '" . self::CARD_READER . "'")->fetchColumn();
        foreach (array('/custom/smartauth/user_tab.php?id=' . $ownId, self::tokensOf($ownId), self::logsOf($ownId)) as $path) {
            $this->assertStringNotContainsString('Access denied', self::requestAs(self::CARD_READER, 'GET', $path)['body'], $path . ': a user must read the lists of their own card');
        }
    }

    /**
     * An admin deletes tokens and API connections from the sub-tabs of a card,
     * as from the lists of the menu, even without the right to delete users:
     * restrictedArea(), which checks the access to the card, reads an action
     * named "delete" as the deletion of the user of the card.
     *
     * @group SMA-005
     */
    public function testAdminDeletesTokensAndLogsFromTheCard(): void
    {
        self::createSessionUser('usertab_admin', self::smartauthRights(['read']), true);
        $tokenId = self::seedToken(self::$otherUserId);
        $logId = self::seedLog($tokenId, 1, '/probe-delete-from-card');

        // The log first: once its token is gone, the line belongs to nobody's card.
        $paths = array(self::logsOf(self::$otherUserId) => array($logId, 'deletelogs'), self::tokensOf(self::$otherUserId) => array($tokenId, 'deletetokens'));
        foreach ($paths as $path => list($rowId, $deleteAction)) {
            list($url, $fields) = self::listFormOf('usertab_admin', $path);
            $this->assertStringContainsString('userid=' . self::$otherUserId, $url, 'The list form must keep the user of the card in its URL');
            $fields['toselect'] = array($rowId);
            $fields['massaction'] = 'predelete';
            $fields['confirmmassaction'] = 'Confirm';
            $confirmation = self::requestAs('usertab_admin', 'POST', $url, $fields)['body'];
            $this->assertStringContainsString('name="action" value="' . $deleteAction . '"', $confirmation, $path . ' must ask a confirmation');

            unset($fields['massaction'], $fields['confirmmassaction']);
            $fields['action'] = $deleteAction;
            $fields['confirm'] = 'yes';
            $response = self::requestAs('usertab_admin', 'POST', $url, $fields);

            $this->assertStringNotContainsString('Access denied', $response['body'], $path);
        }

        $this->assertNull(self::tokenStatus($tokenId), 'The token must be deleted from the card');
        $this->assertFalse(self::databaseHandle()->query("SELECT rowid FROM llx_smartauth_logs WHERE rowid = " . $logId)->fetchColumn(), 'The log line must be deleted from the card');
    }

    /**
     * A token of a thirdparty account bearing the number of the user is not
     * a token of the user: a forged selection does not reach it.
     */
    public function testTokenMassDisableIgnoresATokenOfAnotherKindOfAccount(): void
    {
        $pdo = self::databaseHandle();
        $pdo->exec("INSERT INTO llx_smartauth_auth"
            . " (appuid, salt, date_creation, date_lastused, date_eol, fk_user_creat, fk_authid,"
            . "  auth_element, token_type, ip, fk_device_id, status, entity)"
            . " VALUES (" . self::MODULE_NUMERO . ", 'salt', '2026-01-01 00:00:00', '2026-01-01 00:00:00',"
            . " '2099-01-01 00:00:00', 1, " . self::$otherUserId . ", 'societe_account', 'access', '10.5.5.5', 0, 1, 1)");
        $accountTokenId = (int) $pdo->lastInsertId();
        list($url, $fields) = self::listFormOf(self::adminLogin(), self::tokensOf(self::$otherUserId));
        $fields['massaction'] = 'disable';
        $fields['confirmmassaction'] = 'Confirm';
        $fields['toselect'] = array($accountTokenId);

        self::requestAs(self::adminLogin(), 'POST', $url, $fields);

        $this->assertSame(1, self::tokenStatus($accountTokenId), 'A token of a thirdparty account was disabled from a user card');
    }

    /**
     * The filters of a card do not list the devices or users of everybody:
     * the device is searched in a text field.
     */
    public function testFiltersOfACardDoNotListTheDevicesOfTheOtherUsers(): void
    {
        foreach (array(self::tokensOf(self::ADMIN_ID), self::logsOf(self::ADMIN_ID)) as $path) {
            $body = self::requestAs(self::VIEWER, 'GET', $path)['body'];
            $this->assertStringNotContainsString('DeviceOfOther', $body, $path . ' lists the device of another user');
        }

        $found = $this->get(self::tokensOf(self::ADMIN_ID) . '&search_fk_device_id=OfAdmin')['body'];
        $notFound = $this->get(self::tokensOf(self::ADMIN_ID) . '&search_fk_device_id=nosuchdevice')['body'];
        $this->assertStringContainsString(self::ADMIN_IP, $found, 'The device is searched by its label');
        $this->assertStringNotContainsString(self::ADMIN_IP, $notFound);
    }

    /**
     * The device of a token links its card only for who may open it.
     */
    public function testDeviceLinksOnlyForWhoMayOpenItsCard(): void
    {
        $this->assertStringContainsString('smartauthdevices_card.php', $this->get(self::tokensOf(self::ADMIN_ID))['body'], 'The admin opens the device card');
        $this->assertStringNotContainsString('smartauthdevices_card.php', self::requestAs(self::VIEWER, 'GET', self::tokensOf(self::ADMIN_ID))['body'], 'A link to a device card the viewer may not open');
    }

    /**
     * The label of a device is written by the mobile client: a quote in it
     * must not leave the value of the rename field.
     */
    public function testRenameDialogsEscapeTheLabel(): void
    {
        $injected = 'x" autofocus onfocus="alert(1)';
        $tokenId = self::seedToken(self::$otherUserId);
        $pdo = self::databaseHandle();
        $pdo->exec("UPDATE llx_smartauth_devices SET label = " . $pdo->quote($injected)
            . " WHERE rowid = (SELECT fk_device_id FROM llx_smartauth_auth WHERE rowid = " . $tokenId . ")");
        $deviceId = self::seedUserDevice(self::$ownerId, $injected);

        $tokenDialog = $this->get(self::tokensOf(self::$otherUserId) . '&action=editdevicelabel&token_id=' . $tokenId)['body'];
        $deviceDialog = self::requestAs(self::OWNER, 'GET', '/custom/smartauth/user_tab.php?id=' . self::$ownerId . '&action=editlabel&user_device_id=' . $deviceId)['body'];

        foreach (array('tokens' => $tokenDialog, 'devices' => $deviceDialog) as $list => $body) {
            $this->assertStringContainsString('confirm_rename', $body, 'The rename dialog of the ' . $list . ' must open');
            $this->assertStringNotContainsString('value="x" autofocus', $body, 'The label leaves the value of the rename field of the ' . $list);
        }
    }

    /**
     * Whoever may edit the card deletes its tokens, as the SmartAuth tab of
     * the card always allowed: here a user with the right to edit their own
     * card, on that card.
     *
     * @group SMA-005
     */
    public function testUserDeletesTheTokensOfTheirOwnCard(): void
    {
        $selfEditorId = self::createSessionUser('usertab_selfeditor', array(self::rightIdOf('user', 'self', 'creer')));
        $tokenId = self::seedToken($selfEditorId);
        list($url, $fields) = self::listFormOf('usertab_selfeditor', self::tokensOf($selfEditorId));
        $fields['toselect'] = array($tokenId);
        $fields['action'] = 'deletetokens';
        $fields['confirm'] = 'yes';

        self::requestAs('usertab_selfeditor', 'POST', $url, $fields);

        $this->assertNull(self::tokenStatus($tokenId), 'The token must be deleted from the card');
    }

    /**
     * Reading the card of another user is not deleting its tokens.
     */
    public function testViewerCannotDeleteTheTokensOfAnotherCard(): void
    {
        $tokenId = self::seedToken(self::ADMIN_ID);
        list($url, $fields) = self::listFormOf(self::VIEWER, self::tokensOf(self::ADMIN_ID));
        $this->assertArrayNotHasKey('predelete', array_flip(self::massActionsOf(self::VIEWER, self::tokensOf(self::ADMIN_ID))), 'The viewer is offered the deletion');
        $fields['toselect'] = array($tokenId);
        $fields['action'] = 'deletetokens';
        $fields['confirm'] = 'yes';

        self::requestAs(self::VIEWER, 'POST', $url, $fields);

        $this->assertSame(1, self::tokenStatus($tokenId), 'The viewer deleted a token of another user');
    }

    public function testRenameWritesTheDeviceLabelOfTheToken(): void
    {
        $tokenId = self::seedToken(self::ADMIN_ID);
        $csrf = self::csrfToken(self::adminLogin(), self::tokensOf(self::ADMIN_ID));

        $this->get(self::tokensOf(self::ADMIN_ID) . '&action=confirm_renamedevice&confirm=yes&token_id=' . $tokenId
            . '&device_label=' . rawurlencode('Renamed laptop') . '&token=' . $csrf);

        $this->assertSame('Renamed laptop', self::deviceLabelOfToken($tokenId), 'Renaming from the token list must rename its device');
    }

    /**
     * The rename dialog of a card renames the devices of that user only.
     */
    public function testRenameOfATokenOfAnotherUserIsRefused(): void
    {
        $foreignTokenId = self::seedToken(self::$otherUserId);
        $csrf = self::csrfToken(self::adminLogin(), self::tokensOf(self::ADMIN_ID));

        $this->get(self::tokensOf(self::ADMIN_ID) . '&action=confirm_renamedevice&confirm=yes&token_id=' . $foreignTokenId
            . '&device_label=' . rawurlencode('Hijacked') . '&token=' . $csrf);

        $this->assertSame('Seeded device', self::deviceLabelOfToken($foreignTokenId));
    }

    public function testRenameWithoutCsrfTokenIsRefused(): void
    {
        $tokenId = self::seedToken(self::ADMIN_ID);

        $this->get(self::tokensOf(self::ADMIN_ID) . '&action=confirm_renamedevice&confirm=yes&token_id=' . $tokenId
            . '&device_label=' . rawurlencode('Cross site'));

        $this->assertSame('Seeded device', self::deviceLabelOfToken($tokenId), 'A cross-site GET must not rename a device');
    }

    /**
     * The device label is written by the mobile client: what comes out of it
     * must be escaped like any other value.
     */
    public function testDeviceInformationIsEscaped(): void
    {
        $tokenId = self::seedToken(self::ADMIN_ID);
        self::databaseHandle()->exec("UPDATE llx_smartauth_devices SET label = 'Q<b>XSSPROBE</b>'"
            . " WHERE rowid = (SELECT fk_device_id FROM llx_smartauth_auth WHERE rowid = " . $tokenId . ")");

        $body = $this->get(self::tokensOf(self::ADMIN_ID) . '&limit=500')['body'];

        $this->assertStringContainsString('XSSPROBE', $body, 'The device must be listed');
        $this->assertStringNotContainsString('<b>XSSPROBE</b>', $body, 'A device label reaches the page unescaped');
    }

    /**
     * Revoke the selected devices from the mass action of the devices list.
     *
     * @group SMA-005
     */
    public function testDeviceMassRevokeFromTheRenderedForm(): void
    {
        $deviceId = self::seedUserDevice(self::$ownerId, 'Revoke me');
        list($url, $fields) = self::listFormOf(self::OWNER, '/custom/smartauth/user_tab.php?id=' . self::$ownerId);
        $fields['massaction'] = 'revoke';
        $fields['confirmmassaction'] = 'Confirm';
        $fields['toselect'] = array($deviceId);

        self::requestAs(self::OWNER, 'POST', $url, $fields);

        $this->assertSame(9, self::userDeviceStatus($deviceId), 'The selected device must be revoked');
    }

    /**
     * Delete the selected devices once the deletion is confirmed.
     *
     * @group SMA-005
     */
    public function testDeviceDeleteAfterConfirmation(): void
    {
        $deviceId = self::seedUserDevice(self::$ownerId, 'Delete me');
        list($url, $fields) = self::listFormOf(self::OWNER, '/custom/smartauth/user_tab.php?id=' . self::$ownerId);
        $fields['massaction'] = 'predelete';
        $fields['confirmmassaction'] = 'Confirm';
        $fields['toselect'] = array($deviceId);

        $confirmation = self::requestAs(self::OWNER, 'POST', $url, $fields)['body'];
        $this->assertStringContainsString('name="action" value="deletedevices"', $confirmation, 'The deletion must be confirmed first');
        $this->assertNotNull(self::userDeviceStatus($deviceId), 'Deleted before the confirmation');

        unset($fields['massaction'], $fields['confirmmassaction']);
        $fields['action'] = 'deletedevices';
        $fields['confirm'] = 'yes';
        self::requestAs(self::OWNER, 'POST', $url, $fields);

        $this->assertNull(self::userDeviceStatus($deviceId), 'The confirmed deletion must remove the device');
    }

    public function testDeviceRenameFromTheDialog(): void
    {
        $deviceId = self::seedUserDevice(self::$ownerId, 'Old name');
        $path = '/custom/smartauth/user_tab.php?id=' . self::$ownerId;
        $dialog = self::requestAs(self::OWNER, 'GET', $path . '&action=editlabel&user_device_id=' . $deviceId)['body'];
        $this->assertStringContainsString('confirm_rename', $dialog, 'The pencil of the row opens the rename dialog');
        $csrf = self::csrfToken(self::OWNER, $path);

        self::requestAs(self::OWNER, 'GET', $path . '&user_device_id=' . $deviceId . '&action=confirm_rename&confirm=yes&new_label=' . rawurlencode('New name') . '&token=' . $csrf);

        $this->assertSame('New name', self::userDeviceLabel($deviceId));
    }

    /**
     * The pencil of a token renames the phone of its application, which copies
     * the name on all its applications: the devices sub-tab, the tokens
     * sub-tab and the signatures read one single name.
     */
    public function testTokenRenameRenamesThePhoneAndItsApplications(): void
    {
        $phoneId = self::seedUserDevice(self::$otherUserId, 'Phone of other');
        $pdo = self::databaseHandle();
        $tokenId = self::seedToken(self::$otherUserId);
        $pdo->exec("UPDATE llx_smartauth_devices SET fk_user_device = " . $phoneId . ", label = 'Phone of other'"
            . " WHERE rowid = (SELECT fk_device_id FROM llx_smartauth_auth WHERE rowid = " . $tokenId . ")");
        $otherApplicationId = self::seedDevice(self::$otherUserId, 1, 'Phone of other');
        $pdo->exec("UPDATE llx_smartauth_devices SET fk_user_device = " . $phoneId . " WHERE rowid = " . $otherApplicationId);
        $csrf = self::csrfToken(self::adminLogin(), self::tokensOf(self::$otherUserId));

        $this->get(self::tokensOf(self::$otherUserId) . '&action=confirm_renamedevice&confirm=yes&token_id=' . $tokenId
            . '&device_label=' . rawurlencode('Renamed phone') . '&token=' . $csrf);

        $this->assertSame('Renamed phone', self::userDeviceLabel($phoneId), 'The phone must be renamed');
        $this->assertSame('Renamed phone', self::deviceLabelOfToken($tokenId), 'The application of the token must copy the name');
        $this->assertSame('Renamed phone', (string) $pdo->query("SELECT label FROM llx_smartauth_devices WHERE rowid = " . $otherApplicationId)->fetchColumn(), 'Every application of the phone must copy the name');
    }

    /**
     * Whoever may edit the card renames its devices, as the pencil of the
     * tokens always allowed; revoking them stays with their owner.
     */
    public function testCardEditorRenamesTheDeviceOfAnotherUser(): void
    {
        $deviceId = self::seedUserDevice(self::$ownerId, 'Named by its owner');
        $path = '/custom/smartauth/user_tab.php?id=' . self::$ownerId;
        $this->assertStringContainsString('action=editlabel&user_device_id=' . $deviceId, $this->get($path)['body'], 'The admin is offered the rename');
        $csrf = self::csrfToken(self::adminLogin(), $path);

        $this->get($path . '&user_device_id=' . $deviceId . '&action=confirm_rename&confirm=yes&new_label=' . rawurlencode('Named by the admin') . '&token=' . $csrf);

        $this->assertSame('Named by the admin', self::userDeviceLabel($deviceId));
    }

    /**
     * Without the right to edit their own card, a user renames their devices
     * from the app only.
     */
    public function testOwnerWithoutTheRightToEditTheCardCannotRename(): void
    {
        $noReadId = (int) self::databaseHandle()->query("SELECT rowid FROM llx_user WHERE login = '" . self::NOREAD . "'")->fetchColumn();
        $deviceId = self::seedUserDevice($noReadId, 'Kept name');
        $path = '/custom/smartauth/user_tab.php?id=' . $noReadId;
        $this->assertStringNotContainsString('action=editlabel', self::requestAs(self::NOREAD, 'GET', $path)['body'], 'Rename offered without the right to edit the card');
        $csrf = self::csrfToken(self::NOREAD, $path);

        self::requestAs(self::NOREAD, 'GET', $path . '&user_device_id=' . $deviceId . '&action=confirm_rename&confirm=yes&new_label=' . rawurlencode('Changed') . '&token=' . $csrf);

        $this->assertSame('Kept name', self::userDeviceLabel($deviceId));
    }

    public function testDeviceRenameWithoutCsrfTokenIsRefused(): void
    {
        $deviceId = self::seedUserDevice(self::$ownerId, 'Keep this name');

        self::requestAs(self::OWNER, 'GET', '/custom/smartauth/user_tab.php?id=' . self::$ownerId . '&user_device_id=' . $deviceId
            . '&action=confirm_rename&confirm=yes&new_label=' . rawurlencode('Cross site'));

        $this->assertSame('Keep this name', self::userDeviceLabel($deviceId), 'A cross-site GET must not rename a device');
    }

    /**
     * The devices of a user are managed by that user only, even by an admin
     * opening their card.
     *
     * @group SMA-005
     */
    public function testDevicesOfAnotherUserCannotBeRevoked(): void
    {
        $deviceId = self::seedUserDevice(self::$ownerId, 'Not yours');
        list($url, $fields) = self::listFormOf(self::adminLogin(), '/custom/smartauth/user_tab.php?id=' . self::$ownerId);
        $fields['massaction'] = 'revoke';
        $fields['confirmmassaction'] = 'Confirm';
        $fields['toselect'] = array($deviceId);

        $response = self::requestAs(self::adminLogin(), 'POST', $url, $fields);

        $this->assertStringContainsString('Access denied', $response['body']);
        $this->assertSame(1, self::userDeviceStatus($deviceId), 'An admin revoked a device of another user');
    }

    /**
     * Search the devices from the filters of the list, as the search button
     * of the browser submits them.
     */
    public function testDeviceListFiltersOnLabel(): void
    {
        self::seedUserDevice(self::$ownerId, 'Kitchen tablet');
        self::seedUserDevice(self::$ownerId, 'Office phone');
        list($url, $fields) = self::listFormOf(self::OWNER, '/custom/smartauth/user_tab.php?id=' . self::$ownerId);
        $fields['search_label'] = 'kitchen';
        $fields['button_search_x'] = 'x';

        $body = self::requestAs(self::OWNER, 'POST', $url, $fields)['body'];

        $this->assertStringContainsString('Kitchen tablet', $body);
        $this->assertStringNotContainsString('Office phone', $body);
    }

    /**
     * "Unknown" is its own state: the application never reported whether it
     * runs installed.
     */
    public function testDeviceListFiltersOnInstallState(): void
    {
        $deviceId = self::seedUserDevice(self::$ownerId, 'Installed tablet');
        self::databaseHandle()->exec("UPDATE llx_smartauth_user_devices SET install_mode = 'standalone' WHERE rowid = " . $deviceId);
        self::seedUserDevice(self::$ownerId, 'Never reported phone');
        list($url, $fields) = self::listFormOf(self::OWNER, '/custom/smartauth/user_tab.php?id=' . self::$ownerId);
        $fields['button_search_x'] = 'x';

        $fields['search_install_mode'] = 'standalone';
        $installed = self::requestAs(self::OWNER, 'POST', $url, $fields)['body'];
        $fields['search_install_mode'] = 'unknown';
        $unknown = self::requestAs(self::OWNER, 'POST', $url, $fields)['body'];

        $this->assertStringContainsString('Installed tablet', $installed);
        $this->assertStringNotContainsString('Never reported phone', $installed);
        $this->assertStringContainsString('Never reported phone', $unknown);
        $this->assertStringNotContainsString('Installed tablet', $unknown);
    }

    /**
     * Sorted and paged by the database, as the other lists.
     */
    public function testDeviceListSortsAndPages(): void
    {
        $pagerId = self::createSessionUser('usertab_pager');
        self::seedUserDevice($pagerId, 'Zulu device');
        self::seedUserDevice($pagerId, 'Alpha device');
        $path = '/custom/smartauth/user_tab.php?id=' . $pagerId . '&sortfield=ud.label&sortorder=asc&limit=1';

        $firstPage = self::requestAs('usertab_pager', 'GET', $path)['body'];
        $secondPage = self::requestAs('usertab_pager', 'GET', $path . '&page=1')['body'];

        $this->assertStringContainsString('Alpha device', $firstPage);
        $this->assertStringNotContainsString('Zulu device', $firstPage);
        $this->assertStringContainsString('Zulu device', $secondPage);
        $this->assertStringNotContainsString('Alpha device', $secondPage);
    }

    /**
     * The date of creation is an optional column, added from the column
     * selector of the list.
     */
    public function testDeviceListShowsTheCreationDateOnDemand(): void
    {
        $path = '/custom/smartauth/user_tab.php?id=' . self::$ownerId;
        self::seedUserDevice(self::$ownerId, 'Dated device');
        $this->assertStringNotContainsString('sortfield=ud.date_creation', self::requestAs(self::OWNER, 'GET', $path)['body'], 'Hidden by default');

        list($url, $fields) = self::listFormOf(self::OWNER, $path);
        $fields['formfilteraction'] = 'listafterchangingselectedfields';
        $fields['selectedfields'] = 'ud.label,session_count,ud.install_mode,ud.date_lastseen,ud.date_creation';
        self::requestAs(self::OWNER, 'POST', $url, $fields);

        $this->assertStringContainsString('sortfield=ud.date_creation', self::requestAs(self::OWNER, 'GET', $path)['body']);
    }

    /**
     * The SmartAuth tab is not a document tab: it must not let anyone delete
     * (or upload) files in the documents directory of the displayed user.
     */
    public function testTabDoesNotManageTheUserDocuments(): void
    {
        $dir = self::sqlite()->packageDir() . '/documents/users/' . self::ADMIN_ID;
        @mkdir($dir, 0775, true);
        file_put_contents($dir . '/keep-me.txt', 'user document');
        $csrf = self::csrfToken(self::adminLogin(), '/custom/smartauth/user_tab.php?id=' . self::ADMIN_ID);

        try {
            $response = $this->get('/custom/smartauth/user_tab.php?id=' . self::ADMIN_ID
                . '&action=confirm_deletefile&confirm=yes&urlfile=keep-me.txt&token=' . $csrf);

            $this->assertFileExists($dir . '/keep-me.txt', 'The SmartAuth tab deleted a document of the user');
            // On this harness dol_delete_file() refuses the ".." of the data
            // root, so a processed deletion shows as the redirect that ends
            // actions_linkedfiles.inc.php rather than as a missing file.
            $this->assertSame(200, $response['statusCode'], 'The tab processed a file action on the user documents');
        } finally {
            @unlink($dir . '/keep-me.txt');
        }
    }
}
