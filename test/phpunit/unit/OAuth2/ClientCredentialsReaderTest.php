<?php

namespace SmartAuth\Tests\Unit\OAuth2;

require_once dirname(__DIR__, 4) . '/api/OAuth2/ClientCredentialsReader.php';

use PHPUnit\Framework\TestCase;
use SmartAuth\Api\OAuth2\ClientCredentialsReader;

/**
 * @covers \SmartAuth\Api\OAuth2\ClientCredentialsReader
 */
class ClientCredentialsReaderTest extends TestCase
{
    protected function setUp(): void
    {
        unset($_SERVER['PHP_AUTH_USER'], $_SERVER['PHP_AUTH_PW'], $_SERVER['HTTP_AUTHORIZATION']);
    }

    protected function tearDown(): void
    {
        unset($_SERVER['PHP_AUTH_USER'], $_SERVER['PHP_AUTH_PW'], $_SERVER['HTTP_AUTHORIZATION']);
    }

    public function testBasicAuthorizationHeader(): void
    {
        $_SERVER['HTTP_AUTHORIZATION'] = 'Basic ' . base64_encode('client_id:client_secret');
        $result = ClientCredentialsReader::read([]);
        $this->assertSame('client_id', $result['client_id']);
        $this->assertSame('client_secret', $result['client_secret']);
        $this->assertNull($result['error']);
    }

    public function testPhpAuthUser(): void
    {
        $_SERVER['PHP_AUTH_USER'] = 'php_client';
        $_SERVER['PHP_AUTH_PW'] = 'php_secret';
        $result = ClientCredentialsReader::read([]);
        $this->assertSame('php_client', $result['client_id']);
        $this->assertSame('php_secret', $result['client_secret']);
    }

    public function testFormBody(): void
    {
        $result = ClientCredentialsReader::read(['client_id' => 'post_client', 'client_secret' => 'post_secret']);
        $this->assertSame('post_client', $result['client_id']);
        $this->assertSame('post_secret', $result['client_secret']);
        $this->assertNull($result['error']);
    }

    public function testUrlEncodedBasicCredentials(): void
    {
        $_SERVER['HTTP_AUTHORIZATION'] = 'Basic ' . base64_encode('client%40example.com:secret%2Fvalue');
        $result = ClientCredentialsReader::read([]);
        $this->assertSame('client@example.com', $result['client_id']);
        $this->assertSame('secret/value', $result['client_secret']);
    }

    public function testNothingProvided(): void
    {
        $result = ClientCredentialsReader::read([]);
        $this->assertNull($result['client_id']);
        $this->assertNull($result['client_secret']);
        $this->assertNull($result['error']);
    }

    public function testBasicWithBodySecretIsAnError(): void
    {
        $_SERVER['HTTP_AUTHORIZATION'] = 'Basic ' . base64_encode('basic_client:basic_secret');
        $result = ClientCredentialsReader::read(['client_secret' => 'post_secret']);
        $this->assertNotNull($result['error']);
        $this->assertNull($result['client_id']);
    }

    public function testBasicWithAnotherBodyClientIdIsAnError(): void
    {
        $_SERVER['HTTP_AUTHORIZATION'] = 'Basic ' . base64_encode('basic_client:basic_secret');
        $this->assertNotNull(ClientCredentialsReader::read(['client_id' => 'post_client'])['error']);
    }

    public function testBasicWithTheSameBodyClientIdIsAccepted(): void
    {
        $_SERVER['HTTP_AUTHORIZATION'] = 'Basic ' . base64_encode('basic_client:basic_secret');
        $result = ClientCredentialsReader::read(['client_id' => 'basic_client']);
        $this->assertNull($result['error']);
        $this->assertSame('basic_secret', $result['client_secret']);
    }
}
