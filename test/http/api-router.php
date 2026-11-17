<?php

/**
 * php -S router of the SmartAuth REST and PWA endpoints, for the HTTP tests
 * whose class sets routerName() to 'api' (cap-rel/dolibarr-module-tests).
 *
 * The package deploys the module once per server (database in RAM, real
 * init(), fixtures); handle() then routes every request the way a consumer
 * pwa/api.php does: Dolibarr loaded, RouteCache compiled, RouteController.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use CapRel\DolibarrModuleTests\Dolibarr\DolibarrLoader;
use CapRel\DolibarrModuleTests\Http\Router\RouterBase;

final class SmartAuthApiRouter extends RouterBase
{
    protected function defineConstants(): void
    {
        // json_reply() throws instead of exit() under PHPUNIT_RUNNING
        foreach (array('PHPUNIT_RUNNING', 'NOREQUIREMENU', 'NOREQUIREHTML', 'NOREQUIREAJAX', 'NOLOGIN', 'NOCSRFCHECK') as $constant) {
            if (!defined($constant)) {
                define($constant, 1);
            }
        }
    }

    protected function handle(string $path)
    {
        global $conf, $db, $user, $langs, $hookmanager, $mysoc;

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
            error_log('smartauth api-router: cannot create ' . $conf->smartauth->dir_output);
        }

        dol_include_once('/smartauth/api/RouteCache.php');
        \SmartAuth\Api\RouteCache::init('smartauth');
        dol_include_once('/smartauth/api/SmartAuthLogger.php');
        dol_include_once('/smartauth/api/RouteController.php');
        dol_include_once('/smartauth/api/PwaController.php');
        dol_include_once('/smartauth/api/ThirdpartyMediaController.php');

        // Load (or compile) the route table so the default case below can resolve
        // REST routes, same bootstrap as a consumer pwa/api.php
        if (!(\SmartAuth\Api\RouteCache::isCacheValid() && \SmartAuth\Api\RouteCache::loadCache())) {
            \SmartAuth\Api\RouteCache::startRegistration();
            \SmartAuth\Api\RouteCache::endRegistration();
            \SmartAuth\Api\RouteCache::loadCache();
        }

        dol_include_once('/smartauth/api/OAuth2/OAuthConfig.php');
        dol_include_once('/smartauth/api/OAuth2/HookHelper.php');
        dol_include_once('/smartauth/api/Account/EmailValidationToken.php');
        dol_include_once('/smartauth/api/Account/RegistrationService.php');
        dol_include_once('/smartauth/api/Account/RegisterController.php');

        // Make sure the SOCIETE_CODECLIENT default works on the SQLite test DB
        if (empty($conf->global->SOCIETE_CODECLIENT_ADDON)) {
            $conf->global->SOCIETE_CODECLIENT_ADDON = 'mod_codeclient_monkey';
        }
        if (empty($conf->global->SOCIETE_CODEFOURNISSEUR_ADDON)) {
            $conf->global->SOCIETE_CODEFOURNISSEUR_ADDON = 'mod_codefournisseur_panda';
        }

        if ($path === '/manifest.webmanifest') {
            (new \SmartAuth\Api\PwaController())->manifest();
            return true;
        }
        if (preg_match('#^/icon/(\d+)$#', $path, $matches)) {
            (new \SmartAuth\Api\PwaController())->icon(['size' => (int) $matches[1]]);
            return true;
        }
        if ($path === '/_test/seed-oauth-client') {
            $this->seedOAuthClient();
            return true;
        }
        if ($path === '/_test/seed-thirdparty-logo') {
            $this->seedThirdpartyLogo();
            return true;
        }
        if (preg_match('#^/media/thirdparty/(\d+)/logo(/mini)?$#', $path, $matches)) {
            $this->streamThirdpartyLogo((int) $matches[1], !empty($matches[2]));
            return true;
        }
        if ($path === '/_test/include-autoload') {
            // Includes the module autoload.php the way a consumer module's api.php
            // does, so a test can check which headers merely including it emits.
            dol_include_once('/smartauth/autoload.php');
            $this->json(['included' => true]);
            return true;
        }
        if ($path === '/_test/seed-register-token') {
            $this->seedRegisterToken();
            return true;
        }
        if ($path === '/_test/account-state') {
            $this->accountState((int) ($_GET['id'] ?? 0));
            return true;
        }
        if ($path === '/register/confirm') {
            $registrationService = new \SmartAuth\Api\Account\RegistrationService($db, function () {
                return true;
            });
            (new \SmartAuth\Api\Account\RegisterController($db, $registrationService))->handleConfirm();
            return true;
        }
        if ($path === '/register') {
            // A no-op email sender: the tests only inspect the rendered HTML and
            // the HTTP status, never a real SMTP delivery
            $registrationService = new \SmartAuth\Api\Account\RegistrationService($db, function () {
                return true;
            });
            (new \SmartAuth\Api\Account\RegisterController($db, $registrationService))->handle();
            return true;
        }

        // Every other path goes through the real SmartAuth REST router, exactly
        // like production. parseAction() strips everything up to 'api.php/'.
        $_SERVER['REQUEST_URI'] = 'api.php/' . ltrim($path, '/');
        if (\SmartAuth\Api\RouteController::dispatch()) {
            return true;
        }
        http_response_code(404);
        $this->json(['error' => 'Not found', 'path' => $path]);
        return true;
    }

    /**
     * Seed an inactive portal account without password, as a self-service
     * registration leaves it, plus the register token of its confirmation
     * link. Returns the account id and the plain token.
     */
    private function seedRegisterToken(): void
    {
        global $db;

        $login = 'confirm_' . bin2hex(random_bytes(4)) . '@example.com';
        $sql = "INSERT INTO " . MAIN_DB_PREFIX . "societe_account (entity, login, pass_crypted, fk_soc, site, status, fk_user_creat, date_creation)";
        $sql .= " VALUES (1, '" . $db->escape($login) . "', NULL, 0, 'smartauth', 0, 1, '" . $db->idate(dol_now()) . "')";
        if (!$db->query($sql)) {
            http_response_code(500);
            $this->json(['error' => 'account insert failed: ' . $db->lasterror()]);
            return;
        }
        $accountId = (int) $db->last_insert_id(MAIN_DB_PREFIX . 'societe_account');

        $plain = \SmartAuth\Api\Account\EmailValidationToken::generatePlainToken();
        $tokens = new \SmartAuth\Api\Account\EmailValidationToken($db);
        $rowId = $tokens->create(
            0,
            \SmartAuth\Api\Account\EmailValidationToken::PURPOSE_REGISTER,
            \SmartAuth\Api\Account\EmailValidationToken::hashToken($plain),
            86400,
            '127.0.0.1',
            null,
            1,
            'account',
            $accountId,
            null
        );
        if ($rowId <= 0) {
            http_response_code(500);
            $this->json(['error' => 'token insert failed']);
            return;
        }
        $this->json(['account_id' => $accountId, 'token' => $plain, 'login' => $login]);
    }

    /**
     * Status of a portal account and whether it has a password.
     */
    private function accountState(int $accountId): void
    {
        global $db;

        $resql = $db->query("SELECT status, pass_crypted FROM " . MAIN_DB_PREFIX . "societe_account WHERE rowid = " . $accountId);
        $obj = $resql ? $db->fetch_object($resql) : null;
        if (!$obj) {
            http_response_code(404);
            $this->json(['error' => 'account not found']);
            return;
        }
        $this->json(['status' => (int) $obj->status, 'has_password' => (string) $obj->pass_crypted !== '']);
    }

    /**
     * Seed a branded OAuth2 client so the /register branding test can reach an
     * existing client_id.
     */
    private function seedOAuthClient(): void
    {
        global $db, $user;

        dol_include_once('/smartauth/class/smartauthoauthclient.class.php');
        $clientId = $_GET['client_id'] ?? '';
        $clientName = $_GET['name'] ?? '';
        if ($clientId === '' || $clientName === '') {
            http_response_code(400);
            $this->json(['error' => 'client_id and name required']);
            return;
        }
        $client = new SmartAuthOAuthClient($db);
        if ($client->fetch(0, null, $clientId) > 0) {
            $this->json(['client_pk' => (int) $client->id, 'reused' => true]);
            return;
        }
        $client = new SmartAuthOAuthClient($db);
        $client->ref = 'BRANDED-' . $clientId;
        $client->client_id = $clientId;
        $client->name = $clientName;
        $client->setRedirectUrisArray(['https://app.example.com/cb']);
        $client->setAllowedScopesArray(['openid', 'profile', 'email']);
        $client->setAllowedGrantsArray(['authorization_code']);
        $client->is_confidential = 1;
        $client->require_pkce = 0;
        $client->access_token_lifetime = 3600;
        $client->refresh_token_lifetime = 2592000;
        $client->status = 1;
        $client->entity = 1;
        $result = $client->create($user);

        // Force-write columns that createCommon may not persist on SQLite
        if ($result > 0) {
            $update = "UPDATE " . MAIN_DB_PREFIX . "smartauth_oauth_clients SET";
            $update .= " name = '" . $db->escape($clientName) . "',";
            $update .= " status = 1,";
            $update .= " entity = 1";
            $update .= " WHERE rowid = " . ((int) $client->id);
            if (!$db->query($update)) {
                error_log('smartauth api-router: cannot update the seeded client: ' . $db->lasterror());
            }
        } else {
            error_log('smartauth api-router: cannot create the seeded client: ' . implode(', ', (array) $client->errors));
        }

        // Confirm the row is fetchable through the lookup RegisterController uses
        $verify = new SmartAuthOAuthClient($db);
        $verifyResult = $verify->fetch(0, null, $clientId);

        $this->json([
            'client_pk' => $result > 0 ? (int) $client->id : -1,
            'errors' => $result > 0 ? [] : (array) $client->errors,
            'verify_fetch' => $verifyResult,
            'verify_status' => $verify->status ?? null,
            'verify_name' => $verify->name ?? null,
            'verify_enabled' => method_exists($verify, 'isEnabled') ? $verify->isEnabled() : null,
        ]);
    }

    /**
     * Seed a third party with a real logo file on disk plus its mini thumbnail,
     * so the binary stream can be checked end to end. Returns the rowid and the
     * sha256 of both files.
     */
    private function seedThirdpartyLogo(): void
    {
        global $db, $user;

        require_once DOL_DOCUMENT_ROOT . '/societe/class/societe.class.php';
        if (!function_exists('imagecreatetruecolor')) {
            http_response_code(500);
            $this->json(['error' => 'GD extension required']);
            return;
        }
        $ext = $_GET['ext'] ?? 'png';
        if (!in_array($ext, ['png', 'jpg', 'jpeg', 'gif', 'webp'], true)) {
            http_response_code(400);
            $this->json(['error' => 'unsupported ext']);
            return;
        }
        $withLogo = isset($_GET['nologo']) ? !$_GET['nologo'] : true;
        $socBase = $this->thirdpartyOutputDir();

        $soc = new Societe($db);
        $soc->name = 'HTTP Test ' . uniqid();
        $soc->client = 1;
        $soc->status = 1;
        $soc->entity = 1;
        if ($soc->create($user) <= 0) {
            http_response_code(500);
            $this->json(['error' => 'failed to create societe', 'detail' => $soc->error]);
            return;
        }

        $payload = ['id' => (int) $soc->id];
        if ($withLogo) {
            $logosDir = $socBase . '/' . (int) $soc->id . '/logos';
            $thumbsDir = $logosDir . '/thumbs';
            if (!is_dir($thumbsDir) && !mkdir($thumbsDir, 0755, true)) {
                http_response_code(500);
                $this->json(['error' => 'cannot create ' . $thumbsDir]);
                return;
            }

            $filename = 'httplogo_' . uniqid() . '.' . $ext;
            $fullpath = $logosDir . '/' . $filename;
            $miniName = str_replace(['.jpg', '.jpeg', '.png'], ['_mini.jpg', '_mini.jpg', '_mini.png'], $filename);
            $minipath = $thumbsDir . '/' . $miniName;

            // Two visually distinct images so the test tells them apart by
            // sha256: full=32x32 yellow, mini=8x8 red
            $imFull = imagecreatetruecolor(32, 32);
            imagefill($imFull, 0, 0, imagecolorallocate($imFull, 255, 200, 0));
            $imMini = imagecreatetruecolor(8, 8);
            imagefill($imMini, 0, 0, imagecolorallocate($imMini, 200, 0, 0));
            $writer = $ext === 'png' ? 'imagepng' : 'imagejpeg';
            $writer($imFull, $fullpath);
            $writer($imMini, $minipath);
            imagedestroy($imFull);
            imagedestroy($imMini);

            $sql = "UPDATE " . MAIN_DB_PREFIX . "societe SET logo = '" . $db->escape($filename) . "' WHERE rowid = " . (int) $soc->id;
            if (!$db->query($sql)) {
                http_response_code(500);
                $this->json(['error' => 'cannot set the logo: ' . $db->lasterror()]);
                return;
            }

            $payload['filename'] = $filename;
            $payload['mime'] = $ext === 'png' ? 'image/png' : 'image/jpeg';
            $payload['size_full'] = filesize($fullpath);
            $payload['sha256_full'] = hash_file('sha256', $fullpath);
            $payload['size_mini'] = filesize($minipath);
            $payload['sha256_mini'] = hash_file('sha256', $minipath);
        }

        $this->json($payload);
    }

    /**
     * Binary stream of a third party logo. JWT validation is skipped on
     * purpose: the auth layer is covered by the integration suite, this checks
     * that readfileLowMemory() + header() + exit deliver the file intact. The
     * admin user keeps the hasRight() check of the controller running.
     */
    private function streamThirdpartyLogo(int $id, bool $mini): void
    {
        global $conf, $user;

        $this->thirdpartyOutputDir();
        if (!isset($user->rights->societe) || !is_object($user->rights->societe)) {
            $user->rights->societe = new stdClass();
        }
        $user->rights->societe->lire = 1;
        $conf->modules['societe'] = 1;

        $controller = new \SmartAuth\Api\ThirdpartyMediaController();
        $payload = ['id' => $id, 'user' => $user, 'entity' => 1];
        $err = $mini ? $controller->logoMini($payload) : $controller->logo($payload);
        // logo() and logoMini() exit on success: only the error tuple comes back
        if (is_array($err) && isset($err[1])) {
            http_response_code($err[1]);
            $this->json($err[0]);
        }
    }

    /**
     * @return string Output directory of the third parties of entity 1
     */
    private function thirdpartyOutputDir(): string
    {
        global $conf;

        if (!isset($conf->societe) || !is_object($conf->societe)) {
            $conf->societe = new stdClass();
        }
        $socBase = rtrim(DOL_DATA_ROOT, '/') . '/societe';
        if (!is_dir($socBase) && !mkdir($socBase, 0755, true)) {
            error_log('smartauth api-router: cannot create ' . $socBase);
        }
        if (!isset($conf->societe->multidir_output) || !is_array($conf->societe->multidir_output)) {
            $conf->societe->multidir_output = [];
        }
        $conf->societe->multidir_output[1] = $socBase;
        return $socBase;
    }
}

$dmtRouter = new SmartAuthApiRouter();
return require RouterBase::SERVE;
