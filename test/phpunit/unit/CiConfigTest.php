<?php

namespace SmartAuth\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * The CI checks the whole module, and every PHPUnit configuration of the
 * repository is run by a CI job (a suite nobody runs rots silently).
 *
 * @coversNothing
 */
class CiConfigTest extends TestCase
{
    private function ci(): string
    {
        return (string) file_get_contents(dirname(__DIR__, 3) . '/.gitlab-ci.yml');
    }

    public function testLintCoversTheWholeModuleAndFailsOnError(): void
    {
        $this->assertSame(1, preg_match('/^test:lint:.*?script:(.*?)^\S/ms', $this->ci(), $m));
        $script = $m[1];
        $this->assertStringNotContainsString('find api/ class/ dolMapping/', $script, 'lint limited to three directories');
        // find -exec ... \; always exits 0: a syntax error would pass.
        $this->assertStringNotContainsString('-exec php -l', $script);
        $this->assertStringContainsString('xargs', $script);
    }

    public function testEveryPhpunitConfigRunsInCi(): void
    {
        $root = dirname(__DIR__, 3);
        $ci = $this->ci();
        foreach (glob($root . '/phpunit*.xml') as $config) {
            $name = basename($config);
            if ($name === 'phpunit.xml') {
                $this->assertStringContainsString('vendor/bin/phpunit --testsuite unit', $ci);
                continue;
            }
            $this->assertStringContainsString('-c ' . $name, $ci, $name . ' is never run by the CI');
        }
    }
}
