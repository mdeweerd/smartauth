<?php

namespace SmartAuth\Tests\IntegrationDolibarr;

require_once __DIR__ . '/../../../api/ObjectController.php';
require_once __DIR__ . '/../../../api/SyncController.php';

use SmartAuth\Api\ObjectController;
use SmartAuth\Api\SyncController;

/**
 * An external user (llx_user.fk_soc set: customer portal, subcontractor) only
 * reaches the records of its own company through the object facade and the
 * sync engine, as everywhere else in Dolibarr. Before, the Dolibarr right was
 * the only check: the portal account of one customer read every customer,
 * contact, proposal and invoice of the entity.
 *
 * Copyright (c) 2026 Eric Seigne <eric.seigne@cap-rel.fr>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Affero General Public License as
 * published by the Free Software Foundation, either version 3 of the
 * License, or (at your option) any later version.
 *
 * @covers \SmartAuth\Api\ObjectController
 * @covers \SmartAuth\Api\SyncController
 */
class ExternalUserFacadeScopeTest extends DolibarrRealTestCase
{
    /** @var \User */
    private $external;
    /** @var \Societe */
    private $own;
    /** @var \Societe */
    private $foreign;
    /** @var int */
    private $ownContact;
    /** @var int */
    private $foreignContact;
    /** @var mixed */
    private $savedUser;
    /** @var array<int, array{0:string,1:int}> */
    private $created = [];

    protected function setUp(): void
    {
        global $user;

        parent::setUp();
        $this->own = $this->createTestSociete(['name' => 'Own ' . uniqid()]);
        $this->foreign = $this->createTestSociete(['name' => 'Foreign ' . uniqid()]);
        $this->created[] = ['societe', (int) $this->own->id];
        $this->created[] = ['societe', (int) $this->foreign->id];
        $this->ownContact = $this->contact($this->own, 'Ownperson');
        $this->foreignContact = $this->contact($this->foreign, 'Foreignperson');

        $u = $this->createTestUser(['login' => 'ext_facade_' . uniqid(), 'employee' => 0]);
        $this->created[] = ['user', (int) $u->id];
        $this->assertNotFalse($this->db->query("UPDATE " . MAIN_DB_PREFIX . "user SET fk_soc = " . (int) $this->own->id . " WHERE rowid = " . (int) $u->id));
        $this->external = new \User($this->db);
        $this->external->fetch((int) $u->id);
        $this->external->admin = 0;
        $this->external->rights = new \stdClass();
        $this->external->rights->societe = (object) [
            'lire' => 1, 'creer' => 1, 'supprimer' => 1,
            'contact' => (object) ['lire' => 1, 'creer' => 1, 'supprimer' => 1],
        ];
        $this->assertSame((int) $this->own->id, (int) $this->external->socid);

        $this->savedUser = $user;
        $user = $this->external;
    }

    protected function tearDown(): void
    {
        global $user;
        $user = $this->savedUser;
        foreach (array_reverse($this->created) as $row) {
            $this->db->query("DELETE FROM " . MAIN_DB_PREFIX . $row[0] . " WHERE rowid = " . (int) $row[1]);
        }
        foreach (['smartauth_sync_events', 'smartauth_sync_conflicts', 'smartauth_sync_clients'] as $table) {
            $this->db->query('DELETE FROM ' . MAIN_DB_PREFIX . $table);
        }
        parent::tearDown();
    }

    private function contact(\Societe $soc, string $lastname): int
    {
        require_once DOL_DOCUMENT_ROOT . '/contact/class/contact.class.php';
        $c = new \Contact($this->db);
        $c->socid = (int) $soc->id;
        $c->lastname = $lastname;
        $c->statut = 1;
        $c->entity = 1;
        $id = $c->create($this->testUser);
        $this->assertGreaterThan(0, $id, (string) $c->error);
        $this->created[] = ['socpeople', (int) $id];
        return (int) $id;
    }

    /**
     * @param array<string, mixed> $body
     * @return int[]
     */
    private function ids($body): array
    {
        return array_map(function ($item) {
            return (int) (is_object($item) ? $item->id : $item['id']);
        }, (array) ($body['items'] ?? []));
    }

    public function testListsAndCountsOnlyServeItsOwnCompany(): void
    {
        $c = new ObjectController();

        list($body, $code) = $c->index(['objtype' => 'thirdparty', 'limit' => 500]);
        $this->assertSame(200, $code, json_encode($body));
        $this->assertSame([(int) $this->own->id], $this->ids($body));

        list($body, $code) = $c->index(['objtype' => 'contact', 'limit' => 500]);
        $this->assertSame(200, $code, json_encode($body));
        $this->assertSame([$this->ownContact], $this->ids($body));

        list($body, $code) = $c->count(['objtype' => 'thirdparty']);
        $this->assertSame(200, $code, json_encode($body));
        $this->assertSame(1, (int) $body['total']);
    }

    public function testSingleRecordsOfAnotherCompanyAreNotFound(): void
    {
        $c = new ObjectController();
        $this->assertSame(404, $c->show(['objtype' => 'thirdparty', 'id' => (int) $this->foreign->id])[1]);
        $this->assertSame(404, $c->show(['objtype' => 'contact', 'id' => $this->foreignContact])[1]);
        $this->assertSame(200, $c->show(['objtype' => 'contact', 'id' => $this->ownContact])[1]);

        $this->assertSame(404, $c->update(['objtype' => 'contact', 'id' => $this->foreignContact, 'lastname' => 'Renamed'])[1]);
        $res = $this->db->query("SELECT lastname FROM " . MAIN_DB_PREFIX . "socpeople WHERE rowid = " . $this->foreignContact);
        $this->assertSame('Foreignperson', $this->db->fetch_object($res)->lastname);
    }

    public function testWritesCannotLandOnAnotherCompany(): void
    {
        $c = new ObjectController();

        list($body, $code) = $c->create(['objtype' => 'contact', 'lastname' => 'Planted', 'thirdparty' => (int) $this->foreign->id]);
        $this->assertSame(404, $code, 'a contact was created at another company: ' . json_encode($body));
        $res = $this->db->query("SELECT COUNT(*) as nb FROM " . MAIN_DB_PREFIX . "socpeople WHERE lastname = 'Planted'");
        $this->assertSame(0, (int) $this->db->fetch_object($res)->nb);

        list($body, $code) = $c->update(['objtype' => 'contact', 'id' => $this->ownContact, 'thirdparty' => (int) $this->foreign->id]);
        $this->assertSame(404, $code, 'a contact was moved to another company: ' . json_encode($body));

        list(, $code) = $c->create(['objtype' => 'thirdparty', 'name' => 'New company ' . uniqid()]);
        $this->assertSame(404, $code, 'an external user created a thirdparty');
    }

    public function testInternalUsersAreNotRestricted(): void
    {
        global $user;
        $user = $this->testUser;
        list($body, $code) = (new ObjectController())->show(['objtype' => 'thirdparty', 'id' => (int) $this->foreign->id]);
        $this->assertSame(200, $code, json_encode($body));
    }

    public function testSyncPullOnlyServesItsOwnCompany(): void
    {
        $sync = new SyncController();
        $uuid = sprintf('%08x-0000-4000-8000-%012x', mt_rand(), mt_rand());
        $sql = 'INSERT INTO ' . MAIN_DB_PREFIX . 'smartauth_devices (ref, fk_user_creat, uuid, label, date_creation, status, entity)'
            . " VALUES ('DEV-EXT-" . uniqid() . "', " . (int) $this->external->id . ", '" . $uuid . "', 'Ext', '"
            . $this->db->idate(time()) . "', 1, 1)";
        $this->assertNotFalse($this->db->query($sql), $this->db->lasterror());
        $deviceId = (int) $this->db->last_insert_id(MAIN_DB_PREFIX . 'smartauth_devices');
        list($body, $code) = $sync->register(['user_id' => $this->external->id, 'client_uuid' => $uuid, 'jwt_device_id' => $deviceId, 'app_version' => '1.0.0']);
        $this->assertSame(200, $code, json_encode($body));

        list($body, $code) = $sync->pull(['user_id' => $this->external->id, 'client_uuid' => $uuid, 'object_type' => 'contact', 'limit' => 500]);
        $this->assertSame(200, $code, json_encode($body));
        $ids = array_map(function ($row) {
            return (int) ($row['id'] ?? $row['rowid'] ?? 0);
        }, $body['updated']);
        $this->assertContains($this->ownContact, $ids);
        $this->assertNotContains($this->foreignContact, $ids, 'the sync pull served a contact of another company');

        $this->db->query("DELETE FROM " . MAIN_DB_PREFIX . "smartauth_devices WHERE rowid = " . $deviceId);
    }
}
