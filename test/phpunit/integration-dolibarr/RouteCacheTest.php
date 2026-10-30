<?php

/**
 * Integration tests for RouteCache class
 *
 * Copyright (c) 2025 Eric Seigne <eric.seigne@cap-rel.fr>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Affero General Public License as
 * published by the Free Software Foundation, either version 3 of the
 * License, or (at your option) any later version.
 */

namespace SmartAuth\Tests\IntegrationDolibarr;

use SmartAuth\Api\RouteCache;
use SmartAuth\Api\ModulePathHelper;

/**
 * @covers \SmartAuth\Api\RouteCache
 */
class RouteCacheTest extends DolibarrRealTestCase
{
    private string $testCacheDir;
    private string $testCacheFile;

    protected function setUp(): void
    {
        parent::setUp();

        // Initialize RouteCache with a test module name
        RouteCache::init('testmodule');

        $this->testCacheDir = DOL_DATA_ROOT . '/testmodule/cache';
        $this->testCacheFile = $this->testCacheDir . '/routes.php';

        // Clean up any existing test cache
        $this->cleanupTestCache();
    }

    protected function tearDown(): void
    {
        // Clean up test cache after each test
        $this->cleanupTestCache();

        parent::tearDown();
    }

    private function cleanupTestCache(): void
    {
        if (file_exists($this->testCacheFile)) {
            unlink($this->testCacheFile);
        }
        if (is_dir($this->testCacheDir)) {
            @rmdir($this->testCacheDir);
        }
        $moduleDir = DOL_DATA_ROOT . '/testmodule';
        if (is_dir($moduleDir)) {
            @rmdir($moduleDir);
        }
    }

    // ==================== init tests ====================

    public function testInitSetsModuleName(): void
    {
        RouteCache::init('mymodule');
        $this->assertEquals('mymodule', RouteCache::getModuleName());
    }

    public function testInitConvertsToLowercase(): void
    {
        RouteCache::init('MyModule');
        $this->assertEquals('mymodule', RouteCache::getModuleName());
    }

    public function testInitResetsCache(): void
    {
        // First init and load some routes
        RouteCache::init('module1');
        RouteCache::startRegistration();
        RouteCache::register('GET', '/test', 'TestClass', 'testMethod', false);
        RouteCache::endRegistration();

        // Re-init with different module
        RouteCache::init('module2');

        // Cached routes should be null after re-init
        $this->assertNull(RouteCache::getCachedRoutes());
    }

    // ==================== getCacheFilePath tests ====================

    public function testGetCacheFilePathReturnsCorrectPath(): void
    {
        RouteCache::init('smartauth');
        $path = RouteCache::getCacheFilePath();
        $this->assertEquals(DOL_DATA_ROOT . '/smartauth/cache/routes.php', $path);
    }

    public function testGetCacheFilePathReturnsEmptyWhenNotInitialized(): void
    {
        // Reset state by using reflection
        $reflection = new \ReflectionClass(RouteCache::class);
        $prop = $reflection->getProperty('moduleName');
        $prop->setAccessible(true);
        $prop->setValue(null, '');

        $path = RouteCache::getCacheFilePath();
        $this->assertEquals('', $path);

        // Restore init
        RouteCache::init('testmodule');
    }

    // ==================== getCurrentVersion tests ====================

    public function testGetCurrentVersionReturnsDefault(): void
    {
        RouteCache::init('nonexistentmodule');
        $version = RouteCache::getCurrentVersion();
        $this->assertEquals('0.0.0', $version);
    }

    // ==================== isCacheValid tests ====================

    public function testIsCacheValidReturnsFalseWhenNoCache(): void
    {
        RouteCache::init('testmodule');
        $this->assertFalse(RouteCache::isCacheValid());
    }

    public function testIsCacheValidReturnsFalseWhenNotInitialized(): void
    {
        // Reset state
        $reflection = new \ReflectionClass(RouteCache::class);
        $prop = $reflection->getProperty('moduleName');
        $prop->setAccessible(true);
        $prop->setValue(null, '');

        $this->assertFalse(RouteCache::isCacheValid());

        // Restore
        RouteCache::init('testmodule');
    }

    public function testIsCacheValidInvalidatedWhenRouteModuleSetChanges(): void
    {
        global $conf;

        if (!isset($conf->modules_parts) || !is_array($conf->modules_parts)) {
            $conf->modules_parts = [];
        }
        unset($conf->modules_parts['smartauth']);
        ModulePathHelper::resetCache();

        // Build a valid cache while no consumer module declares routes.
        RouteCache::init('testmodule');
        RouteCache::startRegistration();
        RouteCache::register('GET', '/test', 'TestClass', 'test', false);
        RouteCache::endRegistration();

        RouteCache::init('testmodule');
        $this->assertTrue(RouteCache::isCacheValid());

        // Enabling a module that exposes SmartAuth routes must invalidate the
        // cache through the in-memory signature, with no filesystem change.
        $conf->modules_parts['smartauth'] = ['capmail' => ['routes' => 1]];
        ModulePathHelper::resetCache();

        $this->assertFalse(RouteCache::isCacheValid());

        unset($conf->modules_parts['smartauth']);
        ModulePathHelper::resetCache();
    }

    public function testCoreSmartauthRoutesAlwaysDiscoveredInDeclarativeMode(): void
    {
        global $conf;

        // Declarative path active: a consumer module declares the part, but
        // SmartAuth itself does not. SmartAuth's own api/LocalRoutes.php (which
        // carries /login, /logout, /refresh, ...) MUST still be discovered --
        // otherwise enabling a consumer module drops the core auth routes and
        // /login returns 403 (the smartinterventions outage).
        if (!isset($conf->modules_parts) || !is_array($conf->modules_parts)) {
            $conf->modules_parts = [];
        }
        $conf->modules_parts['smartauth'] = ['capmail' => ['routes' => 1]];
        ModulePathHelper::resetCache();

        // SmartAuth's own LocalRoutes must be resolvable in this env.
        $this->assertNotSame('', ModulePathHelper::localRoutesFile('smartauth'),
            'SmartAuth api/LocalRoutes.php must be resolvable for this test to be meaningful');

        $ref = new \ReflectionMethod(RouteCache::class, 'discoverLocalRoutesFiles');
        $ref->setAccessible(true);
        $files = $ref->invoke(null);

        $this->assertArrayHasKey('smartauth', $files,
            'Core SmartAuth LocalRoutes.php must always be discovered even when not declared');

        unset($conf->modules_parts['smartauth']);
        ModulePathHelper::resetCache();
    }

    public function testSmartauthIsNeverReportedAsUndeclaredRouteModule(): void
    {
        global $conf;

        // SmartAuth is the IdP: it does not declare module_parts['smartauth']
        // for itself, yet discoverLocalRoutesFiles() always re-injects its
        // LocalRoutes.php (see the test above). Reporting it as undeclared
        // told admins its routes were dropped when they were not -- a warning
        // repeated on every cache rebuild, on an install where nothing was
        // wrong.
        if (!isset($conf->modules_parts) || !is_array($conf->modules_parts)) {
            $conf->modules_parts = [];
        }
        unset($conf->modules_parts['smartauth']);
        ModulePathHelper::resetCache();

        $this->assertNotSame('', ModulePathHelper::localRoutesFile('smartauth'),
            'SmartAuth api/LocalRoutes.php must be resolvable for this test to be meaningful');

        // Enabled, otherwise the "disabled module" branch would mask the check.
        $savedEnabled = $conf->global->MAIN_MODULE_SMARTAUTH ?? null;
        $conf->global->MAIN_MODULE_SMARTAUTH = 1;

        try {
            $ref = new \ReflectionMethod(RouteCache::class, 'undeclaredRouteModules');
            $ref->setAccessible(true);
            $undeclared = $ref->invoke(null);

            $this->assertNotContains('smartauth', $undeclared,
                'SmartAuth must never be reported as an undeclared route module');
        } finally {
            if ($savedEnabled === null) {
                unset($conf->global->MAIN_MODULE_SMARTAUTH);
            } else {
                $conf->global->MAIN_MODULE_SMARTAUTH = $savedEnabled;
            }
            ModulePathHelper::resetCache();
        }
    }

    /**
     * custom/ holds plain files too. Probing custom/README.md/api/LocalRoutes.php
     * makes open_basedir warn, even one that allows everything: the path does
     * not resolve. Seen on every demonstration instance of the service.
     *
     * open_basedir cannot be lifted once set, hence a PHP of its own; it
     * boots its own Dolibarr, and leaves the run lock to this process.
     */
    public function testTheUndeclaredScanLeavesThePlainFilesOfAModuleRootAlone(): void
    {
        $script = dirname(__DIR__) . '/fixtures/undeclared-route-scan.php';
        $command = escapeshellarg(PHP_BINARY) . ' -d open_basedir=/ ' . escapeshellarg($script);
        $env = array_merge(getenv(), ['SMARTMAKER_TESTLOCK_DISABLE' => '1']);

        $process = proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);
        $this->assertIsResource($process);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($process);

        $this->assertSame(0, $code, 'the probe failed: ' . $stderr);
        $lines = array_values(array_filter(explode("\n", trim($stdout))));
        $this->assertSame([], json_decode((string) end($lines), true), 'open_basedir warned: ' . $stdout);
    }

    /**
     * Two requests building the cache of a fresh install: the second finds
     * the directory the first just created.
     */
    public function testACacheDirectoryCreatedMeanwhileIsNoFailure(): void
    {
        $m = new \ReflectionMethod(RouteCache::class, 'saveCache');
        $lines = file($m->getFileName());
        $body = implode('', array_slice($lines, $m->getStartLine() - 1, $m->getEndLine() - $m->getStartLine() + 1));

        $this->assertMatchesRegularExpression('/!@mkdir\(\$cacheDir, 0755, true\) && !is_dir\(\$cacheDir\)/', $body,
            'mkdir must be checked again with is_dir, and keep its warning quiet');

        mkdir($this->testCacheDir, 0755, true);
        RouteCache::startRegistration();
        RouteCache::register('GET', 'raced', 'C', 'm', false);
        $this->assertTrue(RouteCache::endRegistration());
    }

    public function testLegacyScanReportsNoMigrationCandidateWhenOnlySmartauthExposesRoutes(): void
    {
        global $conf;

        // An install where nothing has module_parts['smartauth'] to declare:
        // smartauth is the IdP and never declares it for itself, and modules
        // like offlinepropale register their routes inline in their own
        // pwa/api.php rather than through api/LocalRoutes.php. The filesystem
        // scan is the nominal path there, not a pending migration -- warning
        // asked the admin to re-enable modules that do not exist, once per API
        // request, for ever.
        $savedEnabled = $conf->global->MAIN_MODULE_SMARTAUTH ?? null;
        $conf->global->MAIN_MODULE_SMARTAUTH = 1;

        try {
            $ref = new \ReflectionMethod(RouteCache::class, 'legacyMigrationCandidates');
            $ref->setAccessible(true);

            $this->assertSame([], $ref->invoke(null, ['smartauth' => '/custom/smartauth/api/LocalRoutes.php']),
                'SmartAuth alone must not be reported as a module to migrate');
        } finally {
            if ($savedEnabled === null) {
                unset($conf->global->MAIN_MODULE_SMARTAUTH);
            } else {
                $conf->global->MAIN_MODULE_SMARTAUTH = $savedEnabled;
            }
        }
    }

    public function testLegacyScanReportsEnabledConsumerModuleAsMigrationCandidate(): void
    {
        global $conf;

        // The case the warning exists for: an enabled module exposes
        // api/LocalRoutes.php without declaring the part, so the day another
        // module declares it, its routes silently disappear.
        $savedCapmail = $conf->global->MAIN_MODULE_CAPMAIL ?? null;
        $savedDisabled = $conf->global->MAIN_MODULE_TESTMODULE ?? null;
        $conf->global->MAIN_MODULE_CAPMAIL = 1;
        unset($conf->global->MAIN_MODULE_TESTMODULE);

        try {
            $ref = new \ReflectionMethod(RouteCache::class, 'legacyMigrationCandidates');
            $ref->setAccessible(true);
            $candidates = $ref->invoke(null, [
                'smartauth' => '/custom/smartauth/api/LocalRoutes.php',
                'capmail' => '/custom/capmail/api/LocalRoutes.php',
                'testmodule' => '/custom/testmodule/api/LocalRoutes.php',
            ]);

            $this->assertSame(['capmail'], $candidates,
                'Only the enabled consumer module must be reported, not smartauth nor a disabled module');
        } finally {
            if ($savedCapmail === null) {
                unset($conf->global->MAIN_MODULE_CAPMAIL);
            } else {
                $conf->global->MAIN_MODULE_CAPMAIL = $savedCapmail;
            }
            if ($savedDisabled !== null) {
                $conf->global->MAIN_MODULE_TESTMODULE = $savedDisabled;
            }
        }
    }

    // ==================== registration mode tests ====================

    public function testStartRegistrationEntersRegistrationMode(): void
    {
        RouteCache::init('testmodule');
        $this->assertFalse(RouteCache::isRegistrationMode());

        RouteCache::startRegistration();
        $this->assertTrue(RouteCache::isRegistrationMode());

        // Clean up
        RouteCache::endRegistration();
    }

    public function testEndRegistrationExitsRegistrationMode(): void
    {
        RouteCache::init('testmodule');
        RouteCache::startRegistration();
        $this->assertTrue(RouteCache::isRegistrationMode());

        RouteCache::endRegistration();
        $this->assertFalse(RouteCache::isRegistrationMode());
    }

    public function testEndRegistrationWithoutStartReturnsFalse(): void
    {
        RouteCache::init('testmodule');
        $result = RouteCache::endRegistration();
        $this->assertFalse($result);
    }

    // ==================== register tests ====================

    public function testRegisterDoesNothingOutsideRegistrationMode(): void
    {
        RouteCache::init('testmodule');
        // Not in registration mode
        RouteCache::register('GET', '/test', 'TestClass', 'testMethod', false);

        // Start registration to check no routes were registered before
        RouteCache::startRegistration();
        RouteCache::endRegistration();

        // Cache should exist but be empty of the earlier route
        // (the earlier register call should have been ignored)
        $this->assertFalse(RouteCache::isRegistrationMode());
    }

    public function testRegisterAddsRouteInRegistrationMode(): void
    {
        RouteCache::init('testmodule');
        RouteCache::startRegistration();
        RouteCache::register('GET', '/users', 'UserController', 'index', false);
        RouteCache::register('POST', '/users', 'UserController', 'create', true);
        $result = RouteCache::endRegistration();

        $this->assertTrue($result);

        // Verify cache file was created
        $this->assertFileExists($this->testCacheFile);
    }

    // ==================== loadCache tests ====================

    public function testLoadCacheReturnsFalseWhenNoCacheFile(): void
    {
        RouteCache::init('testmodule');
        $result = RouteCache::loadCache();
        $this->assertFalse($result);
    }

    public function testLoadCacheReturnsTrueAfterRegistration(): void
    {
        RouteCache::init('testmodule');
        RouteCache::startRegistration();
        RouteCache::register('GET', '/test', 'TestClass', 'test', false);
        RouteCache::endRegistration();

        // Re-init to clear cached routes from memory
        RouteCache::init('testmodule');

        $result = RouteCache::loadCache();
        $this->assertTrue($result);
    }

    public function testLoadCacheReturnsTrueWhenAlreadyLoaded(): void
    {
        RouteCache::init('testmodule');
        RouteCache::startRegistration();
        RouteCache::register('GET', '/test', 'TestClass', 'test', false);
        RouteCache::endRegistration();

        RouteCache::init('testmodule');
        RouteCache::loadCache();

        // Second call should return true immediately
        $result = RouteCache::loadCache();
        $this->assertTrue($result);
    }

    // ==================== findRoute tests ====================

    public function testFindRouteReturnsNullWhenCacheNotLoaded(): void
    {
        RouteCache::init('testmodule');
        $result = RouteCache::findRoute('GET', '/test');
        $this->assertNull($result);
    }

    public function testFindRouteFindsStaticRoute(): void
    {
        RouteCache::init('testmodule');
        RouteCache::startRegistration();
        RouteCache::register('GET', '/users', 'UserController', 'index', false);
        RouteCache::endRegistration();

        RouteCache::init('testmodule');
        RouteCache::loadCache();

        $route = RouteCache::findRoute('GET', '/users');

        $this->assertNotNull($route);
        $this->assertEquals('UserController', $route['class']);
        $this->assertEquals('index', $route['function']);
        $this->assertFalse($route['protected']);
        $this->assertEquals([], $route['params']);
    }

    public function testFindRouteReturnNullForNonExistentRoute(): void
    {
        RouteCache::init('testmodule');
        RouteCache::startRegistration();
        RouteCache::register('GET', '/users', 'UserController', 'index', false);
        RouteCache::endRegistration();

        RouteCache::init('testmodule');
        RouteCache::loadCache();

        $route = RouteCache::findRoute('GET', '/nonexistent');
        $this->assertNull($route);
    }

    public function testFindRouteReturnNullForWrongMethod(): void
    {
        RouteCache::init('testmodule');
        RouteCache::startRegistration();
        RouteCache::register('GET', '/users', 'UserController', 'index', false);
        RouteCache::endRegistration();

        RouteCache::init('testmodule');
        RouteCache::loadCache();

        $route = RouteCache::findRoute('POST', '/users');
        $this->assertNull($route);
    }

    public function testFindRouteFindsDynamicRoute(): void
    {
        RouteCache::init('testmodule');
        RouteCache::startRegistration();
        RouteCache::register('GET', '/users/{id}', 'UserController', 'show', true);
        RouteCache::endRegistration();

        RouteCache::init('testmodule');
        RouteCache::loadCache();

        $route = RouteCache::findRoute('GET', '/users/123');

        $this->assertNotNull($route);
        $this->assertEquals('UserController', $route['class']);
        $this->assertEquals('show', $route['function']);
        $this->assertTrue($route['protected']);
        $this->assertEquals(['id' => '123'], $route['params']);
    }

    public function testFindRouteFindsDynamicRouteWithMultipleParams(): void
    {
        RouteCache::init('testmodule');
        RouteCache::startRegistration();
        RouteCache::register('GET', '/users/{userId}/posts/{postId}', 'PostController', 'show', true);
        RouteCache::endRegistration();

        RouteCache::init('testmodule');
        RouteCache::loadCache();

        $route = RouteCache::findRoute('GET', '/users/42/posts/99');

        $this->assertNotNull($route);
        $this->assertEquals('PostController', $route['class']);
        $this->assertEquals(['userId' => '42', 'postId' => '99'], $route['params']);
    }

    // ==================== clearCache tests ====================

    public function testClearCacheDeletesCacheFile(): void
    {
        RouteCache::init('testmodule');
        RouteCache::startRegistration();
        RouteCache::register('GET', '/test', 'TestClass', 'test', false);
        RouteCache::endRegistration();

        $this->assertFileExists($this->testCacheFile);

        $result = RouteCache::clearCache();

        $this->assertTrue($result);
        $this->assertFileDoesNotExist($this->testCacheFile);
    }

    public function testClearCacheReturnsTrueWhenNoCacheFile(): void
    {
        RouteCache::init('testmodule');
        $result = RouteCache::clearCache();
        $this->assertTrue($result);
    }

    public function testClearCacheResetsCachedRoutesInMemory(): void
    {
        RouteCache::init('testmodule');
        RouteCache::startRegistration();
        RouteCache::register('GET', '/test', 'TestClass', 'test', false);
        RouteCache::endRegistration();

        RouteCache::init('testmodule');
        RouteCache::loadCache();

        $this->assertNotNull(RouteCache::getCachedRoutes());

        RouteCache::clearCache();

        $this->assertNull(RouteCache::getCachedRoutes());
    }

    // ==================== getCachedRoutes tests ====================

    public function testGetCachedRoutesReturnsNullBeforeLoad(): void
    {
        RouteCache::init('testmodule');
        $this->assertNull(RouteCache::getCachedRoutes());
    }

    public function testGetCachedRoutesReturnsArrayAfterLoad(): void
    {
        RouteCache::init('testmodule');
        RouteCache::startRegistration();
        RouteCache::register('GET', '/test', 'TestClass', 'test', false);
        RouteCache::endRegistration();

        RouteCache::init('testmodule');
        RouteCache::loadCache();

        $routes = RouteCache::getCachedRoutes();
        $this->assertIsArray($routes);
        $this->assertArrayHasKey('static', $routes);
        $this->assertArrayHasKey('dynamic', $routes);
    }

    // ==================== route optimization tests ====================

    public function testStaticRoutesUseHashLookup(): void
    {
        RouteCache::init('testmodule');
        RouteCache::startRegistration();
        RouteCache::register('GET', '/api/health', 'HealthController', 'check', false);
        RouteCache::register('POST', '/api/login', 'AuthController', 'login', false);
        RouteCache::endRegistration();

        RouteCache::init('testmodule');
        RouteCache::loadCache();

        $routes = RouteCache::getCachedRoutes();

        $this->assertArrayHasKey('GET:/api/health', $routes['static']);
        $this->assertArrayHasKey('POST:/api/login', $routes['static']);
    }

    public function testDynamicRoutesUseRegexMatching(): void
    {
        RouteCache::init('testmodule');
        RouteCache::startRegistration();
        RouteCache::register('GET', '/users/{id}', 'UserController', 'show', true);
        RouteCache::register('DELETE', '/users/{id}', 'UserController', 'delete', true);
        RouteCache::endRegistration();

        RouteCache::init('testmodule');
        RouteCache::loadCache();

        $routes = RouteCache::getCachedRoutes();

        $this->assertArrayHasKey('GET', $routes['dynamic']);
        $this->assertArrayHasKey('DELETE', $routes['dynamic']);
        $this->assertCount(1, $routes['dynamic']['GET']);
        $this->assertCount(1, $routes['dynamic']['DELETE']);
    }

    // ==================== protected route tests ====================

    public function testProtectedFlagIsPreserved(): void
    {
        RouteCache::init('testmodule');
        RouteCache::startRegistration();
        RouteCache::register('GET', '/public', 'Controller', 'publicMethod', false);
        RouteCache::register('GET', '/private', 'Controller', 'privateMethod', true);
        RouteCache::endRegistration();

        RouteCache::init('testmodule');
        RouteCache::loadCache();

        $publicRoute = RouteCache::findRoute('GET', '/public');
        $privateRoute = RouteCache::findRoute('GET', '/private');

        $this->assertFalse($publicRoute['protected']);
        $this->assertTrue($privateRoute['protected']);
    }

    // ==================== robustness ====================

    /**
     * A consumer module shipping a LocalRoutes.php with a syntax error must
     * not take the whole router down: ParseError is not an Exception.
     */
    public function testABrokenLocalRoutesFileIsSkipped(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'smartauth-routes-');
        file_put_contents($file, "<?php\nthis is not php(;\n");
        try {
            $m = new \ReflectionMethod(RouteCache::class, 'includeRoutesFile');
            $m->setAccessible(true);
            $this->assertFalse($m->invoke(null, $file));
        } finally {
            @unlink($file);
        }
    }

    /**
     * routes.php is included by concurrent requests: it must be replaced in
     * one step (temp file + rename), never rewritten in place.
     */
    public function testCacheFileIsReplacedAtomically(): void
    {
        $m = new \ReflectionMethod(RouteCache::class, 'saveCache');
        $lines = file($m->getFileName());
        $body = implode('', array_slice($lines, $m->getStartLine() - 1, $m->getEndLine() - $m->getStartLine() + 1));

        $this->assertDoesNotMatchRegularExpression('/file_put_contents\(\$cacheFile/', $body);
        $this->assertStringContainsString('rename(', $body);

        RouteCache::startRegistration();
        RouteCache::register('GET', 'atomic', 'C', 'm', false);
        $this->assertTrue(RouteCache::endRegistration());
        $this->assertFileExists($this->testCacheFile);
        $this->assertSame([basename($this->testCacheFile)], array_values(array_diff(scandir($this->testCacheDir), ['.', '..'])));
    }
}
