<?php

namespace SmartAuth\Tests\Unit\OAuth2;

require_once dirname(__DIR__, 4) . '/api/OAuth2/SecureContext.php';

use PHPUnit\Framework\TestCase;
use SmartAuth\Api\OAuth2\SecureContext;

/**
 * One rule decides whether the request came over TLS, for every cookie the
 * module sets. There were three copies with different rules, and a fourth
 * page (registration) that ignored a TLS-terminating proxy altogether.
 *
 * @covers \SmartAuth\Api\OAuth2\SecureContext
 */
class SecureContextTest extends TestCase
{
    /** @var array<string,mixed> */
    private $savedServer = array();

    protected function setUp(): void
    {
        $this->savedServer = $_SERVER;
        unset($_SERVER['HTTPS'], $_SERVER['SERVER_PORT'], $_SERVER['HTTP_X_FORWARDED_PROTO'], $_SERVER['REMOTE_ADDR']);
    }

    protected function tearDown(): void
    {
        $_SERVER = $this->savedServer;
    }

    public function testPlainHttpIsNotSecure(): void
    {
        $_SERVER['SERVER_PORT'] = 80;
        $_SERVER['REMOTE_ADDR'] = '203.0.113.5';

        $this->assertFalse(SecureContext::isSecure());
    }

    public function testDirectTlsIsSecure(): void
    {
        $_SERVER['HTTPS'] = 'on';

        $this->assertTrue(SecureContext::isSecure());
    }

    public function testForwardedProtoFromALocalProxyIsSecure(): void
    {
        $_SERVER['HTTP_X_FORWARDED_PROTO'] = 'https';
        $_SERVER['REMOTE_ADDR'] = '10.0.0.2';

        $this->assertTrue(SecureContext::isSecure());
    }

    public function testForwardedProtoFromAnyClientIsIgnored(): void
    {
        $_SERVER['HTTP_X_FORWARDED_PROTO'] = 'https';
        $_SERVER['REMOTE_ADDR'] = '203.0.113.5';

        $this->assertFalse(SecureContext::isSecure());
    }

    public function testNoCopyOfTheRuleRemains(): void
    {
        $root = dirname(__DIR__, 4);
        foreach (array('api/OAuth2/LoginController.php', 'api/OAuth2/AuthorizationController.php', 'api/OAuth2/SessionManager.php', 'api/Account/RegisterController.php', 'api/Account/AccountController.php') as $file) {
            $src = (string) file_get_contents($root . '/' . $file);
            $this->assertStringNotContainsString("\$_SERVER['HTTPS']", $src, $file . ' decides on its own whether the request is secure');
        }
    }
}
