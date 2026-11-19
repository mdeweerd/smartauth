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

    /**
     * @return object|null The only log line
     */
    private function onlyLine()
    {
        $resql = $this->db->query("SELECT fk_key, fk_user, http_status, message, bytes_sent, content_type FROM " . MAIN_DB_PREFIX . "smartauth_logs");
        $this->assertNotFalse($resql, $this->db->lasterror());
        $this->assertSame(1, $this->logCount());

        return $this->db->fetch_object($resql);
    }

    public function testARefusalKeepsItsReason(): void
    {
        $reply = ['error' => 'Token expired. Please login again.'];
        $this->reply($reply, 401);

        $line = $this->onlyLine();
        $this->assertSame('Token expired. Please login again.', $line->message);
        $this->assertSame('application/json', $line->content_type);
        $this->assertSame(strlen(json_encode($reply, JSON_PRETTY_PRINT)), (int) $line->bytes_sent, 'the size is the JSON actually printed');
    }

    public function testAPlainTextRefusalKeepsItsReason(): void
    {
        $this->reply('Invalid token signature, please login', 401);

        $this->assertSame('Invalid token signature, please login', $this->onlyLine()->message);
    }

    public function testASuccessDoesNotStoreItsPayload(): void
    {
        $payload = ['label' => 'confidential report', 'id' => 4];
        RouteController::insertLogs(5, 200, $payload, 1);

        $line = $this->onlyLine();
        $this->assertNull($line->message);
        $this->assertSame(strlen(json_encode($payload, JSON_PRETTY_PRINT)), (int) $line->bytes_sent);
    }

    public function testALongReasonIsCut(): void
    {
        RouteController::insertLogs(5, 500, str_repeat('é', 300), 1);

        $this->assertSame(255, mb_strlen($this->onlyLine()->message, 'UTF-8'));
    }

    public function testALoginLineCarriesTheSessionItIssued(): void
    {
        RouteController::noteIssuedSession(77, 12);
        RouteController::insertLogs(null, 200, ['access_token' => 'x'], 1);

        $line = $this->onlyLine();
        $this->assertSame(77, (int) $line->fk_key);
        $this->assertSame(12, (int) $line->fk_user);
    }

    public function testAnAuthenticatedLineCarriesItsUser(): void
    {
        RouteController::insertLogs(5, 200, [], 1, '', ['user_id' => 3]);

        $line = $this->onlyLine();
        $this->assertSame(5, (int) $line->fk_key);
        $this->assertSame(3, (int) $line->fk_user);
    }

    public function testAFileLineCarriesItsTypeAndSize(): void
    {
        RouteController::insertLogs(5, 200, 'photo.jpg', 1, '', ['user_id' => 3, 'content_type' => 'image/jpeg', 'bytes' => 2048000]);

        $line = $this->onlyLine();
        $this->assertSame('image/jpeg', $line->content_type);
        $this->assertSame(2048000, (int) $line->bytes_sent);
        $this->assertNull($line->message);
    }

    public function testTheFormerTableShapeIsStillLogged(): void
    {
        // Files updated, module not reactivated: no fk_user nor message yet.
        $table = MAIN_DB_PREFIX . 'smartauth_logs';
        $this->assertNotFalse($this->db->query('DROP INDEX idx_smartauth_logs_fk_user'), $this->db->lasterror());
        $this->assertNotFalse($this->db->query('ALTER TABLE ' . $table . ' DROP COLUMN fk_user'), $this->db->lasterror());
        $this->assertNotFalse($this->db->query('ALTER TABLE ' . $table . ' DROP COLUMN message'), $this->db->lasterror());

        try {
            RouteController::insertLogs(5, 401, 'Token revoked', 1, '', ['user_id' => 3]);

            $resql = $this->db->query('SELECT http_status FROM ' . $table);
            $this->assertNotFalse($resql, $this->db->lasterror());
            $this->assertSame(1, $this->logCount(), 'the line is written in the former shape');
            $this->assertSame(401, (int) $this->db->fetch_object($resql)->http_status);
        } finally {
            $this->db->query('ALTER TABLE ' . $table . ' ADD COLUMN fk_user INTEGER NULL DEFAULT NULL');
            $this->db->query('ALTER TABLE ' . $table . ' ADD COLUMN message VARCHAR(255) NULL DEFAULT NULL');
            $this->db->query('CREATE INDEX idx_smartauth_logs_fk_user ON ' . $table . ' (fk_user)');
        }
    }
}
