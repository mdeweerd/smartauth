<?php

/**
 * Copyright (c) 2026 Eric Seigne <eric.seigne@cap-rel.fr>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Affero General Public License as
 * published by the Free Software Foundation, either version 3 of the
 * License, or (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU Affero General Public License for more details.
 *
 * You should have received a copy of the GNU Affero General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 */

/**
 * Demonstration data of the SmartAuth backend ("e2e.fixtures" of
 * cap-rel/dolibarr-module-tests), photographed by the documentation
 * screenshots (test/e2e/screenshots/capture.mjs, e2e:start --demo-only).
 * Run once per start with $db, $user (admin), $conf, $fixtures, $accounts and
 * $demoOnly in scope.
 *
 * - French interface: the documentation shows what a French user sees.
 * - Settings of an instance in use: the setup pages show values, log
 *   collection is on, the OAuth server answers on a public address.
 * - Users, devices, token families, tokens, refresh attempts and API logs of
 *   a small team using the SmartMaker apps.
 *
 * Demonstration data only: names are invented, mails use example.com
 * (RFC 2606), IP addresses the documentation ranges (RFC 5737).
 */

require_once DOL_DOCUMENT_ROOT . '/user/class/user.class.php';
dol_include_once('/smartauth/api/LogSanitizer.php');

use SmartAuth\Api\LogSanitizer;

/** Module id declared by modSmartauth, the appuid of the seeded rows */
$moduleNumero = 471029;
/** Password of the admin account the screenshots sign in with */
$adminPassword = 'SmartAuth-Demo-2026!';

$run = static function (string $sql) use ($db): void {
    if (!$db->query($sql)) {
        throw new RuntimeException('smartauth e2e fixtures: ' . $db->lasterror() . ' in ' . substr($sql, 0, 200));
    }
};
$quote = static function (string $value) use ($db): string {
    return "'" . $db->escape($value) . "'";
};
$setConst = static function (string $name, string $value, int $entity) use ($run, $quote): void {
    $run("DELETE FROM " . MAIN_DB_PREFIX . "const WHERE name = " . $quote($name));
    $run("INSERT INTO " . MAIN_DB_PREFIX . "const (name, entity, value, type, visible) VALUES ("
        . $quote($name) . ", " . $entity . ", " . $quote($value) . ", 'chaine', 0)");
};

// The account the browser signs in with; setPassword() needs it fetched again
$admin = new User($db);
if ($admin->fetch($user->id) <= 0) {
    throw new RuntimeException('smartauth e2e fixtures: cannot load the admin account: ' . $admin->error);
}
$password = $admin->setPassword($user, $adminPassword, 0, 1);
if (!is_string($password) || $password === '') {
    throw new RuntimeException('smartauth e2e fixtures: cannot set the admin password: ' . $admin->error);
}
$accounts['admin'] = array('login' => $admin->login, 'password' => $adminPassword, 'email' => (string) $admin->email, 'id' => (int) $admin->id);

$setConst('MAIN_LANG_DEFAULT', 'fr_FR', 0);
$run("DELETE FROM " . MAIN_DB_PREFIX . "user_param WHERE param = 'MAIN_LANG_DEFAULT'");

$settings = array(
    'SMARTAUTH_TOKEN_EOL_DAYS' => '30',
    'SMARTAUTH_COLLECT_LOGS' => '1',
    'SMARTAUTH_CLEAN_LOGS' => '1',
    'SMARTAUTH_LAST_LOGS' => '90',
    'SMARTAUTH_AUTH_SOURCE_USER' => '1',
    'SMARTAUTH_NEW_LOGIN_NOTIFY' => '1',
    'SMARTAUTH_NEW_LOGIN_NOTIFY_LOOKBACK_DAYS' => '30',
    'SMARTAUTH_OAUTH_ENABLED' => '1',
    'SMARTAUTH_OAUTH_ISSUER' => 'https://auth.example.com',
);
foreach ($settings as $name => $value) {
    $setConst($name, $value, 1);
}

$now = time();
$at = static function (int $secondsAgo) use ($now): string {
    return date('Y-m-d H:i:s', $now - $secondsAgo);
};
$hour = 3600;
$day = 86400;

$people = array(
    // login, firstname, lastname, devices: [label, icon, app, ip, user agent, created days ago]
    array('cmartin', 'Camille', 'Martin', array(
        array('Téléphone de Camille', 'phone', 'interventions', '198.51.100.24', 'SmartInterventions/2.4 (Android 15)', 18),
        array('Tablette atelier', 'tablet', 'interventions', '198.51.100.31', 'SmartInterventions/2.4 (iPadOS 18)', 4),
    )),
    array('hbernard', 'Hugo', 'Bernard', array(
        array('Téléphone de Hugo', 'phone', 'interventions', '203.0.113.57', 'SmartInterventions/2.4 (iOS 18)', 9),
    )),
    array('lpetit', 'Léa', 'Petit', array(
        array('Téléphone de Léa', 'phone', 'pos', '192.0.2.88', 'SmartPOS/1.8 (Android 14)', 25),
        array('Caisse boutique', 'desktop', 'pos', '192.0.2.10', 'SmartPOS/1.8 (Windows 11)', 2),
    )),
    array('nroux', 'Nadia', 'Roux', array(
        array('Ordinateur de Nadia', 'laptop', 'interventions', '203.0.113.140', 'Mozilla/5.0 (X11; Linux x86_64) Firefox/133.0', 6),
    )),
);
// Paths as RouteController logs them, what follows api.php, by app
$routes = array(
    'interventions' => array(
        array('POST', '/login', 200),
        array('GET', '/interventions', 200),
        array('GET', '/interventions/42', 200),
        array('POST', '/upload', 201),
        array('POST', '/sync/push', 200),
        array('GET', '/sync/pull?object_type=intervention', 200),
        array('GET', '/refresh', 200),
    ),
    'pos' => array(
        array('POST', '/login', 200),
        array('GET', '/products', 200),
        array('GET', '/objects/thirdparty/7', 404),
        array('POST', '/sync/push', 200),
        array('GET', '/sync/pull?object_type=product', 200),
        array('GET', '/refresh', 200),
    ),
);

$users = array();
$logCount = 0;
foreach ($people as $p => list($login, $firstname, $lastname, $devices)) {
    $run("INSERT INTO " . MAIN_DB_PREFIX . "user (entity, login, firstname, lastname, email, statut, employee, datec, admin)"
        . " VALUES (1, " . $quote($login) . ", " . $quote($firstname) . ", " . $quote($lastname) . ", "
        . $quote($login . '@example.com') . ", 1, 1, " . $quote($at(90 * $day)) . ", 0)");
    $userId = (int) $db->last_insert_id(MAIN_DB_PREFIX . 'user');
    $users[$login] = $userId;

    foreach ($devices as $d => list($label, $icon, $app, $ip, $agent, $createdDaysAgo)) {
        $created = $createdDaysAgo * $day + ($p * 7 + $d) * $hour;
        $lastUsed = ($p * 3 + $d * 5 + 1) * 11 * 60;

        // The logical device the user sees and renames, then the technical
        // one the tokens hang on
        $run("INSERT INTO " . MAIN_DB_PREFIX . "smartauth_user_devices"
            . " (fk_user, label, icon, install_mode, date_installed, date_creation, date_lastseen, status, entity)"
            . " VALUES (" . $userId . ", " . $quote($label) . ", " . $quote($icon) . ", "
            . $quote($icon === 'laptop' ? 'browser' : 'standalone') . ", " . $quote($at($created)) . ", "
            . $quote($at($created)) . ", " . $quote($at($lastUsed)) . ", 1, 1)");
        $userDeviceId = (int) $db->last_insert_id(MAIN_DB_PREFIX . 'smartauth_user_devices');

        $run("INSERT INTO " . MAIN_DB_PREFIX . "smartauth_devices (entity, ref, label, uuid, fk_user_creat, fk_user_device, date_creation, status)"
            . " VALUES (1, " . $quote(sprintf('DEV%04d', 101 + $p * 10 + $d)) . ", " . $quote($label) . ", "
            . $quote(sprintf('4f6b2c1e-%04d-4a7d-9c3b-%012d', $p * 10 + $d, 7300 + $p * 10 + $d)) . ", "
            . $userId . ", " . $userDeviceId . ", " . $quote($at($created)) . ", 1)");
        $deviceId = (int) $db->last_insert_id(MAIN_DB_PREFIX . 'smartauth_devices');

        $refreshes = $createdDaysAgo * 3 + $d;
        $run("INSERT INTO " . MAIN_DB_PREFIX . "smartauth_token_family (fk_user, created_at, last_refresh_at, refresh_count, revoked)"
            . " VALUES (" . $userId . ", " . ($now - $created) . ", " . ($now - $lastUsed) . ", " . $refreshes . ", 0)");
        $familyId = (int) $db->last_insert_id(MAIN_DB_PREFIX . 'smartauth_token_family');

        $tokenId = 0;
        foreach (array('access' => 30 * $day, 'refresh' => 90 * $day) as $type => $lifetime) {
            $run("INSERT INTO " . MAIN_DB_PREFIX . "smartauth_auth"
                . " (appuid, salt, date_creation, date_lastused, refresh_count, date_eol, fk_user_creat, fk_authid, family_id,"
                . "  auth_element, token_type, ip, fk_device_id, status, entity)"
                . " VALUES (" . $moduleNumero . ", " . $quote(substr(md5($login . $d . $type), 0, 16)) . ", "
                . $quote($at($created)) . ", " . $quote($at($lastUsed)) . ", " . $refreshes . ", "
                . $quote(date('Y-m-d H:i:s', $now - $created + $lifetime)) . ", " . $userId . ", " . $userId . ", "
                . $familyId . ", 'user', " . $quote($type) . ", " . $quote($ip) . ", " . $deviceId . ", 1, 1)");
            if ($type === 'access') {
                $tokenId = (int) $db->last_insert_id(MAIN_DB_PREFIX . 'smartauth_auth');
            }
        }

        foreach ($routes[$app] as $r => list($method, $url, $status)) {
            if (($r + $p + $d) % 2 === 1) {
                continue;
            }
            $logCount++;
            $run("INSERT INTO " . MAIN_DB_PREFIX . "smartauth_logs"
                . " (appuid, fk_key, entity, dol_element, ip, method, http_status, bytes_sent, content_type,"
                . "  url_requested, user_agent, fk_device_id, tms)"
                . " VALUES (" . $moduleNumero . ", " . $tokenId . ", 1, 'user', " . $quote(LogSanitizer::maskIP($ip)) . ", "
                . $quote($method) . ", " . $status . ", " . (180 + 37 * $logCount) . ", 'json', "
                . $quote(LogSanitizer::sanitizeURL($url, 255)) . ", "
                . $quote(LogSanitizer::sanitizeUserAgent($agent, 100)) . ", " . $deviceId . ", "
                . $quote($at($lastUsed + $logCount * 7 * 60)) . ")");
        }
    }
}

// A phone replaced last week: its family was revoked, outside the 24 h
// window of the replay alert.
$run("INSERT INTO " . MAIN_DB_PREFIX . "smartauth_token_family (fk_user, created_at, last_refresh_at, refresh_count, revoked)"
    . " VALUES (" . $users['hbernard'] . ", " . ($now - 40 * $day) . ", " . ($now - 6 * $day) . ", 61, 1)");

// A few failed logins on a mistyped password within the last hour, as the
// rate limiter records them.
for ($i = 0; $i < 3; $i++) {
    $run("INSERT INTO " . MAIN_DB_PREFIX . "smartauth_ratelimit (identifier, action, attempt_time, success)"
        . " VALUES ('203.0.113.57', 'login_ip', " . ($now - 1200 - $i * 90) . ", 0)");
}

$fixtures['users'] = $users;
