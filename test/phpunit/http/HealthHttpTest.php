<?php

namespace SmartAuth\Tests\Http;

/**
 * Public health probe of the PWAs (issue #1): GET and HEAD on /health answer
 * 204 without body and without any token, are never cached, and leave no
 * entry in llx_smartauth_logs even when the request log is on, since a PWA
 * calls it every minute.
 *
 * @requires PHP >= 8.2
 * @covers \SmartAuth\Api\RouteController
 */
class HealthHttpTest extends ApiHttpTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // Request log on, as on an instance that collects it
        $this->pdo()->exec("DELETE FROM llx_const WHERE name = 'SMARTAUTH_COLLECT_LOGS'");
        $this->pdo()->exec("INSERT INTO llx_const (name, entity, value, type, visible) VALUES ('SMARTAUTH_COLLECT_LOGS', 1, '1', 'chaine', 0)");
    }

    protected function tearDown(): void
    {
        $this->pdo()->exec("DELETE FROM llx_const WHERE name = 'SMARTAUTH_COLLECT_LOGS'");
        parent::tearDown();
    }

    public function testGetAnswers204WithoutBodyNorToken(): void
    {
        $response = $this->get('/health');

        $this->assertSame(204, $response['statusCode'], 'Body: ' . substr($response['body'], 0, 400));
        $this->assertSame('', $response['body']);
        $this->assertSame('no-store', $response['headers']['cache-control'] ?? null);
    }

    public function testHeadAnswers204(): void
    {
        $response = $this->request('HEAD', '/health');

        $this->assertSame(204, $response['statusCode']);
        $this->assertSame('', $response['body']);
    }

    public function testOtherMethodsAnswer405WithAllow(): void
    {
        $response = $this->post('/health');

        $this->assertSame(405, $response['statusCode']);
        $this->assertSame('GET, HEAD', $response['headers']['allow'] ?? null);
    }

    public function testProbeLeavesNoRequestLog(): void
    {
        $before = $this->countRows('SELECT COUNT(*) FROM llx_smartauth_logs');

        // Control: an ordinary refused request is logged, so the log is on
        $this->get('/objects/thirdparty');
        $afterControl = $this->countRows('SELECT COUNT(*) FROM llx_smartauth_logs');
        $this->assertGreaterThan($before, $afterControl, 'The request log is not on: the check below would prove nothing');

        $this->get('/health');
        $this->request('HEAD', '/health');

        $this->assertSame($afterControl, $this->countRows('SELECT COUNT(*) FROM llx_smartauth_logs'));
    }
}
