<?php

/**
 * RedirectTarget.php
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
 * Validation of the redirect targets the IdP accepts from a request
 * (continue after login, redirect after logout).
 */
class RedirectTarget
{
    /**
     * Whether $url is a path of this site, safe to send in a Location header.
     *
     * Browsers remove tabs and newlines from a URL (WHATWG URL parser) and
     * read "\" as "/", so "/<TAB>/evil.com" or "/\evil.com" are followed as
     * the protocol-relative "//evil.com". Any control character or space is
     * refused outright, then the first two characters and parse_url() must
     * show neither a scheme nor a host.
     *
     * @param string $url Candidate target, already URL-decoded
     * @return bool
     */
    public static function isLocalPath(string $url): bool
    {
        if ($url === '' || $url[0] !== '/') {
            return false;
        }
        if (preg_match('/[\x00-\x20\x7F]/', $url)) {
            return false;
        }
        if (isset($url[1]) && ($url[1] === '/' || $url[1] === '\\')) {
            return false;
        }
        $parsed = parse_url($url);
        if ($parsed === false || isset($parsed['scheme']) || isset($parsed['host'])) {
            return false;
        }
        return true;
    }
}
