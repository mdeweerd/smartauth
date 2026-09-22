<?php

/**
 * Fingerprint of everything modSmartauth::init() installs.
 *
 * The HTTP routers run on the PHP built-in server, which forks per request, so
 * the only state surviving between two requests is on disk: a marker file next
 * to the RAM database. Storing this fingerprint in that marker is what makes it
 * safe to install the module ONCE per database instead of once per request
 * (~0.1 to 0.4s each, cf ~/docs/TESTING_PHPUNIT_SPEED.md, "snapshots partagés").
 *
 * A marker keyed on nothing would serve a stale schema after an edit to sql/ or
 * to the module descriptor -- the exact failure mode the doc warns about. So the
 * key is the sources themselves: change a table, change the fingerprint, and the
 * next request reinstalls.
 */

/**
 * @param   string  $projectRoot  absolute path of the module checkout
 * @return  string                short hash of the files init() depends on
 */
function smartauth_test_schema_fingerprint($projectRoot)
{
    $parts = [];

    $files = glob($projectRoot . '/sql/*.sql');
    if (!is_array($files)) {
        $files = [];
    }
    $files[] = $projectRoot . '/core/modules/modSmartauth.class.php';
    sort($files);

    foreach ($files as $file) {
        $parts[] = basename($file) . ':' . (is_file($file) ? (string) filemtime($file) : 'missing');
    }

    return substr(md5(implode('|', $parts)), 0, 16);
}
