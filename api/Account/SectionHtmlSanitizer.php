<?php

/**
 * SectionHtmlSanitizer.php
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
 * Cleaning of the HTML sections that modules add to the /account page
 * through the smartmaker_account_sections hook: a misbehaving module must not
 * inject <script>, on* handlers or javascript: URLs.
 */
class SectionHtmlSanitizer
{
    /**
     * @param mixed $html Section HTML returned by a hook
     * @return string
     */
    public static function clean($html): string
    {
        if (!is_string($html)) {
            return '';
        }
        // The core filter keeps href="javascript:" and on* attributes unless
        // asked to clean JavaScript ($cleanalsojavascript): ask, then run the
        // regex pass in any case.
        if (function_exists('dol_string_onlythesehtmltags')) {
            $html = (string) dol_string_onlythesehtmltags($html, 1, 1, 1);
        }
        $html = preg_replace('#<script\b[^>]*>.*?</script>#is', '', $html);
        $html = preg_replace('#<(iframe|object|embed|style|link|meta)\b[^>]*>.*?</\1>#is', '', $html);
        $html = preg_replace('#<(iframe|object|embed|style|link|meta)\b[^>]*/?>#i', '', $html);
        $html = preg_replace('#\s(on\w+)\s*=\s*"[^"]*"#i', '', $html);
        $html = preg_replace("#\\s(on\\w+)\\s*=\\s*'[^']*'#i", '', $html);
        $html = preg_replace('#\s(on\w+)\s*=\s*[^\s>]+#i', '', $html);
        $html = preg_replace('#javascript\s*:#i', '', $html);
        return (string) $html;
    }
}
