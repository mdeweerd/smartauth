<?php

/**
 * Copyright (c) 2026 Eric Seigne <eric.seigne@cap-rel.fr>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Affero General Public License as
 * published by the Free Software Foundation, either version 3 of the
 * License, or (at your option) any later version.
 */

namespace SmartAuth\Tests\IntegrationDolibarr;

dol_include_once('/smartauth/class/smartauth.class.php');
dol_include_once('/smartauth/class/smartlogs.class.php');

/**
 * Tokens and logs have no reference and no validation step: the generated
 * ModuleBuilder methods for it could only fail (UPDATE on a missing ref
 * column, numbering addon that does not exist).
 *
 * @coversNothing
 */
class DeadModuleBuilderCodeTest extends DolibarrRealTestCase
{
    public function testTokenAndLogClassesHaveNoValidationStep(): void
    {
        foreach ([\SmartAuth::class => ['validate', 'getNextNumRef'], \SmartLogs::class => ['validate', 'getNextNumRef', 'doScheduledJob']] as $class => $methods) {
            foreach ($methods as $method) {
                $this->assertFalse(method_exists($class, $method), "$class::$method is dead code");
            }
        }
    }

    /**
     * There is no post_logout_redirect_uris column: a post-logout target is
     * matched against the redirect URIs, and no accessor pretends otherwise.
     */
    public function testNoAccessorForAMissingPostLogoutColumn(): void
    {
        dol_include_once('/smartauth/class/smartauthoauthclient.class.php');
        $this->assertFalse(method_exists(\SmartAuthOAuthClient::class, 'getPostLogoutRedirectUrisArray'));
    }

    /**
     * fetchAll(), the scopes accessors and the status badge exist once, in
     * class/smartauthobjecttraits.class.php.
     */
    public function testSharedMethodsComeFromTheTraits(): void
    {
        $expect = [
            'SmartAuth' => ['fetchAll' => 'SmartAuthFetchAllTrait', 'LibStatut' => 'SmartAuthStatusLabelTrait'],
            'SmartAuthDevices' => ['fetchAll' => 'SmartAuthFetchAllTrait', 'LibStatut' => 'SmartAuthStatusLabelTrait'],
            'SmartLogs' => ['fetchAll' => 'SmartAuthFetchAllTrait', 'LibStatut' => 'SmartAuthStatusLabelTrait'],
            'SmartAuthOAuthToken' => ['fetchAll' => 'SmartAuthFetchAllTrait', 'getScopesArray' => 'SmartAuthScopesTrait'],
            'SmartAuthOAuthClient' => ['fetchAll' => 'SmartAuthFetchAllTrait'],
            'SmartAuthPushLog' => ['fetchAll' => 'SmartAuthFetchAllTrait'],
            'SmartAuthOAuthCode' => ['getScopesArray' => 'SmartAuthScopesTrait'],
            'SmartAuthOAuthConsent' => ['getScopesArray' => 'SmartAuthScopesTrait'],
        ];
        foreach ($expect as $class => $methods) {
            dol_include_once('/smartauth/class/' . strtolower($class) . '.class.php');
            foreach ($methods as $method => $trait) {
                $declaring = (new \ReflectionMethod($class, $method))->getFileName();
                $this->assertStringEndsWith('smartauthobjecttraits.class.php', $declaring, "$class::$method must come from $trait");
            }
        }
    }
}
