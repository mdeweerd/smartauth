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
}
