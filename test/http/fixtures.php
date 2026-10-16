<?php

/**
 * Fixtures of the HTTP test servers (http.fixtures of test/module-tests.json),
 * run once per server by cap-rel/dolibarr-module-tests with $db, $user and
 * $fixtures in scope.
 *
 * One row per business class of the module, so the list pages have something
 * to render and the card pages a real id: on empty tables the per-row code
 * never runs.
 *
 * @var DoliDB              $db
 * @var array<string,mixed> $fixtures
 */

dol_include_once('/smartauth/core/modules/modSmartauth.class.php');
$smartauthModuleNumero = (int) (new modSmartauth($db))->numero;

$smartauthFixtureRows = array(
    'device' => "INSERT INTO " . MAIN_DB_PREFIX . "smartauth_devices (entity, label, uuid, fk_user_creat, date_creation, status)"
        . " VALUES (1, 'AdminPagesProbe', 'uuid-adminpages', 1, '2026-01-01 00:00:00', 1)",
    'token' => "INSERT INTO " . MAIN_DB_PREFIX . "smartauth_auth"
        . " (appuid, salt, date_creation, date_lastused, date_eol, fk_user_creat, fk_authid,"
        . "  auth_element, token_type, ip, fk_device_id, status, entity)"
        . " VALUES (" . $smartauthModuleNumero . ", 'salt', '2026-01-01 00:00:00', '2026-01-01 00:00:00',"
        . " '2099-01-01 00:00:00', 1, 1, 'user', 'access', '10.33.33.33', {device}, 1, 1)",
    'log' => "INSERT INTO " . MAIN_DB_PREFIX . "smartauth_logs"
        . " (appuid, fk_key, entity, dol_element, ip, method, http_status, bytes_sent,"
        . "  content_type, url_requested, fk_device_id)"
        . " VALUES (" . $smartauthModuleNumero . ", {token}, 1, 'user', '10.33.33.33',"
        . " 'GET', 200, 10, 'json', '/probe-admin-pages', {device})",
    'pushlog' => "INSERT INTO " . MAIN_DB_PREFIX . "smartauth_push_logs"
        . " (subject_type, fk_user, entity, notification_type, notification_title,"
        . "  notification_body, http_status, success, date_creation)"
        . " VALUES ('user', 1, 1, 'probe', 'Probe title', 'Probe body', 201, 1, '2026-01-01 00:00:00')",
    'oauthclient' => "INSERT INTO " . MAIN_DB_PREFIX . "smartauth_oauth_clients"
        . " (ref, client_id, client_secret, name, description, redirect_uris, allowed_scopes,"
        . "  allowed_grants, is_confidential, require_pkce, status, fk_user_author, datec, entity)"
        . " VALUES ('PROBE-1', 'probe-client-id', 'probe-secret', 'Probe client', 'Seeded by the HTTP suite',"
        . " 'https://example.com/callback', 'openid profile', 'authorization_code', 1, 0, 1, 1,"
        . " '2026-01-01 00:00:00', 1)",
);

foreach ($smartauthFixtureRows as $smartauthFixture => $smartauthSql) {
    $smartauthSql = (string) preg_replace_callback('/\{(\w+)\}/', function (array $m) use ($fixtures): string {
        return (string) (int) $fixtures[$m[1]];
    }, $smartauthSql);
    if (!$db->query($smartauthSql)) {
        throw new RuntimeException('fixture ' . $smartauthFixture . ': ' . $db->lasterror());
    }
    $smartauthTable = preg_match('/INSERT INTO (\w+)/', $smartauthSql, $smartauthMatch) ? $smartauthMatch[1] : '';
    $fixtures[$smartauthFixture] = (int) $db->last_insert_id($smartauthTable);
}
unset($smartauthModuleNumero, $smartauthFixtureRows, $smartauthFixture, $smartauthSql, $smartauthMatch, $smartauthTable);
