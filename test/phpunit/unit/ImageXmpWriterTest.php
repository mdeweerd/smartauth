<?php

namespace SmartAuth\Tests\Unit;

use PHPUnit\Framework\TestCase;
use SmartAuth\Api\ImageXmpWriter;

/**
 * Unit tests for the pure-PHP XMP writer (JPEG, WebP, PNG).
 *
 * @covers \SmartAuth\Api\ImageXmpWriter
 */
class ImageXmpWriterTest extends TestCase
{
    // 2x2 images produced by ImageMagick / cwebp (metadata stripped).
    const JPEG = '/9j/4AAQSkZJRgABAQAAAQABAAD/2wBDAAMCAgICAgMCAgIDAwMDBAYEBAQEBAgGBgUGCQgKCgkICQkKDA8MCgsOCwkJDRENDg8QEBEQCgwSExIQEw8QEBD/2wBDAQMDAwQDBAgEBAgQCwkLEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBD/wAARCAACAAIDAREAAhEBAxEB/8QAFAABAAAAAAAAAAAAAAAAAAAAB//EABQQAQAAAAAAAAAAAAAAAAAAAAD/xAAVAQEBAAAAAAAAAAAAAAAAAAAHCP/EABQRAQAAAAAAAAAAAAAAAAAAAAD/2gAMAwEAAhEDEQA/AC9UAkf/2Q==';
    const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAIAAAACAQMAAABIeJ9nAAAAA1BMVEUzZswgIiSpAAAADElEQVQI12NgYGAAAAAEAAEnNCcKAAAAAElFTkSuQmCC';
    const WEBP_LOSSY = 'UklGRjoAAABXRUJQVlA4IC4AAADQAQCdASoCAAIAAUAmJaACdLoB+AADsAD+7nZ//q0PlofLQ/c+/+QWlct3YAAA';
    const WEBP_LOSSLESS_ALPHA = 'UklGRhwAAABXRUJQVlA4TA8AAAAvAUAAEAcQ/Y8CBiKi/wEA';

    const METADATA = [
        'title' => 'Façade nord',
        'description' => 'Fissure <angle> & "joint"',
        'keywords' => ['chantier', ' béton ', 'chantier', ''],
    ];

    /** @var string */
    private $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/smartauth-xmp-test-' . bin2hex(random_bytes(4));
        mkdir($this->tempDir, 0700, true);
    }

    protected function tearDown(): void
    {
        foreach ((array) glob($this->tempDir . '/*') as $file) {
            @unlink((string) $file);
        }
        @rmdir($this->tempDir);
    }

    private static function fixture(string $const): string
    {
        return (string) base64_decode(constant(self::class . '::' . $const));
    }

    private function packet(): string
    {
        return (string) ImageXmpWriter::buildPacket(self::METADATA);
    }

    /**
     * @return list<array{fourcc: string, data: string}>
     */
    private static function riffChunks(string $bytes): array
    {
        $chunks = [];
        $offset = 12;
        while ($offset + 8 <= strlen($bytes)) {
            $size = unpack('V', substr($bytes, $offset + 4, 4))[1];
            $chunks[] = ['fourcc' => substr($bytes, $offset, 4), 'data' => substr($bytes, $offset + 8, $size)];
            $offset += 8 + $size + ($size % 2);
        }
        return $chunks;
    }

    /**
     * @return list<array{type: string, data: string, crc: int}>
     */
    private static function pngChunks(string $bytes): array
    {
        $chunks = [];
        $offset = 8;
        while ($offset + 12 <= strlen($bytes)) {
            $length = unpack('N', substr($bytes, $offset, 4))[1];
            $chunks[] = [
                'type' => substr($bytes, $offset + 4, 4),
                'data' => substr($bytes, $offset + 8, $length),
                'crc' => unpack('N', substr($bytes, $offset + 8 + $length, 4))[1],
            ];
            $offset += 12 + $length;
        }
        return $chunks;
    }

    public function testPacketCarriesDublinCoreProperties(): void
    {
        $packet = $this->packet();
        $this->assertStringContainsString('<dc:title><rdf:Alt><rdf:li xml:lang="x-default">Façade nord</rdf:li></rdf:Alt></dc:title>', $packet);
        $this->assertStringContainsString('Fissure &lt;angle&gt; &amp; &quot;joint&quot;', $packet);
        $this->assertStringContainsString('<dc:subject><rdf:Bag><rdf:li>chantier</rdf:li><rdf:li>béton</rdf:li></rdf:Bag></dc:subject>', $packet);
        $this->assertStringStartsWith('<?xpacket begin=""', $packet);
        $this->assertStringEndsWith('<?xpacket end="w"?>', $packet);
    }

    public function testPacketIsNullWhenThereIsNothingToWrite(): void
    {
        $this->assertNull(ImageXmpWriter::buildPacket([]));
        $this->assertNull(ImageXmpWriter::buildPacket(['title' => ' ', 'keywords' => ['', null]]));
    }

    public function testPacketDropsInvalidUtf8AndForbiddenCharacters(): void
    {
        $this->assertNull(ImageXmpWriter::buildPacket(['title' => "Fa\xe7ade"]));
        $this->assertStringContainsString('>abc<', (string) ImageXmpWriter::buildPacket(['title' => "a\x01b\x08c"]));
    }

    public function testJpegGetsAnApp1SegmentAfterJfif(): void
    {
        $jpeg = self::fixture('JPEG');
        $out = (string) ImageXmpWriter::embed($jpeg, $this->packet());

        $app0End = 4 + unpack('n', substr($jpeg, 4, 2))[1];
        $this->assertSame("\xff\xe1", substr($out, $app0End, 2));
        $this->assertSame("http://ns.adobe.com/xap/1.0/\0", substr($out, $app0End + 4, 29));
        $segmentLength = unpack('n', substr($out, $app0End + 2, 2))[1];
        $this->assertSame($this->packet(), substr($out, $app0End + 33, $segmentLength - 31));
        $this->assertSame(substr($jpeg, $app0End), substr($out, $app0End + 2 + $segmentLength));
    }

    public function testJpegXmpIsReplacedNotDuplicated(): void
    {
        $once = (string) ImageXmpWriter::embed(self::fixture('JPEG'), (string) ImageXmpWriter::buildPacket(['title' => 'Ancien']));
        $twice = (string) ImageXmpWriter::embed($once, $this->packet());
        $this->assertSame(1, substr_count($twice, '<x:xmpmeta'));
        $this->assertStringNotContainsString('Ancien', $twice);
        $this->assertSame(ImageXmpWriter::embed(self::fixture('JPEG'), $this->packet()), $twice);
    }

    public function testJpegRefusesAnOversizedPacketOrATruncatedFile(): void
    {
        $this->assertNull(ImageXmpWriter::embed(self::fixture('JPEG'), str_repeat('x', 70000)));
        $this->assertNull(ImageXmpWriter::embed(substr(self::fixture('JPEG'), 0, 30), $this->packet()));
    }

    public function testLossyWebpIsPromotedToTheExtendedFormat(): void
    {
        $out = (string) ImageXmpWriter::embed(self::fixture('WEBP_LOSSY'), $this->packet());
        $this->assertSame(strlen($out) - 8, unpack('V', substr($out, 4, 4))[1]);
        $chunks = self::riffChunks($out);
        $this->assertSame(['VP8X', 'VP8 ', 'XMP '], array_column($chunks, 'fourcc'));
        $this->assertSame(0x04, ord($chunks[0]['data'][0]));
        // Canvas 2x2, stored minus one on 24 bits.
        $this->assertSame("\x01\x00\x00\x01\x00\x00", substr($chunks[0]['data'], 4, 6));
        $this->assertSame(self::riffChunks(self::fixture('WEBP_LOSSY'))[0]['data'], $chunks[1]['data']);
        $this->assertSame($this->packet(), $chunks[2]['data']);
    }

    public function testLosslessWebpKeepsItsAlphaFlag(): void
    {
        $chunks = self::riffChunks((string) ImageXmpWriter::embed(self::fixture('WEBP_LOSSLESS_ALPHA'), $this->packet()));
        $this->assertSame(['VP8X', 'VP8L', 'XMP '], array_column($chunks, 'fourcc'));
        $this->assertSame(0x04 | 0x10, ord($chunks[0]['data'][0]));
    }

    public function testExtendedWebpXmpIsReplaced(): void
    {
        $once = (string) ImageXmpWriter::embed(self::fixture('WEBP_LOSSY'), (string) ImageXmpWriter::buildPacket(['title' => 'Ancien']));
        $twice = (string) ImageXmpWriter::embed($once, $this->packet());
        $chunks = self::riffChunks($twice);
        $this->assertSame(['VP8X', 'VP8 ', 'XMP '], array_column($chunks, 'fourcc'));
        $this->assertSame($this->packet(), $chunks[2]['data']);
        $this->assertSame(strlen($twice) - 8, unpack('V', substr($twice, 4, 4))[1]);
    }

    public function testPngGetsAValidItxtChunkAfterIhdr(): void
    {
        $chunks = self::pngChunks((string) ImageXmpWriter::embed(self::fixture('PNG'), $this->packet()));
        $this->assertSame('IHDR', $chunks[0]['type']);
        $this->assertSame('iTXt', $chunks[1]['type']);
        $this->assertSame(crc32('iTXt' . $chunks[1]['data']), $chunks[1]['crc']);
        $this->assertSame("XML:com.adobe.xmp\0\0\0\0\0" . $this->packet(), $chunks[1]['data']);

        $twice = (string) ImageXmpWriter::embed(
            (string) ImageXmpWriter::embed(self::fixture('PNG'), (string) ImageXmpWriter::buildPacket(['title' => 'Ancien'])),
            $this->packet()
        );
        $this->assertCount(1, array_filter(self::pngChunks($twice), function ($chunk) {
            return $chunk['type'] === 'iTXt';
        }));
    }

    public function testUnsupportedFormatIsRefused(): void
    {
        $this->assertNull(ImageXmpWriter::embed('GIF89a.......', $this->packet()));
    }

    public function testWriteFileTagsInPlaceAndKeepsPermissions(): void
    {
        $path = $this->tempDir . '/facade.webp';
        file_put_contents($path, self::fixture('WEBP_LOSSY'));
        chmod($path, 0640);

        $this->assertTrue(ImageXmpWriter::writeFile($path, self::METADATA));
        $this->assertSame(ImageXmpWriter::embed(self::fixture('WEBP_LOSSY'), $this->packet()), file_get_contents($path));
        $this->assertSame(0640, fileperms($path) & 0777);
        $this->assertSame([$path], glob($this->tempDir . '/*'));

        // Editing the caption later rewrites the same block.
        $this->assertTrue(ImageXmpWriter::writeFile($path, ['title' => 'Nouveau titre']));
        $this->assertSame(1, substr_count((string) file_get_contents($path), '<x:xmpmeta'));
        $this->assertStringContainsString('Nouveau titre', (string) file_get_contents($path));
    }

    public function testWriteFileLeavesUntouchedWhatItCannotTag(): void
    {
        $path = $this->tempDir . '/notice.pdf';
        file_put_contents($path, '%PDF-1.4');
        $this->assertFalse(ImageXmpWriter::writeFile($path, self::METADATA));
        $this->assertSame('%PDF-1.4', file_get_contents($path));
        $this->assertFalse(ImageXmpWriter::writeFile($this->tempDir . '/missing.jpg', self::METADATA));
        $this->assertFalse(ImageXmpWriter::writeFile($path, ['title' => '']));
    }
}
