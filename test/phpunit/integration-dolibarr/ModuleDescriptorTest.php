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
}
