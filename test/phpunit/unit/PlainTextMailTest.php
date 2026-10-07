<?php

namespace SmartAuth\Tests\Unit;

require_once dirname(__DIR__, 3) . '/api/Account/PlainTextMail.php';

use PHPUnit\Framework\TestCase;
use SmartAuth\Api\Account\PlainTextMail;

/**
 * @covers \SmartAuth\Api\Account\PlainTextMail
 */
class PlainTextMailTest extends TestCase
{
    public function testLineBreaksAndControlCharactersBecomeSpaces(): void
    {
        $vars = PlainTextMail::cleanVars([
            'login' => "bob\r\nBcc: x",
            'label' => "a\x00b\tc\u{2028}d",
            'name' => 'Émilie',
            'count' => 3,
        ]);

        $this->assertSame('bob Bcc: x', $vars['login']);
        $this->assertSame('a b c d', $vars['label']);
        $this->assertSame('Émilie', $vars['name']);
        $this->assertSame(3, $vars['count']);
    }

    public function testInvalidUtf8StillLosesItsLineBreaks(): void
    {
        $vars = PlainTextMail::cleanVars(['v' => "\xC3\x28\r\nx"]);
        $this->assertStringNotContainsString("\n", $vars['v']);
    }
}
