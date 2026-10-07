<?php

namespace SmartAuth\Tests\Unit;

require_once dirname(__DIR__, 3) . '/api/ContentDisposition.php';

use PHPUnit\Framework\TestCase;
use SmartAuth\Api\ContentDisposition;

/**
 * A file name put raw between quotes in Content-Disposition lets a quote end
 * the parameter, and a CR/LF start another header.
 *
 * @covers \SmartAuth\Api\ContentDisposition
 */
class ContentDispositionTest extends TestCase
{
    public function testQuotesAndLineBreaksCannotEscapeTheParameter(): void
    {
        $header = ContentDisposition::attachment("a\"b\r\nX-Evil: 1.pdf");

        $this->assertStringNotContainsString("\r", $header);
        $this->assertStringNotContainsString("\n", $header);
        $this->assertSame(1, preg_match('/^attachment; filename="([^"\\\\]*)"; filename\*=UTF-8\'\'(\S+)$/', $header), $header);
    }

    public function testNonAsciiNamesKeepTheirUtf8Form(): void
    {
        $header = ContentDisposition::attachment('relevé été.pdf');

        $this->assertStringContainsString("filename*=UTF-8''relev%C3%A9%20%C3%A9t%C3%A9.pdf", $header);
        $this->assertStringContainsString('filename="relev_ _t_.pdf"', $header);
    }

    public function testDirectoryPartsAreDropped(): void
    {
        $this->assertStringContainsString('filename="passwd"', ContentDisposition::attachment('../../etc/passwd'));
    }

    public function testDownloadControllersUseTheHelper(): void
    {
        $root = dirname(__DIR__, 3);
        foreach (array('api/SmartTempFileController.php', 'api/SmartFileController.php', 'api/ObjectDocumentController.php') as $file) {
            $src = (string) file_get_contents($root . '/' . $file);
            $this->assertDoesNotMatchRegularExpression('/filename="\' \. \$/', $src, $file . ' builds Content-Disposition by hand');
        }
    }
}
