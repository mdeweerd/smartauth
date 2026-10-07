<?php

namespace SmartAuth\Tests\IntegrationDolibarr;

use SmartAuth\Api\RouteController;

/**
 * One response, one line in llx_smartauth_logs: the router logs a refusal
 * with its token and entity, json_reply() must not add a second, poorer line.
 *
 * Copyright (c) 2026 Eric Seigne <eric.seigne@cap-rel.fr>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Affero General Public License as
 * published by the Free Software Foundation, either version 3 of the
 * License, or (at your option) any later version.
 *
 * @covers ::json_reply
 */
class JsonReplyLoggingTest extends DolibarrRealTestCase
{
    protected function setUp(): void
    {
        global $conf;

        parent::setUp();
        require_once dirname(__DIR__, 3) . '/api/RouteController.php';
        $conf->global->SMARTAUTH_COLLECT_LOGS = 1;
        $this->db->query("DELETE FROM " . MAIN_DB_PREFIX . "smartauth_logs");
        RouteController::resetRequestLog();
    }

    protected function tearDown(): void
    {
        global $conf;

        unset($conf->global->SMARTAUTH_COLLECT_LOGS);
        RouteController::resetRequestLog();
        parent::tearDown();
    }

    private function reply($message, int $code): void
    {
        $level = ob_get_level();
        try {
            \json_reply($message, $code);
        } catch (\JsonReplyEmittedError $e) {
            // test mode
        } finally {
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
        }
    }

    private function logCount(): int
    {
        $resql = $this->db->query("SELECT COUNT(*) as nb FROM " . MAIN_DB_PREFIX . "smartauth_logs");
        return (int) $this->db->fetch_object($resql)->nb;
    }

    public function testARefusalAlreadyLoggedIsNotLoggedTwice(): void
    {
        RouteController::insertLogs(12, 401, 'Invalid token', 1);
        $this->reply('Authentication failed', 401);

        $this->assertSame(1, $this->logCount());
    }

    public function testARefusalNotYetLoggedIsLogged(): void
    {
        $this->reply('Bad request', 400);

        $this->assertSame(1, $this->logCount());
    }
}
