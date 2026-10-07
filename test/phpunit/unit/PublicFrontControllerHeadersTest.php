<?php

namespace SmartAuth\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * The OAuth2 portal sends one Content-Security-Policy, the one of
 * public/index.php (with frame-ancestors and form-action). A second policy
 * from the .htaccess would be enforced on top of it.
 *
 * @coversNothing
 */
class PublicFrontControllerHeadersTest extends TestCase
{
    private function read(string $file): string
    {
        return (string) file_get_contents(dirname(__DIR__, 3) . '/public/' . $file);
    }

    public function testHtaccessSendsNoSecondPolicy(): void
    {
        $this->assertStringNotContainsString('Content-Security-Policy', $this->read('.htaccess'));
    }

    public function testNoObsoleteXssAuditorHeader(): void
    {
        $this->assertStringNotContainsString('X-XSS-Protection', $this->read('.htaccess'));
        $this->assertStringNotContainsString('X-XSS-Protection', $this->read('index.php'));
    }

    public function testNoDeprecatedEStrict(): void
    {
        $this->assertStringNotContainsString('E_STRICT', $this->read('index.php'));
    }

    public function testThePortalPolicyKeepsItsFramingAndFormRules(): void
    {
        $index = $this->read('index.php');
        $this->assertStringContainsString("frame-ancestors 'none'", $index);
        $this->assertStringContainsString("form-action 'self'", $index);
    }
}
