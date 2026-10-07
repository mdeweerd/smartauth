<?php

namespace SmartAuth\Tests\IntegrationDolibarr;

/**
 * The SSO login of the Dolibarr back office only works if main.inc.php hands
 * the OAuth callback (?code=&state=) to check_user_password_smartauthoauth():
 * it does so for a request carrying afteroauthloginreturn, and only finds the
 * handler when the module declares its login directory.
 *
 * Copyright (c) 2026 Eric Seigne <eric.seigne@cap-rel.fr>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Affero General Public License as
 * published by the Free Software Foundation, either version 3 of the
 * License, or (at your option) any later version.
 *
 * @coversNothing
 */
class OAuthBackendCallbackTest extends DolibarrRealTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        require_once dirname(__DIR__, 3) . '/core/login/functions_smartauthoauth.php';
        require_once dirname(__DIR__, 3) . '/core/modules/modSmartauth.class.php';
    }

    public function testCallbackUrlMakesMainIncRunTheLoginHandlers(): void
    {
        $query = (string) parse_url(smartauth_get_callback_url(), PHP_URL_QUERY);
        parse_str($query, $params);

        $this->assertSame('1', $params['afteroauthloginreturn'] ?? null, 'main.inc.php only runs the login handlers with afteroauthloginreturn');
    }

    public function testModuleDeclaresItsLoginHandler(): void
    {
        $module = new \modSmartauth($this->db);

        $this->assertSame(1, (int) ($module->module_parts['login'] ?? 0), 'Without login => 1 Dolibarr never finds functions_smartauthoauth.php');
    }

    public function testInitRegistersTheCallbackOnTheDolibarrClient(): void
    {
        $this->db->query("DELETE FROM " . MAIN_DB_PREFIX . "smartauth_oauth_clients WHERE client_id = 'dolibarr-erp'");
        $this->db->query("INSERT INTO " . MAIN_DB_PREFIX . "smartauth_oauth_clients (ref, client_id, name, redirect_uris, allowed_scopes, allowed_grants, is_confidential, require_pkce, status, datec, entity)"
            . " VALUES ('DOLIBARR-INTERNAL', 'dolibarr-erp', 'Dolibarr ERP', '[\"https://erp.example.com/index.php\"]', '[\"openid\"]', '[\"authorization_code\"]', 0, 1, 1, '" . $this->db->idate(dol_now()) . "', 1)");

        $module = new \modSmartauth($this->db);
        $method = new \ReflectionMethod(\modSmartauth::class, 'registerOAuthBackendCallbackUris');
        $method->setAccessible(true);
        $method->invoke($module);
        $method->invoke($module);

        $resql = $this->db->query("SELECT redirect_uris FROM " . MAIN_DB_PREFIX . "smartauth_oauth_clients WHERE client_id = 'dolibarr-erp'");
        $uris = json_decode($this->db->fetch_object($resql)->redirect_uris, true);
        $this->assertSame(
            array('https://erp.example.com/index.php', 'https://erp.example.com/index.php?afteroauthloginreturn=1'),
            $uris,
            'The callback must be registered once, next to the URI already there'
        );
    }
}
