<?php

namespace SmartAuth\Tests\Unit;

use CapRel\DolibarrModuleTests\Generic\LangFilesTestCase;

/**
 * Module translations: the generic checks of the package (same keys in every
 * language, no duplicates...), plus no key of the Dolibarr core redefined (a
 * module file loaded after the core one replaces its translation on every
 * page).
 *
 * @coversNothing
 */
class LangFilesTest extends LangFilesTestCase
{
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
        foreach (self::keysByLanguage() as $lang => $files) {
            foreach ($files as $file => $keys) {
                $this->assertSame([], array_values(array_intersect(array_keys($keys), array_keys($core))), $lang . '/' . $file . ' redefines core keys');
            }
        }
    }
}
