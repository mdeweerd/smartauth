<?php

namespace SmartAuth\Tests\Http;

/**
 * Indicators of the dashboard (index.php), checked on the rendered page
 * against rows seeded with known dates and outcomes.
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
class DashboardHttpTest extends DolibarrPageTestCase
{
    private const DASHBOARD = '/custom/smartauth/index.php';

    /**
     * Shares the port of ListPagesHttpTest and OAuthAdminPagesHttpTest: the
     * page classes run one after the other (capdoc:PORTS.md, smartauth).
     */
    protected static function portOffset(): int
    {
        return 3;
    }

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        self::seedOrRestore(static function (): void {
            $pdo = self::pdo();
            $now = time();

            // 3 tokens created this week, 2 the week before: +50 %
            foreach ([2, 3, 4, 9, 11] as $daysAgo) {
                $tokenId = self::seedToken(1, 1, '10.51.0.1');
                $pdo->exec("UPDATE llx_smartauth_auth SET date_creation = "
                    . $pdo->quote(date('Y-m-d H:i:s', $now - $daysAgo * 86400)) . " WHERE rowid = " . $tokenId);
            }

            // 4 failed logins from 2 addresses, 2 on an account, and 60
            // refreshes of a fleet behind one NAT, which are no failure
            foreach (['198.51.100.7', '198.51.100.7', '198.51.100.7', '203.0.113.9'] as $i => $ip) {
                self::rateLimitRow($ip, 'login_ip', $now - 300 - $i * 60);
            }
            self::rateLimitRow('jdoe', 'login_username', $now - 400);
            self::rateLimitRow('jdoe', 'login_username', $now - 500);
            for ($i = 0; $i < 60; $i++) {
                self::rateLimitRow('192.0.2.50', 'refresh_ip', $now - 30 * $i);
            }

            // Refreshes in the request log: 3 answered, 1 refused
            $tokenId = (int) $pdo->query("SELECT MIN(rowid) FROM llx_smartauth_auth")->fetchColumn();
            foreach (['/refresh' => [200, 200, 401], '/refresh?app=pos' => [200], '/login' => [200, 200]] as $url => $statuses) {
                foreach ($statuses as $status) {
                    $logId = self::seedLog($tokenId, 1, $url);
                    $pdo->exec("UPDATE llx_smartauth_logs SET http_status = " . $status . ", tms = "
                        . $pdo->quote(date('Y-m-d H:i:s', $now - 3600)) . " WHERE rowid = " . $logId);
                }
            }
            self::setLogCollection(true);
        });
    }

    private static function rateLimitRow(string $identifier, string $action, int $time): void
    {
        $pdo = self::pdo();
        $pdo->exec("INSERT INTO llx_smartauth_ratelimit (identifier, action, attempt_time, success) VALUES ("
            . $pdo->quote($identifier) . ", " . $pdo->quote($action) . ", " . $time . ", 0)");
    }

    private static function setLogCollection(bool $on): void
    {
        $pdo = self::pdo();
        $pdo->exec("DELETE FROM llx_const WHERE name = 'SMARTAUTH_COLLECT_LOGS'");
        if ($on) {
            $pdo->exec("INSERT INTO llx_const (name, entity, value, type, visible) VALUES ('SMARTAUTH_COLLECT_LOGS', 1, '1', 'chaine', 0)");
        }
    }

    private function dashboard(): string
    {
        $response = $this->get(self::DASHBOARD);
        $this->assertSame(200, $response['status'], 'the dashboard did not render');
        $this->assertStringContainsString('info-box-number', $response['body'], 'the dashboard rendered no indicator');
        return $response['body'];
    }

    /**
     * Number shown under the card label $label.
     */
    private function cardNumber(string $body, string $label): string
    {
        $this->assertSame(
            1,
            preg_match('#' . preg_quote($label, '#') . '</span><span class="info-box-number"[^>]*>([^<]*)</span>#', $body, $m),
            'no "' . $label . '" card'
        );
        return $m[1];
    }

    public function testActiveTokensCompareWithThePreviousWeek(): void
    {
        $body = $this->dashboard();

        $this->assertStringContainsString('50%</span> vs previous 7 days', $body, '3 tokens this week against 2 the week before');
    }

    public function testFailedLoginsCountOnlyRefusedLogins(): void
    {
        $body = $this->dashboard();

        $this->assertSame('4', $this->cardNumber($body, 'Failed logins'), 'the refreshes of refresh_ip are no failures');
        $this->assertStringContainsString('24 h, 2 IP address(es)', $body);
    }

    public function testNormalRefreshesRaiseNoAlertAndNoBlock(): void
    {
        $body = $this->dashboard();

        $this->assertStringNotContainsString('Repeated failed logins', $body, '60 refreshes behind one NAT are no attack');
        $this->assertStringNotContainsString('refresh_ip', $body, 'refreshes are listed as blocks');
        $this->assertStringContainsString('198.51.100.7', $body, 'a failed login is missing from the recent blocks');
    }

    public function testRefreshSuccessRateComesFromTheRequestLog(): void
    {
        $body = $this->dashboard();

        $this->assertSame('75.0%', $this->cardNumber($body, 'Refresh success rate'), '3 of the 4 refreshes were answered');
        $this->assertStringContainsString('4 refresh(es) in 24 h', $body);
    }

    public function testRefreshSuccessRateAsksForTheLogWhenItIsNotCollected(): void
    {
        self::setLogCollection(false);
        try {
            $body = $this->dashboard();
        } finally {
            self::setLogCollection(true);
        }

        $this->assertSame('-', $this->cardNumber($body, 'Refresh success rate'), 'no log, no rate: never a 0 %');
        $this->assertStringContainsString('Enable log collection to compute it', $body);
    }
}
