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

/**
 * Test mapper publishing one integer extrafield of Societe.
 */
class DmExtrafieldZeroMapper extends dmBase
{
    protected $type = 'object';
    protected $dolibarrClassName = 'Societe';
    protected $parentTableElementToUseForExtraFields = 'societe';
    protected $listOfPublishedFields = [
        'rowid'          => 'id',
        'name'           => 'name',
        'options_efzero' => 'ef_zero',
    ];
}

/**
 * @covers \SmartAuth\DolibarrMapping\dmBase
 */
class DmExtrafieldExportTest extends DolibarrRealTestCase
{
    /** @var int */
    private $socId = 0;

    protected function setUp(): void
    {
        global $extrafields;

        parent::setUp();
        require_once DOL_DOCUMENT_ROOT . '/societe/class/societe.class.php';
        require_once DOL_DOCUMENT_ROOT . '/core/class/extrafields.class.php';

        (new \ExtraFields($this->db))->addExtraField('efzero', 'EF zero', 'int', 1700, 10, 'societe');
        if (!isset($extrafields) || !is_object($extrafields)) {
            $extrafields = new \ExtraFields($this->db);
        }
        $extrafields->fetch_name_optionals_label('societe', true);
    }

    protected function tearDown(): void
    {
        if ($this->socId > 0) {
            $this->db->query("DELETE FROM " . MAIN_DB_PREFIX . "societe_extrafields WHERE fk_object = " . $this->socId);
            $this->db->query("DELETE FROM " . MAIN_DB_PREFIX . "societe WHERE rowid = " . $this->socId);
        }
        parent::tearDown();
    }

    /**
     * 0 is a value: an extrafield holding it is exported, like the native
     * fields (the strict null check of exportMappedData()).
     */
    public function testAnExtrafieldHoldingZeroIsExported(): void
    {
        $soc = $this->createTestSociete(['name' => 'EF zero ' . uniqid()]);
        $this->socId = (int) $soc->id;
        $soc->array_options['options_efzero'] = 0;
        $this->assertGreaterThanOrEqual(0, $soc->insertExtraFields());

        $loaded = new \Societe($this->db);
        $loaded->fetch($this->socId);
        $mapped = (new DmExtrafieldZeroMapper())->exportMappedData($loaded);

        $this->assertTrue(property_exists($mapped, 'ef_zero'), 'the extrafield holding 0 was dropped');
        $this->assertEquals(0, $mapped->ef_zero);
    }

    /**
     * Labels go into JSON: no HTML entities.
     */
    public function testMapperLabelsAreNotHtmlEncoded(): void
    {
        $src = (string) file_get_contents(dirname(__DIR__, 3) . '/dolMapping/dmTrait.php');
        $code = preg_replace('#^\s*(//|\*).*$#m', '', $src);
        $this->assertDoesNotMatchRegularExpression('/\$langs->trans\(/', $code);
    }
}
