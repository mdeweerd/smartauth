<?php

/**
 * PHPUnit bootstrap of the integration tests on a real Dolibarr (SQLite in RAM).
 *
 * cap-rel/dolibarr-module-tests loads Dolibarr, links the module as
 * htdocs/custom/smartauth and activates it through its real init(); what
 * follows is specific to SmartAuth.
 */

require dirname(__DIR__, 3) . '/vendor/autoload.php';
\CapRel\DolibarrModuleTests\Bootstrap\Bootstrap::integration(dirname(__DIR__, 3));

global $conf, $db, $user, $langs;

// Keep a handle on the real Dolibarr globals. The unit suite runs in the same
// process (phpunit-coverage.xml) and several of its tests swap $db for a
// MockDatabase or blank $conf, without putting back what they found.
// DolibarrRealTestCase::setUp() restores these so an integration test never
// inherits that state.
$GLOBALS['smartauth_test_real_db'] = $db;
$GLOBALS['smartauth_test_real_conf'] = $conf;
$GLOBALS['smartauth_test_real_langs'] = $langs;

if (!isset($conf->smartauth)) {
    $conf->smartauth = new stdClass();
}
$conf->smartauth->enabled = 1;
$conf->smartauth->dir_output = DOL_DATA_ROOT . '/smartauth';
$conf->smartauth->dir_temp = DOL_DATA_ROOT . '/smartauth/temp';
if (!is_dir($conf->smartauth->dir_output) && !mkdir($conf->smartauth->dir_output, 0755, true)) {
    throw new RuntimeException('Cannot create ' . $conf->smartauth->dir_output);
}

// Required by JwtKeyHelper::getKey() to auto-detect the module name
dol_include_once('/smartauth/api/RouteCache.php');
\SmartAuth\Api\RouteCache::init('smartauth');

require_once __DIR__ . '/DolibarrRealTestCase.php';
require_once __DIR__ . '/OAuth2/OAuthTestCase.php';
require_once dirname(__DIR__) . '/test_helpers.php';
