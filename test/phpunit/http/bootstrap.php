<?php

/**
 * Bootstrap for HTTP functional tests
 */

// Load composer autoload
require_once dirname(__DIR__, 3) . '/vendor/autoload.php';

// Private temp dir for this run, removed when PHPUnit exits. Must come before
// any sys_get_temp_dir() call: PHP caches the value on first use.
$testTmpDir = (getenv('TMPDIR') ?: '/tmp') . '/smartauth-phpunit-' . getmypid();
if (!is_dir($testTmpDir) && !mkdir($testTmpDir, 0700, true)) {
    throw new RuntimeException('Cannot create private temp dir ' . $testTmpDir);
}
putenv('TMPDIR=' . $testTmpDir);
$_ENV['TMPDIR'] = $testTmpDir;
$testTmpOwner = getmypid();
register_shutdown_function(static function () use ($testTmpDir, $testTmpOwner): void {
    if (getmypid() !== $testTmpOwner) {
        return; // forked child: the parent removes the dir
    }
    exec('rm -rf ' . escapeshellarg($testTmpDir), $out, $rc);
    if ($rc !== 0 || is_dir($testTmpDir)) {
        fwrite(STDERR, "bootstrap: cannot remove $testTmpDir (rm exit $rc)\n");
    }
});

// Load the base classes: PSR-4 maps SmartAuth\Tests\Http\ to test/phpunit/Http/,
// which does not match this lowercase directory, so they are required by hand.
require_once __DIR__ . '/HttpTestCase.php';
require_once __DIR__ . '/DolibarrPageTestCase.php';
