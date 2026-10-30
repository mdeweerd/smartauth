<?php

/**
 * Run by RouteCacheTest in a PHP of its own, under -d open_basedir=/ which
 * cannot be lifted once set: prints as JSON the open_basedir warnings that
 * RouteCache::undeclaredRouteModules() raised on a module root holding a
 * plain file.
 */

require dirname(__DIR__) . '/integration-dolibarr/bootstrap.php';

$roots = \SmartAuth\Api\ModulePathHelper::moduleRootDirs();
$plain = $roots[0] . '/smartauth-test-plain-file-' . getmypid() . '.md';
file_put_contents($plain, "not a module\n");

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
}

echo json_encode(array_values(preg_grep('/open_basedir/', $warnings))), "\n";
