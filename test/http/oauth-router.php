<?php

/**
 * php -S router of the OAuth2 front controller (public/index.php), for the
 * HTTP tests whose class sets routerName() to 'oauth'
 * (cap-rel/dolibarr-module-tests).
 *
 * Its point is a bug class the integration suite cannot see: a controller
 * that declares `use SomeTrait;` without dol_include_once-ing the trait file.
 * The integration tests pre-load the OAuth2 controllers and their traits, so
 * the trait is always in memory there. Here Dolibarr alone is loaded, the
 * SmartAuth PSR-4 prefixes are dropped from Composer, and public/index.php,
 * the production entry point, runs its own include chain: a missing include
 * fatals exactly as it does in production.
 */

$smartauthComposer = require dirname(__DIR__, 2) . '/vendor/autoload.php';
// Without this, Composer would autoload the very class a missing
// dol_include_once forgot, hiding the bug this router is meant to catch.
if (is_object($smartauthComposer) && method_exists($smartauthComposer, 'setPsr4')) {
    $smartauthComposer->setPsr4('SmartAuth\\Api\\', []);
    $smartauthComposer->setPsr4('SmartAuth\\DolibarrMapping\\', []);
}
unset($smartauthComposer);

use CapRel\DolibarrModuleTests\Dolibarr\DolibarrLoader;
use CapRel\DolibarrModuleTests\Http\Router\RouterBase;

final class SmartAuthOAuthRouter extends RouterBase
{
    protected function defineConstants(): void
    {
        foreach (array('NOREQUIREMENU', 'NOREQUIREHTML', 'NOREQUIREAJAX', 'NOLOGIN', 'NOCSRFCHECK') as $constant) {
            if (!defined($constant)) {
                define($constant, 1);
            }
        }
    }

    /**
     * The OAuth2 portal is exposed under a vhost whose document root is
     * public/: same-origin assets (/assets/css/smartauth.css) resolve there.
     */
    protected function serveStatic(string $path): ?bool
    {
        if (preg_match('/\.(css|png|jpe?g|gif|ico|svg|webp|woff2?|ttf|js)$/i', $path)) {
            $public = $this->config->moduleRoot() . '/public';
            $file = realpath($public . '/' . ltrim($path, '/'));
            if ($file !== false && strpos($file, $public . '/') === 0 && is_file($file)) {
                $mimes = array(
                    'css' => 'text/css', 'png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg',
                    'gif' => 'image/gif', 'ico' => 'image/x-icon', 'svg' => 'image/svg+xml', 'webp' => 'image/webp',
                    'woff' => 'font/woff', 'woff2' => 'font/woff2', 'ttf' => 'font/ttf', 'js' => 'text/javascript',
                );
                header('Content-Type: ' . $mimes[strtolower(pathinfo($file, PATHINFO_EXTENSION))]);
                readfile($file);
                return true;
            }
        }
        return parent::serveStatic($path);
    }

    /**
     * Every request goes to public/index.php, included at global scope by the
     * package (it includes main.inc.php, which needs the Dolibarr globals).
     */
    protected function handle(string $path)
    {
        global $conf, $user;

        $htdocs = $this->sqlite->htdocs();
        $_SERVER['SCRIPT_FILENAME'] = $htdocs . '/test.php';
        $_SERVER['DOCUMENT_ROOT'] = $htdocs;
        DolibarrLoader::load($htdocs);
        $user->fetch(1);

        if (!isset($conf->smartauth)) {
            $conf->smartauth = new stdClass();
        }
        $conf->smartauth->enabled = 1;
        $conf->smartauth->dir_output = DOL_DATA_ROOT . '/smartauth';
        $conf->smartauth->dir_temp = DOL_DATA_ROOT . '/smartauth/temp';
        if (!is_dir($conf->smartauth->dir_output) && !mkdir($conf->smartauth->dir_output, 0755, true)) {
            error_log('smartauth oauth-router: cannot create ' . $conf->smartauth->dir_output);
        }

        // The OAuth2 server and the self-service registration are opt-in
        $conf->global->SMARTAUTH_OAUTH_ENABLED = 1;
        $conf->global->SMARTAUTH_REGISTRATION_ENABLED = 1;

        $_ENV['DOLIBARR_MAIN_INC'] = $htdocs . '/main.inc.php';

        $public = $this->config->moduleRoot() . '/public';
        return array('file' => $public . '/index.php', 'cwd' => $public);
    }
}

$dmtRouter = new SmartAuthOAuthRouter();
return require RouterBase::SERVE;
