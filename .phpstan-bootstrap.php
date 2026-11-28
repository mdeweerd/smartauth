<?php

// Load Composer autoloader to register project classes before stubs
if (file_exists(__DIR__ . '/vendor/autoload.php')) {
    require_once __DIR__ . '/vendor/autoload.php';
}

// Resolve the Dolibarr core checkout the analysis runs against: the
// CI workflows put it next to the module (dolibarr-18/htdocs,
// dolibarr-24/htdocs - see .phpstan.github.neon and
// .phpstan.github-24.neon). Absolute through __DIR__ so the require
// and include paths built from the constant resolve without
// depending on the analyser's working directory. Without a checkout
// the legacy placeholder below stays and the other setups keep their
// current behavior.
$dolibarr_htdocs = '1';
foreach (array('dolibarr-24/htdocs', 'dolibarr-18/htdocs') as $dolibarr_candidate) {
    if (is_dir(__DIR__ . '/' . $dolibarr_candidate)) {
        $dolibarr_htdocs = __DIR__ . '/' . $dolibarr_candidate;
        break;
    }
}

define('DOL_DOCUMENT_ROOT', $dolibarr_htdocs);
define('DOL_DATA_ROOT', '2');
define('DOL_URL_ROOT', '3');
define('DOL_MAIN_URL_ROOT', '3');
define("NOLOGIN", '1');
define("MAIN_DB_PREFIX", '1');

// DOL_VERSION fallback: the Dolibarr 24 checkout defines the
// constant unconditionally in htdocs/version.inc.php and that
// define wins over this bootstrap value (the precedence that let
// the unguarded harness define beat the old '1' placeholder). The
// harness 18 tree defines it only in htdocs/filefunc.inc.php,
// which the scan excludes (.phpstan.github.neon), so without this
// fallback the 18 leg reports the constant as not found. Value of
// the harness tree (18.0.9); the module only reads it.
if (!defined('DOL_VERSION')) {
    define('DOL_VERSION', '18.0.9');
}
