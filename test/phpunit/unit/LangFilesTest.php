<?php

namespace SmartAuth\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Module translations: same keys in every language, no duplicates, and no
 * key of the Dolibarr core redefined (a module file loaded after the core
 * one replaces its translation on every page).
 *
 * @coversNothing
 */
class LangFilesTest extends TestCase
{
    /**
     * @return array<string,string> key => value, in file order
     */
    private function keys(string $lang, array &$duplicates = []): array
    {
        $keys = [];
        foreach (file(dirname(__DIR__, 3) . '/langs/' . $lang . '/smartauth.lang') as $line) {
            if (preg_match('/^([A-Za-z0-9_.-]+)\s*=(.*)$/', rtrim($line, "\r\n"), $m)) {
                if (isset($keys[$m[1]])) {
                    $duplicates[] = $m[1];
                }
                $keys[$m[1]] = trim($m[2]);
            }
        }
        return $keys;
    }

    /**
     * @return string[]
     */
    private function languages(): array
    {
        return array_map('basename', glob(dirname(__DIR__, 3) . '/langs/*', GLOB_ONLYDIR));
    }

    public function testNoDuplicateKeys(): void
    {
        foreach ($this->languages() as $lang) {
            $duplicates = [];
            $this->keys($lang, $duplicates);
            $this->assertSame([], $duplicates, $lang);
        }
    }

    public function testEveryLanguageHasTheEnglishKeys(): void
    {
        $reference = array_keys($this->keys('en_US'));
        sort($reference);
        foreach ($this->languages() as $lang) {
            $keys = array_keys($this->keys($lang));
            sort($keys);
            $this->assertSame([], array_values(array_diff($reference, $keys)), $lang . ' misses keys');
            $this->assertSame([], array_values(array_diff($keys, $reference)), $lang . ' has keys en_US does not');
        }
    }

    public function testNoCoreKeyIsRedefined(): void
    {
        $coreDir = dirname(__DIR__, 3) . '/vendor/cap-rel/dolibarr-integration-sqlite/htdocs/langs/en_US';
        if (!is_dir($coreDir)) {
            $this->markTestSkipped('Dolibarr core translations not installed');
        }
        $core = [];
        foreach (glob($coreDir . '/*.lang') as $file) {
            foreach (file($file) as $line) {
                if (preg_match('/^([A-Za-z0-9_.-]+)\s*=/', $line, $m)) {
                    $core[$m[1]] = true;
                }
            }
        }
        foreach ($this->languages() as $lang) {
            $this->assertSame([], array_values(array_intersect(array_keys($this->keys($lang)), array_keys($core))), $lang . ' redefines core keys');
        }
    }
}
