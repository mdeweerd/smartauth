<?php

/**
 * ClientCredentialsReader.php
 *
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

namespace SmartAuth\Api\OAuth2;

/**
 * Client credentials of a token or revocation request: HTTP Basic
 * (RFC 6749 2.3.1) or client_id / client_secret in the form body.
 */
class ClientCredentialsReader
{
    /**
     * @param array $params Form body parameters
     * @return array{client_id: ?string, client_secret: ?string, error: ?string}
     *         error is set when the request mixes both methods
     */
    public static function read(array $params)
    {
        $basicId = null;
        $basicSecret = null;

        if (!empty($_SERVER['PHP_AUTH_USER'])) {
            $basicId = (string) $_SERVER['PHP_AUTH_USER'];
            $basicSecret = isset($_SERVER['PHP_AUTH_PW']) ? (string) $_SERVER['PHP_AUTH_PW'] : null;
        } elseif (!empty($_SERVER['HTTP_AUTHORIZATION']) && stripos((string) $_SERVER['HTTP_AUTHORIZATION'], 'Basic ') === 0) {
            $decoded = base64_decode(substr((string) $_SERVER['HTTP_AUTHORIZATION'], 6), true);
            if ($decoded !== false && $decoded !== '') {
                $parts = explode(':', $decoded, 2);
                $basicId = urldecode($parts[0]);
                $basicSecret = isset($parts[1]) ? urldecode($parts[1]) : null;
            }
        }

        $bodyId = isset($params['client_id']) && $params['client_id'] !== '' ? (string) $params['client_id'] : null;
        $bodySecret = isset($params['client_secret']) && $params['client_secret'] !== '' ? (string) $params['client_secret'] : null;

        if ($basicId !== null && $basicId !== '') {
            // One authentication method per request (RFC 6749 2.3). A body
            // client_id equal to the Basic one is identification, not a
            // second method, and some clients always send it.
            if ($bodySecret !== null || ($bodyId !== null && $bodyId !== $basicId)) {
                dol_syslog('[SmartAuth] ClientCredentialsReader: client credentials sent both in Basic and in the body', LOG_WARNING);
                return ['client_id' => null, 'client_secret' => null, 'error' => 'Use only one client authentication method'];
            }
            return ['client_id' => $basicId, 'client_secret' => $basicSecret, 'error' => null];
        }

        return ['client_id' => $bodyId, 'client_secret' => $bodySecret, 'error' => null];
    }
}
