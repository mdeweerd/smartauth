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

use SmartAuth\DolibarrMapping\dmBase;
use SmartAuth\DolibarrMapping\dmTrait;

/**
 * dmBase composes dmTrait once. A mapper re-applying the trait got its own
 * copy of the private state: boot() filled the child's copy while dmBase
 * methods read the base one, always empty.
 *
 * @coversNothing
 */
class DmTraitCompositionTest extends DolibarrRealTestCase
{
    public function testMappersDoNotReapplyTheTrait(): void
    {
        $offenders = [];
        foreach (glob(dirname(__DIR__, 3) . '/dolMapping/dm*.php') as $file) {
            $name = basename($file, '.php');
            if (in_array($name, ['dmBase', 'dmTrait'], true)) {
                continue;
            }
            if (preg_match('/^\s*use dmTrait;/m', (string) file_get_contents($file))) {
                $offenders[] = $name;
            }
        }
        $this->assertSame([], $offenders);
    }

    /**
     * What objectDesc() learns about foreign keys is what dmBase reads.
     */
    public function testBaseSeesTheForeignKeysTheMapperLoaded(): void
    {
        $mapper = new \SmartAuth\DolibarrMapping\dmInvoice();
        $mapper->objectDesc();

        $seenByBase = (new \ReflectionProperty(dmBase::class, 'listOfForeignKeys'));
        $seenByBase->setAccessible(true);
        $this->assertNotEmpty($seenByBase->getValue($mapper));
    }

    /**
     * A mapper may read the mapping state in its own methods (dsd
     * dmMemberProfile and smartInterventions dmSmartinter post-process
     * _cacheDesc): without re-applying the trait, that state must be
     * reachable from a subclass.
     */
    public function testASubclassReadsTheStateFilledByTheBase(): void
    {
        $mapper = new class () extends \SmartAuth\DolibarrMapping\dmInvoice {
            public function seenForeignKeys()
            {
                return $this->listOfForeignKeys;
            }

            public function seenDescription()
            {
                return $this->_cacheDesc;
            }
        };
        $mapper->objectDesc();

        $this->assertNotEmpty($mapper->seenForeignKeys());
        $this->assertIsObject($mapper->seenDescription());
    }
}
