<?php

namespace SmartAuth\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Module files are included through dol_include_once(): a path relative to
 * the include_path or to DOL_DOCUMENT_ROOT misses a module installed under
 * another module root (custom, alt roots).
 *
 * @coversNothing
 */
class ModuleIncludesContractTest extends TestCase
{
    public function testClassFilesHaveNoRelativeIncludes(): void
    {
        $root = dirname(__DIR__, 3);
        $offenders = [];
        foreach (glob($root . '/class/*.php') as $file) {
            foreach (file($file) as $n => $line) {
                if (preg_match('/^\s*(require|include)(_once)?\s*\(?\s*[\'"][^\/$]/', $line)) {
                    $offenders[] = basename($file) . ':' . ($n + 1);
                }
            }
        }
        $this->assertSame([], $offenders);
    }

    public function testMapperHelperResolvesClassFilesInEveryModuleRoot(): void
    {
        $src = (string) file_get_contents(dirname(__DIR__, 3) . '/dolMapping/dmHelper.php');
        $this->assertStringNotContainsString("include_once(DOL_DOCUMENT_ROOT . '/' . \$tab[2])", $src);
        $this->assertStringContainsString("dol_include_once('/' . ltrim(\$tab[2], '/'))", $src);
    }

    /**
     * getEntity() always exists once Dolibarr is loaded; a guard on it can
     * only turn an entity filter into no filter at all.
     */
    public function testEntityFiltersAreNeverOptional(): void
    {
        $root = dirname(__DIR__, 3);
        $offenders = [];
        foreach (array_merge(glob($root . '/class/*.php'), glob($root . '/api/*.php'), glob($root . '/api/*/*.php')) as $file) {
            if (strpos((string) file_get_contents($file), "function_exists('getEntity')") !== false) {
                $offenders[] = substr($file, strlen($root) + 1);
            }
        }
        $this->assertSame([], $offenders);
    }
}
