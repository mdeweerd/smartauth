<?php

/**
 * PlainTextMail.php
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

namespace SmartAuth\Api\Account;

/**
 * Variables of a plain-text mail template.
 */
class PlainTextMail
{
    /**
     * Flatten every string variable to one line: a CR/LF in a device label
     * or a name would otherwise forge lines of the message ("Click here").
     *
     * @param array<string,mixed> $vars Template variables
     * @return array<string,mixed>
     */
    public static function cleanVars(array $vars)
    {
        foreach ($vars as $key => $value) {
            if (is_string($value)) {
                $clean = preg_replace('/[\x00-\x1F\x7F\x{0085}\x{2028}\x{2029}]+/u', ' ', $value);
                if ($clean === null) {
                    // Not valid UTF-8: the byte-wise pass still removes CR/LF.
                    $clean = preg_replace('/[\x00-\x1F\x7F]+/', ' ', $value);
                }
                $vars[$key] = trim((string) $clean);
            }
        }
        return $vars;
    }
}
