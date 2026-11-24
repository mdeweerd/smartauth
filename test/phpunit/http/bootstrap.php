<?php

/**
 * Bootstrap of the HTTP functional tests (cap-rel/dolibarr-module-tests).
 */

require dirname(__DIR__, 3) . '/vendor/autoload.php';
\CapRel\DolibarrModuleTests\Bootstrap\Bootstrap::http(dirname(__DIR__, 3));

// Base classes of the module: PSR-4 maps SmartAuth\Tests\Http\ to
// test/phpunit/Http/, which does not match this lowercase directory.
require_once __DIR__ . '/ApiHttpTestCase.php';
require_once __DIR__ . '/SmartAuthSessionTestCase.php';
