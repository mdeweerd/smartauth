<?php

/**
 * Where the test harnesses should let Dolibarr look for the module.
 *
 * Every include of the module goes through dol_include_once('/smartauth/...'),
 * which resolves <module root>/smartauth/... against the roots registered in
 * $conf->file->dol_document_root. Registering the PARENT of the checkout only
 * works when the checkout itself is named 'smartauth'. That is true on a dev
 * machine and false on CI, where the GitLab project is cloned as
 * 'plugin-smartauth': every include then misses, and the first class reference
 * fatals. Symptom seen on the runner: a 500 with an empty body on
 * /.well-known/openid-configuration, with "Class SmartAuth\Api\VapidKeyHelper
 * not found" in the server log only.
 *
 * So publish the project under a directory whose last segment IS 'smartauth',
 * through a symlink kept outside the repository (never inside, which would
 * create the scan loop described in ~/docs/SYMLINK_LOOP.md).
 */

/**
 * Module root to register as $conf->file->dol_document_root['alt0'].
 *
 * @param   string  $projectRoot  absolute path of the module checkout
 * @return  string                directory holding a 'smartauth' entry
 */
function smartauth_test_module_root($projectRoot)
{
    if (basename($projectRoot) === 'smartauth') {
        return dirname($projectRoot);
    }

    $root = sys_get_temp_dir() . '/smartauth-module-root-' . substr(md5($projectRoot), 0, 12);
    $link = $root . '/smartauth';

    if (!is_dir($root)) {
        @mkdir($root, 0700, true);
    }
    if (!is_link($link) && !file_exists($link)) {
        @symlink($projectRoot, $link);
    }
    if (is_link($link) && is_file($link . '/core/modules/modSmartauth.class.php')) {
        return $root;
    }

    // Could not publish the module under the expected name: say why, because
    // the alternative is a silent 500 with an empty body at the first request.
    error_log(
        'smartauth test harness: unable to expose ' . $projectRoot . ' as ' . $link
        . '. dol_include_once("/smartauth/...") will not resolve; rename the'
        . ' checkout to "smartauth" or make ' . sys_get_temp_dir() . ' writable.'
    );

    return dirname($projectRoot);
}
