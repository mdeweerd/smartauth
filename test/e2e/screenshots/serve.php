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
 * Stage of the documentation screenshots (capdoc:USERDOC.md#Étape 2 bis),
 * started by capture.mjs, never by a test suite.
 *
 * Serves the SQLite Dolibarr of the page harness (DolibarrPageTestCase: RAM
 * copy of the database, module linked and activated through the real admin
 * page) in French, fills it with fictitious demonstration data, prints one
 * JSON line "ready" on stdout, then waits for stdin to close and restores
 * everything. The HTTP bootstrap holds the run lock of the project: the stage
 * swaps the shared database file, so it never runs next to a test suite.
 *
 * Demonstration data only: names are invented, mails use example.com
 * (RFC 2606), IP addresses the documentation ranges (RFC 5737).
 */

require dirname(__DIR__, 3) . '/test/phpunit/http/bootstrap.php';
require_once dirname(__DIR__, 3) . '/api/LogSanitizer.php';

use SmartAuth\Api\LogSanitizer;

/**
 * The page harness with the port of the screenshot reservation and the
 * demonstration data.
 */
final class ScreenshotStage extends \SmartAuth\Tests\Http\DolibarrPageTestCase
{
    /** Fallback of SMARTAUTH_TEST_PAGES_PORT (capdoc:PORTS.md, smartauth). */
    private const DEFAULT_PORT = 9550;

    protected static function serverPort(): int
    {
        $env = getenv('SMARTAUTH_TEST_PAGES_PORT');
        return ($env !== false && ctype_digit($env)) ? (int) $env : self::DEFAULT_PORT;
    }

    /**
     * French interface: the documentation shows what a French user sees.
     */
    public static function useFrench(): void
    {
        self::setConst('MAIN_LANG_DEFAULT', 'fr_FR', 0);
        self::pdo()->exec("DELETE FROM llx_user_param WHERE param = 'MAIN_LANG_DEFAULT'");
    }

    /**
     * Settings of an instance in use: the setup pages show values, log
     * collection is on (the logs list shows what it collected), the OAuth
     * server answers on a public address instead of the harness one.
     */
    public static function configure(): void
    {
        $settings = [
            'SMARTAUTH_TOKEN_EOL_DAYS' => '30',
            'SMARTAUTH_COLLECT_LOGS' => '1',
            'SMARTAUTH_CLEAN_LOGS' => '1',
            'SMARTAUTH_LAST_LOGS' => '90',
            'SMARTAUTH_AUTH_SOURCE_USER' => '1',
            'SMARTAUTH_NEW_LOGIN_NOTIFY' => '1',
            'SMARTAUTH_NEW_LOGIN_NOTIFY_LOOKBACK_DAYS' => '30',
            'SMARTAUTH_OAUTH_ENABLED' => '1',
            'SMARTAUTH_OAUTH_ISSUER' => 'https://auth.example.com',
        ];
        foreach ($settings as $name => $value) {
            self::setConst($name, $value, 1);
        }
    }

    private static function setConst(string $name, string $value, int $entity): void
    {
        $pdo = self::pdo();
        $pdo->exec("DELETE FROM llx_const WHERE name = " . $pdo->quote($name));
        $pdo->exec("INSERT INTO llx_const (name, entity, value, type, visible) VALUES ("
            . $pdo->quote($name) . ", " . $entity . ", " . $pdo->quote($value) . ", 'chaine', 0)");
    }

    /**
     * Users, devices, token families, tokens, refresh attempts and API logs
     * of a small team using the SmartMaker apps.
     *
     * @return array<string,int> Demonstration user ids by login
     */
    public static function seedDemo(): array
    {
        $pdo = self::pdo();
        $now = time();
        $at = static function (int $secondsAgo) use ($now): string {
            return date('Y-m-d H:i:s', $now - $secondsAgo);
        };
        $hour = 3600;
        $day = 86400;

        $people = [
            // login, firstname, lastname, devices: [label, icon, app, ip, user agent, created days ago]
            ['cmartin', 'Camille', 'Martin', [
                ['Téléphone de Camille', 'phone', 'interventions', '198.51.100.24', 'SmartInterventions/2.4 (Android 15)', 18],
                ['Tablette atelier', 'tablet', 'interventions', '198.51.100.31', 'SmartInterventions/2.4 (iPadOS 18)', 4],
            ]],
            ['hbernard', 'Hugo', 'Bernard', [
                ['Téléphone de Hugo', 'phone', 'interventions', '203.0.113.57', 'SmartInterventions/2.4 (iOS 18)', 9],
            ]],
            ['lpetit', 'Léa', 'Petit', [
                ['Téléphone de Léa', 'phone', 'pos', '192.0.2.88', 'SmartPOS/1.8 (Android 14)', 25],
                ['Caisse boutique', 'desktop', 'pos', '192.0.2.10', 'SmartPOS/1.8 (Windows 11)', 2],
            ]],
            ['nroux', 'Nadia', 'Roux', [
                ['Ordinateur de Nadia', 'laptop', 'interventions', '203.0.113.140', 'Mozilla/5.0 (X11; Linux x86_64) Firefox/133.0', 6],
            ]],
        ];
        // Paths as RouteController logs them, what follows api.php, by app
        $routes = [
            'interventions' => [
                ['POST', '/login', 200],
                ['GET', '/interventions', 200],
                ['GET', '/interventions/42', 200],
                ['POST', '/upload', 201],
                ['POST', '/sync/push', 200],
                ['GET', '/sync/pull?object_type=intervention', 200],
                ['POST', '/refresh', 200],
            ],
            'pos' => [
                ['POST', '/login', 200],
                ['GET', '/products', 200],
                ['GET', '/objects/thirdparty/7', 404],
                ['POST', '/sync/push', 200],
                ['GET', '/sync/pull?object_type=product', 200],
                ['POST', '/refresh', 200],
            ],
        ];

        $ids = [];
        $logCount = 0;
        foreach ($people as $p => [$login, $firstname, $lastname, $devices]) {
            $pdo->exec("INSERT INTO llx_user (entity, login, firstname, lastname, email, statut, employee, datec, admin)"
                . " VALUES (1, " . $pdo->quote($login) . ", " . $pdo->quote($firstname) . ", " . $pdo->quote($lastname) . ", "
                . $pdo->quote($login . '@example.com') . ", 1, 1, " . $pdo->quote($at(90 * $day)) . ", 0)");
            $userId = (int) $pdo->lastInsertId();
            $ids[$login] = $userId;

            foreach ($devices as $d => [$label, $icon, $app, $ip, $agent, $createdDaysAgo]) {
                $created = $createdDaysAgo * $day + ($p * 7 + $d) * $hour;
                $lastUsed = ($p * 3 + $d * 5 + 1) * 11 * 60;

                // The logical device the user sees and renames, then the
                // technical one the tokens hang on
                $pdo->exec("INSERT INTO llx_smartauth_user_devices"
                    . " (fk_user, label, icon, install_mode, date_installed, date_creation, date_lastseen, status, entity)"
                    . " VALUES (" . $userId . ", " . $pdo->quote($label) . ", " . $pdo->quote($icon) . ", "
                    . $pdo->quote($icon === 'laptop' ? 'browser' : 'standalone') . ", " . $pdo->quote($at($created)) . ", "
                    . $pdo->quote($at($created)) . ", " . $pdo->quote($at($lastUsed)) . ", 1, 1)");
                $userDeviceId = (int) $pdo->lastInsertId();

                $pdo->exec("INSERT INTO llx_smartauth_devices (entity, ref, label, uuid, fk_user_creat, fk_user_device, date_creation, status)"
                    . " VALUES (1, " . $pdo->quote(sprintf('DEV%04d', 101 + $p * 10 + $d)) . ", " . $pdo->quote($label) . ", "
                    . $pdo->quote(sprintf('4f6b2c1e-%04d-4a7d-9c3b-%012d', $p * 10 + $d, 7300 + $p * 10 + $d)) . ", "
                    . $userId . ", " . $userDeviceId . ", " . $pdo->quote($at($created)) . ", 1)");
                $deviceId = (int) $pdo->lastInsertId();

                $refreshes = $createdDaysAgo * 3 + $d;
                $pdo->exec("INSERT INTO llx_smartauth_token_family (fk_user, created_at, last_refresh_at, refresh_count, revoked)"
                    . " VALUES (" . $userId . ", " . ($now - $created) . ", " . ($now - $lastUsed) . ", " . $refreshes . ", 0)");
                $familyId = (int) $pdo->lastInsertId();

                $tokenId = 0;
                foreach (['access' => 30 * $day, 'refresh' => 90 * $day] as $type => $lifetime) {
                    $pdo->exec("INSERT INTO llx_smartauth_auth"
                        . " (appuid, salt, date_creation, date_lastused, refresh_count, date_eol, fk_user_creat, fk_authid, family_id,"
                        . "  auth_element, token_type, ip, fk_device_id, status, entity)"
                        . " VALUES (" . self::MODULE_NUMERO . ", " . $pdo->quote(substr(md5($login . $d . $type), 0, 16)) . ", "
                        . $pdo->quote($at($created)) . ", " . $pdo->quote($at($lastUsed)) . ", " . $refreshes . ", "
                        . $pdo->quote(date('Y-m-d H:i:s', $now - $created + $lifetime)) . ", " . $userId . ", " . $userId . ", "
                        . $familyId . ", 'user', " . $pdo->quote($type) . ", " . $pdo->quote($ip) . ", " . $deviceId . ", 1, 1)");
                    if ($type === 'access') {
                        $tokenId = (int) $pdo->lastInsertId();
                    }
                }

                foreach ($routes[$app] as $r => [$method, $url, $status]) {
                    if (($r + $p + $d) % 2 === 1) {
                        continue;
                    }
                    $logCount++;
                    $pdo->exec("INSERT INTO llx_smartauth_logs"
                        . " (appuid, fk_key, entity, dol_element, ip, method, http_status, bytes_sent, content_type,"
                        . "  url_requested, user_agent, fk_device_id, tms)"
                        . " VALUES (" . self::MODULE_NUMERO . ", " . $tokenId . ", 1, 'user', " . $pdo->quote(LogSanitizer::maskIP($ip)) . ", "
                        . $pdo->quote($method) . ", " . $status . ", " . (180 + 37 * $logCount) . ", 'json', "
                        . $pdo->quote(LogSanitizer::sanitizeURL($url, 255)) . ", "
                        . $pdo->quote(LogSanitizer::sanitizeUserAgent($agent, 100)) . ", " . $deviceId . ", "
                        . $pdo->quote($at($lastUsed + $logCount * 7 * 60)) . ")");
                }
            }
        }

        // A phone replaced last week: its family was revoked, outside the 24 h
        // window of the replay alert.
        $pdo->exec("INSERT INTO llx_smartauth_token_family (fk_user, created_at, last_refresh_at, refresh_count, revoked)"
            . " VALUES (" . $ids['hbernard'] . ", " . ($now - 40 * $day) . ", " . ($now - 6 * $day) . ", 61, 1)");

        // A few failed logins on a mistyped password within the last hour, as
        // the rate limiter records them.
        for ($i = 0; $i < 3; $i++) {
            $pdo->exec("INSERT INTO llx_smartauth_ratelimit (identifier, action, attempt_time, success)"
                . " VALUES ('203.0.113.57', 'login_ip', " . ($now - 1200 - $i * 90) . ", 0)");
        }

        return $ids;
    }

    /**
     * Base URL, login and password the browser signs in with.
     *
     * @return array{url:string,login:string,password:string}
     */
    public static function access(): array
    {
        return ['url' => self::$baseUrl, 'login' => 'admin', 'password' => self::ADMIN_PASSWORD];
    }
}

$restored = false;
$restore = static function () use (&$restored): void {
    if ($restored) {
        return;
    }
    $restored = true;
    ScreenshotStage::tearDownAfterClass();
};
register_shutdown_function($restore);
pcntl_async_signals(true);
foreach ([SIGINT, SIGTERM, SIGHUP] as $signal) {
    pcntl_signal($signal, static function () use ($restore): void {
        $restore();
        exit(1);
    });
}

try {
    ScreenshotStage::setUpBeforeClass();
    ScreenshotStage::useFrench();
    ScreenshotStage::configure();
    $users = ScreenshotStage::seedDemo();
} catch (\Throwable $e) {
    fwrite(STDERR, 'screenshots: the stage could not be set up: ' . $e->getMessage() . "\n");
    exit(1);
}

echo json_encode(['ready' => true, 'users' => $users] + ScreenshotStage::access()), "\n";

// Served until capture.mjs closes stdin.
while (fgets(STDIN) !== false) {
}
