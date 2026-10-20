<?php

namespace SmartAuth\Tests\Http;

/**
 * A SmartMaker module stays enabled when the activation of SmartAuth, its
 * dependency, fails: its API then reaches SmartAuth on a database without the
 * llx_smartauth_* tables (issue #2). The router answers an explicit 503
 * instead of failing on the first missing table.
 *
 * @requires PHP >= 8.2
 * @covers \SmartAuth\Api\RouteController
 */
class ModuleDisabledHttpTest extends ApiHttpTestCase
{
    /** @var array<int,array<string,mixed>> Rows of MAIN_MODULE_SMARTAUTH taken out by a test */
    private $removedConst = array();

    protected function tearDown(): void
    {
        $insert = $this->pdo()->prepare('INSERT INTO llx_const (name, entity, value, type, visible, note) VALUES (?, ?, ?, ?, ?, ?)');
        foreach ($this->removedConst as $row) {
            $insert->execute(array($row['name'], $row['entity'], $row['value'], $row['type'], $row['visible'], $row['note']));
        }
        $this->removedConst = array();
        parent::tearDown();
    }

    public function testApiAnswers503WhenTheModuleIsNotEnabled(): void
    {
        // Control: module enabled, a protected route without token is refused by the auth layer
        $this->assertSame(401, $this->get('/objects/thirdparty')['statusCode']);

        $this->disableModule();
        $response = $this->get('/objects/thirdparty');

        $this->assertSame(503, $response['statusCode'], 'Body: ' . substr($response['body'], 0, 400));
        $this->assertStringContainsString('SmartAuth module is not enabled', (string) $response['json']);
    }

    public function testLoginAnswers503WhenTheModuleIsNotEnabled(): void
    {
        $this->disableModule();
        $response = $this->request('POST', '/login', array(), array('Content-Type' => 'application/json'));

        $this->assertSame(503, $response['statusCode'], 'Body: ' . substr($response['body'], 0, 400));
    }

    /**
     * The health probe tells a PWA whether the API can serve it: not when
     * SmartAuth is off, even though the web server answers.
     */
    public function testHealthAnswers503WhenTheModuleIsNotEnabled(): void
    {
        $this->assertSame(204, $this->get('/health')['statusCode']);

        $this->disableModule();

        $this->assertSame(503, $this->get('/health')['statusCode']);
    }

    /**
     * What a refused or missing activation leaves: no MAIN_MODULE_SMARTAUTH.
     */
    private function disableModule(): void
    {
        $rows = $this->pdo()->query("SELECT name, entity, value, type, visible, note FROM llx_const WHERE name = 'MAIN_MODULE_SMARTAUTH'")->fetchAll(\PDO::FETCH_ASSOC);
        $this->assertNotEmpty($rows, 'MAIN_MODULE_SMARTAUTH should exist on the deployed test database');
        $this->removedConst = $rows;
        $this->pdo()->exec("DELETE FROM llx_const WHERE name = 'MAIN_MODULE_SMARTAUTH'");
    }
}
