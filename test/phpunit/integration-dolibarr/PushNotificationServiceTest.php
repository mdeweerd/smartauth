<?php

/**
 * Integration tests for PushNotificationService, the trigger/cron facade over
 * PushSender: who gets targeted and what is reported back.
 *
 * Subscriptions are stored with keys that are not valid P-256 points, so the
 * payload encryption fails before any HTTP call: each targeted subscription
 * shows up as one "failed" send, one error on the subscription row and one
 * line in llx_smartauth_push_logs, without touching the network.
 *
 * Copyright (c) 2026 Eric Seigne <eric.seigne@cap-rel.fr>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Affero General Public License as
 * published by the Free Software Foundation, either version 3 of the
 * License, or (at your option) any later version.
 *
 * @requires PHP >= 8.2
 * @covers \SmartAuth\PushNotificationService
 */

namespace SmartAuth\Tests\IntegrationDolibarr;

class PushNotificationServiceTest extends DolibarrRealTestCase
{
    /** Rights_def id reserved for this test, far above core ids. */
    private const RIGHT_ID = 98765401;

    /** @var \SmartAuth\PushNotificationService */
    private $service;

    /** @var array<string, mixed> Saved global settings */
    private $savedGlobals = [];

    /** @var int */
    private $savedEntity;

    /** @var int Group created by the current test, 0 if none */
    private $groupId = 0;

    protected function setUp(): void
    {
        global $conf;

        parent::setUp();
        dol_include_once('/smartauth/class/pushnotificationservice.class.php');
        dol_include_once('/smartauth/api/PushSender.php');
        $this->service = new \SmartAuth\PushNotificationService($this->db);

        $this->savedEntity = $conf->entity;
        foreach (['SMARTAUTH_VAPID_PUBLIC_KEY', 'SMARTAUTH_VAPID_PRIVATE_KEY', 'SMARTAUTH_PUSH_LOG_ENABLED'] as $k) {
            $this->savedGlobals[$k] = $conf->global->$k ?? null;
        }
        $keys = \SmartAuth\Api\VapidKeyHelper::generateKeys();
        $conf->global->SMARTAUTH_VAPID_PUBLIC_KEY = $keys['publicKey'];
        $conf->global->SMARTAUTH_VAPID_PRIVATE_KEY = $keys['privateKey'];
        $conf->global->SMARTAUTH_PUSH_LOG_ENABLED = 1;
    }

    protected function tearDown(): void
    {
        global $conf;

        $conf->entity = $this->savedEntity;
        foreach ($this->savedGlobals as $k => $v) {
            if ($v === null) {
                unset($conf->global->$k);
            } else {
                $conf->global->$k = $v;
            }
        }
        $this->db->query("DELETE FROM " . MAIN_DB_PREFIX . "user_rights WHERE fk_id = " . self::RIGHT_ID);
        $this->db->query("DELETE FROM " . MAIN_DB_PREFIX . "rights_def WHERE id = " . self::RIGHT_ID);
        $this->db->query("DELETE FROM " . MAIN_DB_PREFIX . "usergroup_rights WHERE fk_id = " . self::RIGHT_ID);
        if ($this->groupId > 0) {
            $this->db->query("DELETE FROM " . MAIN_DB_PREFIX . "usergroup_user WHERE fk_usergroup = " . $this->groupId);
            $this->db->query("DELETE FROM " . MAIN_DB_PREFIX . "usergroup WHERE rowid = " . $this->groupId);
            $this->groupId = 0;
        }
        parent::tearDown();
    }

    /**
     * Insert an active subscription; returns its rowid.
     */
    private function subscribe(string $type, int $subjectId, int $entity = 1): int
    {
        $fkUser = $type === 'user' ? $subjectId : 0;
        $fkAccount = $type === 'account' ? $subjectId : 'NULL';
        $fkMember = $type === 'member' ? $subjectId : 'NULL';
        $endpoint = 'https://push.invalid/' . uniqid('', true);

        $sql = "INSERT INTO " . MAIN_DB_PREFIX . "smartauth_push_subscriptions";
        $sql .= " (subject_type, fk_user, fk_societe_account, fk_adherent, entity, endpoint, key_p256dh, key_auth, date_creation, status)";
        $sql .= " VALUES ('" . $type . "', " . $fkUser . ", " . $fkAccount . ", " . $fkMember . ", " . $entity . ",";
        $sql .= " '" . $endpoint . "', 'not-a-key', 'not-a-secret', '" . $this->db->idate(dol_now()) . "', 1)";
        $this->assertNotFalse($this->db->query($sql), $this->db->lasterror());

        return (int) $this->db->last_insert_id(MAIN_DB_PREFIX . 'smartauth_push_subscriptions');
    }

    private function errorCount(int $subId): int
    {
        $resql = $this->db->query("SELECT error_count FROM " . MAIN_DB_PREFIX . "smartauth_push_subscriptions WHERE rowid = " . $subId);
        return (int) $this->db->fetch_object($resql)->error_count;
    }

    private function pushLogCount(): int
    {
        return $this->getTableCount('smartauth_push_logs');
    }

    /**
     * Grant the test right to a user in the given entity.
     */
    private function grantRight(int $userId, int $entity = 1): void
    {
        $this->db->query("INSERT INTO " . MAIN_DB_PREFIX . "user_rights (entity, fk_user, fk_id) VALUES (" . $entity . ", " . $userId . ", " . self::RIGHT_ID . ")");
    }

    private function declareRight(): void
    {
        $sql = "INSERT INTO " . MAIN_DB_PREFIX . "rights_def (id, libelle, module, entity, perms, type)";
        $sql .= " VALUES (" . self::RIGHT_ID . ", 'Test notify', 'smartauthpushtest', 1, 'notify', 'r')";
        $this->assertNotFalse($this->db->query($sql), $this->db->lasterror());
    }

    /**
     * No recipient id: nothing is attempted, nothing is logged.
     */
    public function testMissingSubjectIdSendsNothing(): void
    {
        $this->assertSame(['sent' => 0, 'failed' => 0], $this->service->notifyUser(0, 'T', 'B'));
        $this->assertSame(['sent' => 0, 'failed' => 0], $this->service->notifySubject('account', null, 'T', 'B'));
        $this->assertSame(0, $this->pushLogCount());
    }

    public function testUserWithoutSubscriptionGetsNothing(): void
    {
        $u = $this->createTestUser();
        $this->assertSame(['sent' => 0, 'failed' => 0], $this->service->notifyUser((int) $u->id, 'T', 'B'));
    }

    /**
     * Every subscription of the user is attempted; a failed delivery is
     * counted, recorded on the subscription and logged with the message.
     */
    public function testNotifyUserTargetsAllItsSubscriptions(): void
    {
        $u = $this->createTestUser();
        $s1 = $this->subscribe('user', (int) $u->id);
        $s2 = $this->subscribe('user', (int) $u->id);
        $other = $this->subscribe('user', (int) $this->createTestUser()->id);

        $result = $this->service->notifyUser((int) $u->id, 'Nouveau ticket', 'Un ticket vous est assigné', ['type' => 'ticket_new', 'url' => '/ticket/3']);

        $this->assertSame(['sent' => 0, 'failed' => 2], $result);
        $this->assertSame(1, $this->errorCount($s1));
        $this->assertSame(1, $this->errorCount($s2));
        $this->assertSame(0, $this->errorCount($other), 'Another user was notified');

        $resql = $this->db->query("SELECT * FROM " . MAIN_DB_PREFIX . "smartauth_push_logs WHERE fk_subscription = " . $s1);
        $log = $this->db->fetch_object($resql);
        $this->assertNotNull($log, 'No push log line for the attempted send');
        $this->assertSame('user', $log->subject_type);
        $this->assertSame((int) $u->id, (int) $log->fk_user);
        $this->assertSame('ticket_new', $log->notification_type);
        $this->assertSame('Nouveau ticket', $log->notification_title);
        $this->assertSame('Un ticket vous est assigné', $log->notification_body);
        $this->assertSame(['type' => 'ticket_new', 'url' => '/ticket/3'], json_decode($log->notification_data, true));
        $this->assertSame(0, (int) $log->success);
    }

    /**
     * Without VAPID keys nothing can be signed: the call reports 0/0 and the
     * subscriptions are left untouched.
     */
    public function testMissingVapidKeysSendsNothing(): void
    {
        global $conf;

        $u = $this->createTestUser();
        $sub = $this->subscribe('user', (int) $u->id);
        $conf->global->SMARTAUTH_VAPID_PRIVATE_KEY = '';

        $this->assertSame(['sent' => 0, 'failed' => 0], $this->service->notifyUser((int) $u->id, 'T', 'B'));
        $this->assertSame(0, $this->errorCount($sub));
        $this->assertSame(0, $this->pushLogCount());
    }

    /**
     * Subject types do not mix: notifying account #N must not reach user #N
     * nor member #N, which share the same numeric id.
     */
    public function testSubjectTypesAreNotMixed(): void
    {
        $id = 424242;
        $userSub = $this->subscribe('user', $id);
        $accountSub = $this->subscribe('account', $id);
        $memberSub = $this->subscribe('member', $id);

        $this->assertSame(['sent' => 0, 'failed' => 1], $this->service->notifySubject('account', $id, 'T', 'B'));

        $this->assertSame(1, $this->errorCount($accountSub));
        $this->assertSame(0, $this->errorCount($userSub));
        $this->assertSame(0, $this->errorCount($memberSub));

        $this->assertSame(['sent' => 0, 'failed' => 1], $this->service->notifySubject('member', $id, 'T', 'B'));
        $this->assertSame(1, $this->errorCount($memberSub));
        $this->assertSame(0, $this->errorCount($userSub));
    }

    /**
     * Only subscriptions of the current entity are targeted.
     */
    public function testSubscriptionsOfAnotherEntityAreIgnored(): void
    {
        $u = $this->createTestUser();
        $here = $this->subscribe('user', (int) $u->id, 1);
        $elsewhere = $this->subscribe('user', (int) $u->id, 2);

        $this->assertSame(['sent' => 0, 'failed' => 1], $this->service->notifyUser((int) $u->id, 'T', 'B'));
        $this->assertSame(1, $this->errorCount($here));
        $this->assertSame(0, $this->errorCount($elsewhere));
    }

    /**
     * notifyUsers() adds up the per user results; a user without
     * subscription contributes nothing.
     */
    public function testNotifyUsersAggregatesResults(): void
    {
        $a = $this->createTestUser();
        $b = $this->createTestUser();
        $c = $this->createTestUser();
        $this->subscribe('user', (int) $a->id);
        $this->subscribe('user', (int) $b->id);
        $this->subscribe('user', (int) $b->id);

        $result = $this->service->notifyUsers([(int) $a->id, (int) $b->id, (int) $c->id], 'T', 'B');

        $this->assertSame(['sent' => 0, 'failed' => 3], $result);
        $this->assertSame(['sent' => 0, 'failed' => 0], $this->service->notifyUsers([], 'T', 'B'));
    }

    /**
     * notifyUsersWithRight() reaches the active holders of the right only:
     * not a disabled holder, not a user without the right.
     */
    public function testNotifyUsersWithRightTargetsActiveHolders(): void
    {
        $this->declareRight();
        $holder = $this->createTestUser();
        $disabled = $this->createTestUser(['statut' => 0]);
        $without = $this->createTestUser();
        $this->grantRight((int) $holder->id);
        $this->grantRight((int) $disabled->id);
        $holderSub = $this->subscribe('user', (int) $holder->id);
        $disabledSub = $this->subscribe('user', (int) $disabled->id);
        $withoutSub = $this->subscribe('user', (int) $without->id);

        $result = $this->service->notifyUsersWithRight('smartauthpushtest', 'notify', 'T', 'B');

        $this->assertSame(['sent' => 0, 'failed' => 1], $result);
        $this->assertSame(1, $this->errorCount($holderSub));
        $this->assertSame(0, $this->errorCount($disabledSub), 'A disabled user was notified');
        $this->assertSame(0, $this->errorCount($withoutSub), 'A user without the right was notified');
    }

    public function testNotifyUsersWithUnknownRightSendsNothing(): void
    {
        $this->assertSame(
            ['sent' => 0, 'failed' => 0],
            $this->service->notifyUsersWithRight('nosuchmodule', 'nosuchright', 'T', 'B')
        );
    }

    /**
     * A right granted in another entity does not make the user a holder in
     * the current one: Dolibarr loads rights per entity.
     */
    public function testRightGrantedInAnotherEntityDoesNotCount(): void
    {
        $this->declareRight();
        $u = $this->createTestUser();
        $this->grantRight((int) $u->id, 2);
        $sub = $this->subscribe('user', (int) $u->id, 1);

        $result = $this->service->notifyUsersWithRight('smartauthpushtest', 'notify', 'T', 'B');

        $this->assertSame(['sent' => 0, 'failed' => 0], $result);
        $this->assertSame(0, $this->errorCount($sub));
    }

    /**
     * A right received through a user group counts like a direct grant, as
     * in Dolibarr's own User::getrights().
     */
    public function testRightGrantedThroughAGroupCounts(): void
    {
        $this->declareRight();
        $u = $this->createTestUser();
        $sub = $this->subscribe('user', (int) $u->id);

        $this->assertNotFalse($this->db->query("INSERT INTO " . MAIN_DB_PREFIX . "usergroup (nom, entity) VALUES ('pushtest_" . uniqid() . "', 1)"));
        $this->groupId = (int) $this->db->last_insert_id(MAIN_DB_PREFIX . 'usergroup');
        $this->db->query("INSERT INTO " . MAIN_DB_PREFIX . "usergroup_user (entity, fk_user, fk_usergroup) VALUES (1, " . (int) $u->id . ", " . $this->groupId . ")");
        $this->db->query("INSERT INTO " . MAIN_DB_PREFIX . "usergroup_rights (entity, fk_usergroup, fk_id) VALUES (1, " . $this->groupId . ", " . self::RIGHT_ID . ")");

        $result = $this->service->notifyUsersWithRight('smartauthpushtest', 'notify', 'T', 'B');

        $this->assertSame(1, $result['failed']);
        $this->assertSame(1, $this->errorCount($sub));
    }
}
