<?php

/**
 * ContentDisposition.php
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
 * Content-Disposition value for a file download.
 */
class ContentDisposition
{
    /**
     * "attachment" with an ASCII filename (quotes, backslashes, control and
     * non-ASCII characters replaced) and the exact UTF-8 name in filename*
     * (RFC 6266). The directory part of the name is dropped.
     *
     * @param string $filename Name to offer, may come from the database or a client
     * @return string Header value, without the "Content-Disposition: " prefix
     */
    public static function attachment(string $filename): string
    {
        $name = basename(str_replace('\\', '/', $filename));
        $name = (string) preg_replace('/[\x00-\x1F\x7F]/', '', $name);
        if ($name === '' || $name === '.' || $name === '..') {
            $name = 'download';
        }
        $ascii = (string) preg_replace('/[^\x20-\x7E]|["\\\\]/u', '_', $name);

        return 'attachment; filename="' . $ascii . '"; filename*=UTF-8\'\'' . rawurlencode($name);
    }
}
