<?php

/**
 * Run by RouteCacheTest in a PHP of its own, under -d open_basedir=/ which
 * cannot be lifted once set: prints as JSON the open_basedir warnings that
 * RouteCache::undeclaredRouteModules() raised on a module root holding a
 * plain file.
 *
 * Loads the unit bootstrap, never the integration one: a child process
 * booting the integration bootstrap owns its shutdown cleanup, which removes
 * htdocs/custom/smartauth and restores the test database and conf.php under
 * the suite that launched it. The scan only reads $conf, so the module root
 * is a private directory of this process.
 */

require dirname(__DIR__) . '/bootstrap.php';
require_once dirname(__DIR__, 3) . '/api/ModulePathHelper.php';
require_once dirname(__DIR__, 3) . '/api/RouteCache.php';

$root = sys_get_temp_dir() . '/undeclared-route-scan-' . getmypid();
if (!is_dir($root . '/othermodule') && !mkdir($root . '/othermodule', 0700, true)) {
    fwrite(STDERR, "cannot create the module root $root\n");
    exit(1);
}
$plain = $root . '/README.md';
if (file_put_contents($plain, "not a module\n") === false) {
    fwrite(STDERR, "cannot write $plain\n");
    exit(1);
}

global $conf;
$conf = smartauth_test_reset_conf();
$conf->file->dol_document_root['alt0'] = $root;

$warnings = array();
set_error_handler(function (int $level, string $message) use (&$warnings): bool {
    $warnings[] = $message;
    return true;
});

try {
    $ref = new ReflectionMethod(\SmartAuth\Api\RouteCache::class, 'undeclaredRouteModules');
    $ref->setAccessible(true);
    $ref->invoke(null);
} finally {
    restore_error_handler();
    @unlink($plain);
    @rmdir($root . '/othermodule');
    @rmdir($root);
}

if (\SmartAuth\Api\ModulePathHelper::moduleRootDirs() !== array($root)) {
    fwrite(STDERR, "the scan did not run on $root\n");
    exit(1);
}

echo json_encode(array_values(preg_grep('/open_basedir/', $warnings))), "\n";
