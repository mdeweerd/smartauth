<?php

/**
 * PrivateDirectory.php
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

namespace SmartAuth\Api;

/**
 * Private storage directory under the module data root, never readable
 * over HTTP and never shared with other applications.
 */
class PrivateDirectory
{
    /** Deny rules for Apache 2.4 (authz_core) with a 2.2 fallback. */
    const HTACCESS = "<IfModule mod_authz_core.c>\n"
        . "    Require all denied\n"
        . "</IfModule>\n"
        . "<IfModule !mod_authz_core.c>\n"
        . "    Order allow,deny\n"
        . "    Deny from all\n"
        . "</IfModule>\n";

    /**
     * Resolve <module data root>/<name>, create it and its deny files.
     *
     * There is no fallback on the system temp dir: it is shared with every
     * other process of the host.
     *
     * @param string $name   Subdirectory name
     * @param string $caller Caller label for logs
     * @return string|null   Directory path, null when unavailable
     */
    public static function ensure($name, $caller)
    {
        global $conf;

        if (empty($conf->smartauth->dir_output)) {
            dol_syslog("[SmartAuth] $caller - Module data root is not configured, refusing to store files", LOG_ERR);
            return null;
        }

        $dir = $conf->smartauth->dir_output . '/' . $name;

        if (!is_dir($dir)) {
            $created = function_exists('dol_mkdir') ? dol_mkdir($dir) >= 0 : @mkdir($dir, 0700, true);
            if (!$created && !is_dir($dir)) {
                dol_syslog("[SmartAuth] $caller - Failed to create $dir", LOG_ERR);
                return null;
            }
        }

        // Also upgrades the 2.2-only file written by older releases.
        $htaccess = $dir . '/.htaccess';
        $current = is_file($htaccess) ? (string) @file_get_contents($htaccess) : '';
        if (strpos($current, 'Require all denied') === false
            && @file_put_contents($htaccess, self::HTACCESS) === false) {
            dol_syslog("[SmartAuth] $caller - Failed to write $htaccess", LOG_WARNING);
        }
        $index = $dir . '/index.html';
        if (!file_exists($index)) {
            @file_put_contents($index, '');
        }

        return $dir;
    }
}
