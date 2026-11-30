<?php

namespace SmartAuth\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Unix modes of the distributed archive (capdoc:RELEASE.md, pitfall 2).
 *
 * Left to libzip, every directory of the archive is stored as 0777 and every
 * file with the mode of its temporary copy, that is the umask of whoever
 * builds: unzip applies them on the client. Under umask 077 the archive
 * itself is unreadable by the colleague who checks or publishes it.
 *
 * build/buildzip.php runs for real, under the most restrictive umask, on a
 * small module of its own: the real one ships vendor/, too heavy to copy on
 * every run.
 *
 * Copyright (c) 2026 Eric Seigne <eric.seigne@cap-rel.fr>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Affero General Public License as
 * published by the Free Software Foundation, either version 3 of the
 * License, or (at your option) any later version.
 */
class BuildZipPermissionsTest extends TestCase
{
    /** @var string Module the script packages */
    private $module = '';

    /** @var string Directory the archive is written to */
    private $target = '';

    protected function setUp(): void
    {
        if (!class_exists('ZipArchive')) {
            $this->markTestSkipped('the zip extension is required to build the archive');
        }
        $base = sys_get_temp_dir() . '/sa-buildzip-perms-' . getmypid() . '-' . uniqid();
        $this->module = $base . '/module';
        $this->target = $base . '/target';
        $this->assertTrue(mkdir($this->module . '/core/modules', 0700, true));
        $this->assertTrue(mkdir($this->module . '/class', 0700, true));
        $this->assertTrue(mkdir($this->target, 0700, true));
        file_put_contents($this->module . '/core/modules/modZipprobe.class.php', "<?php\nclass modZipprobe\n{\n\tpublic function __construct()\n\t{\n\t\t\$this->version = '1.2.3';\n\t}\n}\n");
        file_put_contents($this->module . '/class/probe.class.php', "<?php\n");
        file_put_contents($this->module . '/ChangeLog.md', "# probe\n");
    }

    protected function tearDown(): void
    {
        self::removeTree(dirname($this->module));
    }

    private static function removeTree(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (array_diff((array) scandir($dir), array('.', '..')) as $entry) {
            $path = $dir . '/' . $entry;
            is_dir($path) ? self::removeTree($path) : @unlink($path);
        }
        @rmdir($dir);
    }

    /**
     * Build the archive of the probe module under umask 077.
     *
     * @return string Path of the archive
     */
    private function buildUnderStrictUmask(): string
    {
        $script = dirname(__DIR__, 3) . '/build/buildzip.php';
        $command = 'umask 077 && TMPDIR=' . escapeshellarg($this->target) . ' '
            . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script) . ' 2>&1';
        $process = proc_open($command, array(1 => array('pipe', 'w')), $pipes, $this->module);
        $this->assertIsResource($process);
        $output = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $status = proc_close($process);

        $this->assertSame(0, $status, "buildzip.php failed:\n" . $output);
        $archive = $this->target . '/module_zipprobe-1.2.3.zip';
        $this->assertFileExists($archive, "no archive built:\n" . $output);

        return $archive;
    }

    public function testEveryEntryAndTheArchiveHaveFixedModesWhateverTheUmask(): void
    {
        $archive = $this->buildUnderStrictUmask();

        clearstatcache();
        $this->assertSame('644', decoct(fileperms($archive) & 0777), 'the archive must be readable by everyone');

        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($archive) === true);
        $directories = 0;
        $files = 0;
        $wrong = array();
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = (string) $zip->getNameIndex($i);
            $opsys = 0;
            $attributes = 0;
            $this->assertTrue($zip->getExternalAttributesIndex($i, $opsys, $attributes));
            $mode = ($attributes >> 16) & 0177777;
            $isDirectory = substr($name, -1) === '/';
            $expected = $isDirectory ? 040755 : 0100644;
            if ($opsys !== \ZipArchive::OPSYS_UNIX || $mode !== $expected) {
                $wrong[] = $name . ' ' . decoct($mode);
            }
            $isDirectory ? $directories++ : $files++;
        }
        $zip->close();

        $this->assertGreaterThan(0, $directories);
        $this->assertGreaterThan(0, $files);
        $this->assertSame(array(), $wrong, 'directories 755 and files 644, never world writable nor unreadable');
    }
}
