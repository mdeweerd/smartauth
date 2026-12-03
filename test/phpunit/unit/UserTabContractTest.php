<?php

/**
 * Static contract tests for user_tab.php (SmartAuth tab of the Dolibarr user card).
 *
 * A Dolibarr page cannot be re-included in a test process (function
 * redeclaration -> Fatal), so what is not visible over HTTP is locked here by
 * reading the source and asserting the contract with regexes:
 *
 *   - the install column keeps its three states,
 *   - no deprecated $user->rights-> property access survives (DOL23: hasRight()),
 *   - the doActions hook runs once.
 *
 * The actions of the tab and of its sub-tabs (revoke, delete, rename, scope of
 * each list, rights) are locked over HTTP by test/phpunit/http/UserTabHttpTest.
 *
 * A companion test checks fr_FR/en_US parity of the translation keys the tab
 * and its sub-tabs use.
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
class UserTabContractTest extends TestCase
{
    /** @var string */
    private static $source = '';

    /** @var string */
    private static $pagePath = '';

    /** @var string Shared helpers of the tab (access rules, header, sub-tabs) */
    private static $libSource = '';

    public static function setUpBeforeClass(): void
    {
        self::$pagePath = dirname(__DIR__, 3) . '/user_tab.php';
        $content = file_get_contents(self::$pagePath);
        self::$source = $content === false ? '' : $content;
        $lib = file_get_contents(dirname(__DIR__, 3) . '/lib/smartauth_user.lib.php');
        self::$libSource = $lib === false ? '' : $lib;
    }

    public function testPageSourceIsReadable(): void
    {
        $this->assertFileExists(self::$pagePath);
        $this->assertNotSame('', self::$source, 'user_tab.php source must be readable');
        $this->assertNotSame('', self::$libSource, 'lib/smartauth_user.lib.php source must be readable');
    }

    /**
     * The install column must keep THREE distinct states. Collapsing the
     * NULL case ("the app never reported") into "not installed" would
     * label every legacy device as uninstalled, which is exactly the
     * conclusion the monotonic install_mode exists to avoid.
     */
    public function testInstallColumnKeepsUnknownDistinctFromNotInstalled(): void
    {
        $this->assertStringContainsString(
            'SmartAuthUserDevice::INSTALL_STANDALONE',
            self::$source,
            'the installed state must be compared against the class constant'
        );
        $this->assertStringContainsString(
            'SmartAuthUserDevice::INSTALL_BROWSER',
            self::$source,
            'the browser state must be compared against the class constant'
        );
        $this->assertStringContainsString(
            'SmartAuthUserDeviceInstalledUnknown',
            self::$source,
            'a device that never reported must read "unknown", not "not installed"'
        );
    }

    /**
     * DOL23: no deprecated $user->rights-> property access in the tab nor in
     * the access rules it shares with its sub-tabs. Capabilities must go
     * through hasRight().
     */
    public function testNoDeprecatedRightsPropertyAccess(): void
    {
        $this->assertDoesNotMatchRegularExpression(
            '/->rights->/',
            self::$source . self::$libSource,
            'Deprecated $user->rights-> access is forbidden (use hasRight())'
        );
        $this->assertStringContainsString('->hasRight(', self::$libSource, 'Capabilities must be resolved via hasRight()');
    }

    /**
     * Translation-key parity: every key the tab and its sub-tabs use for their
     * titles and actions must exist in BOTH fr_FR and en_US.
     *
     * @dataProvider provideContractTranslationKeys
     */
    public function testTranslationKeyParity(string $key): void
    {
        $root = dirname(__DIR__, 3);
        $fr = $root . '/langs/fr_FR/smartauth.lang';
        $en = $root . '/langs/en_US/smartauth.lang';

        $this->assertTrue($this->langHasKey($fr, $key), "Missing key '$key' in fr_FR/smartauth.lang");
        $this->assertTrue($this->langHasKey($en, $key), "Missing key '$key' in en_US/smartauth.lang");
    }

    /**
     * @return array<int,array{0:string}>
     */
    public static function provideContractTranslationKeys(): array
    {
        $keys = [
            'SmartAuthUserTabDevices',
            'SmartAuthUserTabTokens',
            'SmartAuthUserTabLogs',
            'TokensMassRevoked',
            'TokenNotFound',
            'RenameDevice',
            'DeviceRenamed',
            'ViewHistory',
            'SmartAuthUserDeviceRenameRefused',
            'SmartAuthUserDeviceMassRevoke',
            'SmartAuthUserDeviceMassRevoked',
            'SmartAuthUserDeviceMassDeleted',
            'SmartAuthUserDeviceInstalled',
            'SmartAuthUserDeviceInstalledYes',
            'SmartAuthUserDeviceInstalledYesNoDate',
            'SmartAuthUserDeviceInstalledNo',
            'SmartAuthUserDeviceInstalledUnknown',
        ];
        return array_map(static function ($k) {
            return [$k];
        }, $keys);
    }

    private function langHasKey(string $file, string $key): bool
    {
        if (!is_file($file)) {
            return false;
        }
        $content = file_get_contents($file);
        if ($content === false) {
            return false;
        }
        return (bool) preg_match('/^' . preg_quote($key, '/') . '=/m', $content);
    }

    /**
     * $caneditpassword was computed from a misspelt right ("passsword") and
     * never read: dead code that looked like a permission check.
     */
    public function testNoDeadPasswordPermission(): void
    {
        $this->assertStringNotContainsString('passsword', self::$source);
        $this->assertStringNotContainsString('$caneditpassword', self::$source);
    }

    /**
     * doActions ran twice per request, the first time with the parameters of
     * a thirdparty card: hooks acted twice on the same POST.
     */
    public function testDoActionsHookRunsOnce(): void
    {
        $this->assertSame(1, substr_count(self::$source, "executeHooks('doActions'"));
        $this->assertStringNotContainsString("array('id' => \$socid)", self::$source);
    }
}
