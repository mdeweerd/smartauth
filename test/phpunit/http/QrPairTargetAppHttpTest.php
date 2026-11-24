<?php

namespace SmartAuth\Tests\Http;

/**
 * The QR card of the SmartAuth tab opens the application named by ?app=
 * (its <MODULE>_PWA_URL), shows where it leads, and keeps ?app= through the
 * generate round trip. An app that is not an enabled module falls back to
 * SMARTAUTH_PWA_URL.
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
class QrPairTargetAppHttpTest extends SmartAuthSessionTestCase
{
    private const TAB_URL = '/custom/smartauth/user_tab.php?id=1';

    /** The user module is always enabled: it stands for any module with a PWA */
    private const CONSTS = ['SMARTAUTH_PWA_URL' => 'https://apps.example.org', 'USER_PWA_URL' => 'https://todo.example.org/'];

    /** @var array<int,array<string,mixed>> Rows of the constants before the test */
    private array $savedConst = [];

    protected function setUp(): void
    {
        parent::setUp();
        $pdo = self::databaseHandle();
        $names = "'" . implode("','", array_keys(self::CONSTS)) . "'";
        $this->savedConst = $pdo->query("SELECT name, entity, value, type, visible FROM llx_const WHERE name IN ($names)")->fetchAll(\PDO::FETCH_ASSOC);
        $pdo->exec("DELETE FROM llx_const WHERE name IN ($names)");
        $insert = $pdo->prepare("INSERT INTO llx_const (name, entity, value, type, visible) VALUES (?, 1, ?, 'chaine', 0)");
        foreach (self::CONSTS as $name => $value) {
            $insert->execute([$name, $value]);
        }
    }

    protected function tearDown(): void
    {
        $pdo = self::databaseHandle();
        $names = "'" . implode("','", array_keys(self::CONSTS)) . "'";
        $pdo->exec("DELETE FROM llx_const WHERE name IN ($names)");
        $insert = $pdo->prepare('INSERT INTO llx_const (name, entity, value, type, visible) VALUES (?, ?, ?, ?, ?)');
        foreach ($this->savedConst as $row) {
            $insert->execute([$row['name'], $row['entity'], $row['value'], $row['type'], $row['visible']]);
        }
        parent::tearDown();
    }

    public function testCardOpensTheApplicationOfTheNamedModule(): void
    {
        $response = $this->get(self::TAB_URL . '&app=user');
        $this->assertSame(200, $response['statusCode']);
        preg_match('/id="smartauth-qrpair-target"[^>]*>([^<]*)</', $response['body'], $target);
        $this->assertStringContainsString('todo.example.org', $target[1] ?? '(no target line)', 'The card must show the host the QR code opens');
        $this->assertMatchesRegularExpression('/id="smartauth-qrpair-genform"[^>]*action="[^"]*user_tab\.php\?id=1&amp;app=user"/', $response['body'], 'The generate form must keep ?app=');
    }

    public function testCardFallsBackToTheDefaultApplication(): void
    {
        foreach (['', '&app=notamodule'] as $param) {
            $body = $this->get(self::TAB_URL . $param)['body'];
            $this->assertMatchesRegularExpression('/id="smartauth-qrpair-target"[^>]*>[^<]*apps\.example\.org/', $body, 'app' . $param);
            $this->assertStringNotContainsString('todo.example.org', $body, 'app' . $param);
        }
    }

    public function testGenerateRedirectKeepsTheApplication(): void
    {
        $page = $this->get(self::TAB_URL . '&app=user')['body'];
        $this->assertSame(1, preg_match('/id="smartauth-qrpair-genform".*?name="token" value="([^"]+)"/s', $page, $m), 'Generate form token not found');

        $response = self::requestAs(self::adminLogin(), 'POST', self::TAB_URL . '&app=user', ['action' => 'qrpairgenerate', 'id' => '1', 'token' => $m[1]]);
        $this->assertSame(303, $response['statusCode'], substr($response['body'], 0, 500));
        $this->assertStringEndsWith('user_tab.php?id=1&app=user', (string) ($response['headers']['location'] ?? ''));
    }
}
