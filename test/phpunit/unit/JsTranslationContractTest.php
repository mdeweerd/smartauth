<?php

/**
 * Text injected into JavaScript must come from transnoentities(): trans()
 * returns HTML entities (&eacute;) that JS shows literally in textContent,
 * alert() or notifications.
 *
 * Copyright (c) 2026 Eric Seigne <eric.seigne@cap-rel.fr>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Affero General Public License as
 * published by the Free Software Foundation, either version 3 of the
 * License, or (at your option) any later version.
 */

namespace SmartAuth\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * @coversNothing
 */
class JsTranslationContractTest extends TestCase
{
    public function testNoTransInsideDolEscapeJs(): void
    {
        $root = dirname(__DIR__, 3);
        $offenders = array();
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveCallbackFilterIterator(
                new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
                function (\SplFileInfo $file) {
                    return !($file->isDir() && in_array($file->getFilename(), array('vendor', 'test', 'node_modules', '.git'), true));
                }
            )
        );
        foreach ($iterator as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            foreach (file($file->getPathname()) ?: array() as $n => $line) {
                if (preg_match('/dol_escape_js\(\s*\$langs->trans\(/', $line)) {
                    $offenders[] = substr($file->getPathname(), strlen($root) + 1) . ':' . ($n + 1);
                }
            }
        }

        $this->assertSame(array(), $offenders, 'Use $langs->transnoentities() for text injected into JavaScript');
    }
}
