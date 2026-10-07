<?php

namespace SmartAuth\Tests\IntegrationDolibarr;

require_once __DIR__ . '/../../../api/SyncController.php';

use SmartAuth\Api\SyncController;

/**
 * The sync engine must apply the same intra-tenant visibility as the REST
 * facade: a user holding projet->lire without projet->all->lire only reaches
 * the projects they are a contact of (or public ones), through pull, push and
 * conflict resolution alike.
 *
 * Copyright (c) 2026 Eric Seigne <eric.seigne@cap-rel.fr>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Affero General Public License as
 * published by the Free Software Foundation, either version 3 of the
 * License, or (at your option) any later version.
 *
 * @covers \SmartAuth\Api\SyncController
 */
class SyncVisibilityTest extends DolibarrRealTestCase
{
    /** @var SyncController */
    private $controller;

    /** @var \User Non-admin user with projet->lire/creer/supprimer only */
    private $restricted;

    /** @var string */
    private $clientUuid;

    /** @var mixed */
    private $savedUser;

    /** @var int Private project the restricted user is not a contact of */
    private $hiddenProjectId;

    /** @var int Public project, visible to every reader */
    private $publicProjectId;

    protected function setUp(): void
    {
        global $user, $conf;

        parent::setUp();
        $conf->modules['projet'] = 'projet';
        if (!isset($conf->project) || !is_object($conf->project)) {
            $conf->project = new \stdClass();
        }
        $conf->project->enabled = 1;

        $this->restricted = $this->createTestUser(['login' => 'syncvis_' . uniqid(), 'admin' => 0]);
        $this->restricted->admin = 0;
        $this->restricted->rights = new \stdClass();
        $this->restricted->rights->projet = (object) ['lire' => 1, 'creer' => 1, 'supprimer' => 1];

        $this->hiddenProjectId = $this->createProject('Hidden project', 0);
        $this->publicProjectId = $this->createProject('Public project', 1);

        $this->savedUser = $user;
        $user = $this->restricted;
        $this->controller = new SyncController();
        $this->clientUuid = sprintf('%08x-0000-4000-8000-%012x', mt_rand(), mt_rand());
        $this->registerClient();
    }

    protected function tearDown(): void
    {
        global $user;
        $user = $this->savedUser;
        foreach (['smartauth_sync_events', 'smartauth_sync_conflicts', 'smartauth_sync_clients'] as $table) {
            $this->db->query('DELETE FROM ' . MAIN_DB_PREFIX . $table);
        }
        parent::tearDown();
    }

    private function createProject(string $title, int $public): int
    {
        require_once DOL_DOCUMENT_ROOT . '/projet/class/project.class.php';
        $project = new \Project($this->db);
        $project->ref = 'PJVIS-' . uniqid();
        $project->title = $title;
        $project->public = $public;
        $project->statut = 1;
        $project->entity = 1;
        $id = $project->create($this->testUser);
        $this->assertGreaterThan(0, $id, 'project creation failed: ' . $project->error);
        return (int) $id;
    }

    private function registerClient(): void
    {
        $sql = 'INSERT INTO ' . MAIN_DB_PREFIX . 'smartauth_devices (ref, fk_user_creat, uuid, label, date_creation, status, entity)'
            . " VALUES ('DEV-VIS-" . uniqid() . "', " . (int) $this->restricted->id . ", '" . $this->clientUuid . "', 'Vis', '"
            . $this->db->idate(time()) . "', 1, 1)";
        $this->assertNotFalse($this->db->query($sql), $this->db->lasterror());
        $deviceId = (int) $this->db->last_insert_id(MAIN_DB_PREFIX . 'smartauth_devices');

        list($body, $code) = $this->controller->register([
            'user_id' => $this->restricted->id,
            'client_uuid' => $this->clientUuid,
            'jwt_device_id' => $deviceId,
            'app_version' => '1.0.0',
        ]);
        $this->assertSame(200, $code, 'client registration failed: ' . json_encode($body));
    }

    public function testPullOnlyServesTheProjectsTheUserMaySee(): void
    {
        list($body, $code) = $this->controller->pull([
            'user_id' => $this->restricted->id,
            'client_uuid' => $this->clientUuid,
            'object_type' => 'project',
            'limit' => 100,
        ]);

        $this->assertSame(200, $code, json_encode($body));
        $ids = array_map(function ($row) {
            return (int) ($row['id'] ?? $row['rowid'] ?? 0);
        }, $body['updated']);
        $this->assertContains($this->publicProjectId, $ids, 'A public project must still be pulled');
        $this->assertNotContains($this->hiddenProjectId, $ids, 'A private project of others must not be pulled');
    }

    public function testPushCannotUpdateAProjectTheUserMayNotSee(): void
    {
        list($body, $code) = $this->controller->push([
            'user_id' => $this->restricted->id,
            'client_uuid' => $this->clientUuid,
            'object_type' => 'project',
            'changes' => [['action' => 'update', 'id' => $this->hiddenProjectId, 'data' => ['title' => 'Overwritten']]],
        ]);

        $resql = $this->db->query('SELECT title FROM ' . MAIN_DB_PREFIX . 'projet WHERE rowid = ' . $this->hiddenProjectId);
        $this->assertSame('Hidden project', $this->db->fetch_object($resql)->title, 'The hidden project must stay untouched');
        $this->assertNotEmpty($body['errors'] ?? [], 'The refused update must be reported: ' . json_encode($body));
    }

    public function testPushCannotDeleteAProjectTheUserMayNotSee(): void
    {
        $this->controller->push([
            'user_id' => $this->restricted->id,
            'client_uuid' => $this->clientUuid,
            'object_type' => 'project',
            'changes' => [['action' => 'delete', 'id' => $this->hiddenProjectId]],
        ]);

        $resql = $this->db->query('SELECT COUNT(*) as nb FROM ' . MAIN_DB_PREFIX . 'projet WHERE rowid = ' . $this->hiddenProjectId);
        $this->assertSame(1, (int) $this->db->fetch_object($resql)->nb, 'The hidden project must not be deleted');
    }

    public function testPushCannotCreateATaskUnderAProjectTheUserMayNotSee(): void
    {
        $label = 'Forged task ' . uniqid();
        $this->controller->push([
            'user_id' => $this->restricted->id,
            'client_uuid' => $this->clientUuid,
            'object_type' => 'task',
            'changes' => [['action' => 'create', 'temp_id' => 'tmp-1', 'data' => ['fk_project' => $this->hiddenProjectId, 'label' => $label, 'ref' => 'TK-' . uniqid()]]],
        ]);

        $resql = $this->db->query("SELECT COUNT(*) as nb FROM " . MAIN_DB_PREFIX . "projet_task WHERE label = '" . $this->db->escape($label) . "'");
        $this->assertSame(0, (int) $this->db->fetch_object($resql)->nb, 'No task may be created under a hidden project');
    }
}
