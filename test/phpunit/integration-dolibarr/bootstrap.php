<?php

/**
 * PHPUnit Bootstrap for SmartAuth Integration Tests with Real Dolibarr
 *
 * Uses cap-rel/dolibarr-integration-sqlite package for a complete Dolibarr environment
 * Optimized with SQLite in RAM for faster test execution
 */

// Define constant to signal we're running in PHPUnit test environment
// This allows json_reply() to skip exit() calls during tests
if (!defined('PHPUNIT_RUNNING')) {
    define('PHPUNIT_RUNNING', true);
}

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

// Determine RAM disk location (Linux: /dev/shm, macOS: /tmp)
$ramDiskPath = is_dir('/dev/shm') ? '/dev/shm' : sys_get_temp_dir();
$ramDbPath = $ramDiskPath . '/smartauth_test_' . getmypid() . '.sdb';

// Store RAM DB path in global for cleanup
$GLOBALS['SMARTAUTH_RAM_DB_PATH'] = $ramDbPath;

// Reset SQLite database to clean state before running tests
// This ensures tests start with a known state regardless of previous test runs
$projectRoot = dirname(__DIR__, 3);
$sqliteVendorPath = $projectRoot . '/vendor/cap-rel/dolibarr-integration-sqlite';
$originalDbPath = $sqliteVendorPath . '/documents/database_dolibarr.sdb';
$backupDbPath = $sqliteVendorPath . '/documents/database_dolibarr.sdb_save';

// A run killed before its shutdown function leaves database_dolibarr.sdb as a
// symlink to its RAM db: every restore below would write through it into a
// live WAL database and corrupt it.
if (is_link($originalDbPath)) {
    unlink($originalDbPath);
}

// Prepare clean database.
// Restore ONLY the SQLite database file, never the whole working tree. A
// 'git reset --hard' here would wipe uncommitted work when the package is a
// local dev checkout linked as a symlink (composer path repository, cf
// capdoc:DOLIBARR_SQLITE_DEV_LINK.md) -- the reset would run *through* the
// symlink and blow away in-progress driver/schema changes in the shared
// source. 'git checkout HEAD -- <sdb>' restores the known-clean database for
// both the copied-package and the linked-source setups, and touches no code.
if (is_dir($sqliteVendorPath . '/.git')) {
    exec(
        'cd ' . escapeshellarg($sqliteVendorPath)
        . ' && git checkout HEAD -- documents/database_dolibarr.sdb 2>/dev/null'
    );
} elseif (is_file($backupDbPath)) {
    copy($backupDbPath, $originalDbPath);
} elseif (is_file($originalDbPath)) {
    copy($originalDbPath, $backupDbPath);
}

// Copy database to RAM disk for ultra-fast I/O
if (is_file($originalDbPath)) {
    // Backup original if it exists
    if (file_exists($originalDbPath) && !file_exists($originalDbPath . '.backup')) {
        copy($originalDbPath, $originalDbPath . '.backup');
    }

    // Copy to RAM. The sqlite3 driver opens every connection in WAL mode: a
    // -wal left by a past process with the same pid would be replayed over it.
    @unlink($ramDbPath . '-wal');
    @unlink($ramDbPath . '-shm');
    copy($originalDbPath, $ramDbPath);

    // Replace original with symlink to RAM version
    unlink($originalDbPath);
    symlink($ramDbPath, $originalDbPath);

    fwrite(STDERR, "🚀 Using SQLite in RAM: $ramDbPath\n");

    // Register cleanup: restore original database
    register_shutdown_function(function() use ($originalDbPath, $ramDbPath) {
        if (is_link($originalDbPath)) {
            unlink($originalDbPath);
        }
        if (file_exists($originalDbPath . '.backup')) {
            copy($originalDbPath . '.backup', $originalDbPath);
            unlink($originalDbPath . '.backup');
        }
    });
} else {
    throw new Exception("Original SQLite database not found at: $originalDbPath");
}

// Register shutdown function to cleanup RAM database
register_shutdown_function(function() use ($ramDbPath) {
    foreach (array('-wal', '-shm') as $sidecar) {
        if (file_exists($ramDbPath . $sidecar)) {
            unlink($ramDbPath . $sidecar);
        }
    }
    if (file_exists($ramDbPath)) {
        unlink($ramDbPath);
        fwrite(STDERR, "\n🧹 Cleaned up RAM database: $ramDbPath\n");
    }
});

// Load composer autoload first - this triggers autoload-init.php which defines DOL_DOCUMENT_ROOT
require_once __DIR__ . '/../../../vendor/autoload.php';

// Path to dolibarr-integration-sqlite package
$dolibarrPath = realpath(__DIR__ . '/../../../vendor/cap-rel/dolibarr-integration-sqlite/htdocs');

if (!$dolibarrPath || !is_dir($dolibarrPath)) {
    throw new Exception(
        "dolibarr-integration-sqlite not found. Install with:\n" .
            "composer require --dev cap-rel/dolibarr-integration-sqlite:18.0.x-dev"
    );
}

// Define Dolibarr constants for CLI mode
if (!defined('NOREQUIREMENU')) {
    define('NOREQUIREMENU', 1);
}
if (!defined('NOREQUIREHTML')) {
    define('NOREQUIREHTML', 1);
}
if (!defined('NOREQUIREAJAX')) {
    define('NOREQUIREAJAX', 1);
}
if (!defined('NOLOGIN')) {
    define('NOLOGIN', 1);
}
if (!defined('NOCSRFCHECK')) {
    define('NOCSRFCHECK', 1);
}

// Set minimal server variables for CLI
$_SERVER['PHP_SELF'] = '/test.php';
$_SERVER['HTTP_HOST'] = 'localhost';
$_SERVER['SCRIPT_NAME'] = '/test.php';
$_SERVER['SCRIPT_FILENAME'] = $dolibarrPath . '/test.php';
$_SERVER['REQUEST_URI'] = '/test.php';
$_SERVER['DOCUMENT_ROOT'] = $dolibarrPath;

// Change to Dolibarr htdocs directory for proper conf.php loading
$originalDir = getcwd();
chdir($dolibarrPath);

// Suppress output and warnings during Dolibarr bootstrap
ob_start();
error_reporting(E_ALL & ~E_WARNING & ~E_DEPRECATED);

// Load master.inc.php which initializes $conf, $db, $user, $langs
// We need to capture the global variables it creates
// PHPUnit's FileLoader loads bootstrap in a scope where globals are not automatically propagated
global $conf, $db, $user, $langs, $hookmanager, $mysoc;

// First load filefunc.inc.php to define DOL_DOCUMENT_ROOT
require_once $dolibarrPath . '/filefunc.inc.php';

// Then load master.inc.php
// Dolibarr will automatically use the symlinked database in RAM
require_once DOL_DOCUMENT_ROOT . '/master.inc.php';

error_reporting(E_ALL);
ob_end_clean();

// Restore original directory
chdir($originalDir);

// Variables are already set via global declaration above

// Verify Dolibarr is properly initialized
if (!$db || !$user) {
    throw new Exception("Dolibarr failed to initialize properly. Ensure cap-rel/dolibarr-integration-sqlite is correctly installed.");
}

// Keep a handle on the real Dolibarr globals. The unit suite runs in the same
// process and several of its tests swap $db for a MockDatabase or blank $conf,
// without putting back what they found. DolibarrRealTestCase::setUp() restores
// these so an integration test never inherits that state -- which matters
// because executionOrder="defects" reshuffles the order on every run, so the
// damage only showed up now and then.
$GLOBALS['smartauth_test_real_db'] = $db;
$GLOBALS['smartauth_test_real_conf'] = $conf;
$GLOBALS['smartauth_test_real_langs'] = $langs;

// Load admin user for tests
$user->fetch(1);

// Add module path to dol_document_root so dol_buildpath() can find module files
// This is CRITICAL for Dolibarr to find numbering classes (mod_auth_standard), triggers, etc.
if (!isset($conf->file->dol_document_root) || !is_array($conf->file->dol_document_root)) {
    $conf->file->dol_document_root = array('main' => DOL_DOCUMENT_ROOT);
}

// dol_buildpath('/smartauth/...') must resolve to THIS checkout. The module
// root is a private directory holding a single 'smartauth' link, never the
// parent of the checkout: on a CI runner that parent is shared, and the jobs
// of other SmartMaker modules clone smartauth (master) into ../smartauth. That
// clone was loaded next to the classes of this checkout, which composer
// autoloads, and two files declaring SmartAuthUserDevice killed the run.
// The directory lives in the private TMPDIR, removed when PHPUnit exits.
$moduleRootDir = sys_get_temp_dir() . '/module-root';
if (!is_dir($moduleRootDir) && !mkdir($moduleRootDir, 0700, true)) {
    throw new RuntimeException('Cannot create module root ' . $moduleRootDir);
}
if (!is_link($moduleRootDir . '/smartauth') && !symlink($projectRoot, $moduleRootDir . '/smartauth')) {
    throw new RuntimeException('Cannot link ' . $projectRoot . ' into ' . $moduleRootDir);
}

$conf->file->dol_document_root['alt0'] = $moduleRootDir;

// Initialize SmartAuth module by calling its init() method
// This is the real activation process, same as when the module is enabled in Dolibarr
require_once $projectRoot . '/core/modules/modSmartauth.class.php';

// Suppress warnings during init (SQL conversion warnings are expected with SQLite)
$previousErrorReporting = error_reporting(E_ALL & ~E_WARNING & ~E_DEPRECATED);

$moduleSmartAuth = new modSmartauth($db);
$result = $moduleSmartAuth->init();

// Restore error reporting
error_reporting($previousErrorReporting);

// Note: init() may return errors for non-fatal issues like "column already exists"
// We verify every table declared in sql/ exists instead of relying solely on
// the return value: run_sql() tolerates a failing CREATE, so a statement the
// SQLite driver cannot convert would otherwise go unnoticed.
$missingTables = [];
foreach (glob($projectRoot . '/sql/llx_*.sql') as $sqlFile) {
    if (substr($sqlFile, -8) === '.key.sql') {
        continue;
    }
    preg_match_all('/CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?llx_(\w+)/i', (string) preg_replace('/--[^\n]*/', '', (string) file_get_contents($sqlFile)), $matches);
    foreach ($matches[1] as $tableName) {
        $table = MAIN_DB_PREFIX . $tableName;
        $resql = $db->query("SELECT name FROM sqlite_master WHERE type='table' AND name='" . $db->escape($table) . "'");
        if (!$resql || $db->num_rows($resql) == 0) {
            $missingTables[] = $table . ' (' . basename($sqlFile) . ')';
        }
    }
}
if ($missingTables !== []) {
    throw new Exception("Failed to initialize SmartAuth module, tables not created: " . implode(', ', $missingTables));
}

// Initialize SmartAuth module configuration in $conf
if (!isset($conf->smartauth)) {
    $conf->smartauth = new stdClass();
}
$conf->smartauth->enabled = 1;
$conf->smartauth->dir_output = DOL_DATA_ROOT . '/smartauth';
$conf->smartauth->dir_temp = DOL_DATA_ROOT . '/smartauth/temp';

// Ensure output directory exists
if (!is_dir($conf->smartauth->dir_output)) {
    @mkdir($conf->smartauth->dir_output, 0755, true);
}

// Module is now properly initialized with tables, permissions, menus, etc.

// Initialize RouteCache for SmartAuth module
// This is required by JwtKeyHelper::getKey() to auto-detect module name
require_once __DIR__ . '/../../../api/RouteCache.php';
\SmartAuth\Api\RouteCache::init('smartauth');

// Load test base class
require_once __DIR__ . '/DolibarrRealTestCase.php';

// Load OAuth2 test base class if OAuth2 directory exists
if (is_dir(__DIR__ . '/OAuth2')) {
    require_once __DIR__ . '/OAuth2/OAuthTestCase.php';
}

require_once __DIR__ . '/../test_helpers.php';
