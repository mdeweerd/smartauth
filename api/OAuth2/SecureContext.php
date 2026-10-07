<?php

/**
 * SecureContext.php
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
 * Whether the current request reached the server over TLS, which decides the
 * Secure flag of every cookie the module sets.
 */
class SecureContext
{
    /**
     * TLS on this server (HTTPS, port 443), or a TLS-terminating proxy that
     * says so (X-Forwarded-Proto: https). The header is only believed from a
     * private address or from SMARTAUTH_TRUSTED_PROXIES: any client can send
     * it.
     *
     * @return bool
     */
    public static function isSecure(): bool
    {
        if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') {
            return true;
        }
        if (isset($_SERVER['SERVER_PORT']) && (int) $_SERVER['SERVER_PORT'] === 443) {
            return true;
        }
        if (empty($_SERVER['HTTP_X_FORWARDED_PROTO']) || strtolower((string) $_SERVER['HTTP_X_FORWARDED_PROTO']) !== 'https') {
            return false;
        }

        $remote = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
        if ($remote === '' || filter_var($remote, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return true;
        }
        $trustedRaw = function_exists('getDolGlobalString') ? (string) getDolGlobalString('SMARTAUTH_TRUSTED_PROXIES', '') : '';
        $trusted = array_filter(array_map('trim', explode(',', $trustedRaw)));

        return in_array($remote, $trusted, true);
    }
}
