<?php

/**
 * Copyright (c) 2026 Eric Seigne <eric.seigne@cap-rel.fr>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Affero General Public License as
 * published by the Free Software Foundation, either version 3 of the
 * License, or (at your option) any later version.
 */

namespace SmartAuth\Tests\IntegrationDolibarr;

dol_include_once('/smartauth/core/modules/modSmartauth.class.php');

/**
 * @covers \modSmartauth
 */
class ModuleDescriptorTest extends DolibarrRealTestCase
{
    /**
     * The purge is documented as automatic: its job must be created enabled.
     */
    public function testCleanupJobIsEnabledOnActivation(): void
    {
        $module = new \modSmartauth($this->db);
        $job = $module->cronjobs[0];

        $this->assertSame('doScheduledJob', $job['method']);
        $this->assertSame(1, $job['status']);
    }

    /**
     * MEMCACHED_SERVER may omit the port ("host" alone): default 11211, no
     * undefined-offset notice.
     */
    public function testMemcachedServerWithoutPortUsesTheDefaultPort(): void
    {
        $m = new \ReflectionMethod(\modSmartauth::class, 'memcachedEndpoint');
        $m->setAccessible(true);

        $this->assertSame(['localhost', 11211], $m->invoke(null, 'localhost'));
        $this->assertSame(['cache.local', 11222], $m->invoke(null, 'cache.local:11222'));
    }

    /**
     * The status -1 to 9 data fix of update_003.sql now runs from init().
     */
    public function testLegacyCanceledTokensAreMigrated(): void
    {
        dol_include_once('/smartauth/class/smartauth.class.php');
        $device = $this->createTestDevice();
        $token = new \SmartAuth($this->db);
        $token->appuid = 1;
        $token->salt = bin2hex(random_bytes(16));
        $token->fk_user_creat = $this->testUser->id;
        $token->fk_authid = $this->testUser->id;
        $token->auth_element = 'user';
        $token->fk_device_id = $device->id;
        $token->token_type = 'access';
        $token->status = -1;
        $token->ip = '127.0.0.1';
        $token->entity = 1;
        $this->assertGreaterThan(0, $token->create($this->testUser));

        $m = new \ReflectionMethod(\modSmartauth::class, 'migrateLegacyTokenStatus');
        $m->setAccessible(true);
        $m->invoke(new \modSmartauth($this->db));

        $resql = $this->db->query("SELECT status FROM " . MAIN_DB_PREFIX . "smartauth_auth WHERE rowid = " . (int) $token->id);
        $this->assertSame(9, (int) $this->db->fetch_object($resql)->status);
    }

    /**
     * Activation refuses a half-installed schema: a table declared in sql/
     * whose CREATE failed is reported by name instead of surfacing later.
     */
    public function testActivationReportsATableThatWasNotCreated(): void
    {
        $module = new \modSmartauth($this->db);
        $check = new \ReflectionMethod(\modSmartauth::class, 'checkDeclaredTables');
        $check->setAccessible(true);
        $this->assertTrue($check->invoke($module), (string) $module->error);

        $table = MAIN_DB_PREFIX . 'smartauth_jti_used';
        $this->assertNotFalse($this->db->query("ALTER TABLE " . $table . " RENAME TO " . $table . "_off"), $this->db->lasterror());
        try {
            $result = $check->invoke($module);
        } finally {
            $this->db->query("ALTER TABLE " . $table . "_off RENAME TO " . $table);
        }
        $this->assertFalse($result);
        $this->assertStringContainsString($table, (string) $module->error);
    }
}
