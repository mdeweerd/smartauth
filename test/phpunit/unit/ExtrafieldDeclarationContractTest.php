<?php

/**
 * The extrafields that modSmartauth::init() declares must fit in
 * llx_extrafields.type, a varchar(8). "mediumtext" did not: on MySQL/MariaDB
 * the declaration failed (strict mode) or was truncated to "mediumte", the
 * column was created anyway, and updateExtraField() then refused to write
 * smartmaker_annotations: no photo annotation was ever saved. The SQLite
 * integration suite cannot see it, SQLite ignores varchar lengths.
 *
 * Copyright (c) 2026 Solauv
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Affero General Public License as
 * published by the Free Software Foundation, either version 3 of the
 * License, or (at your option) any later version.
 */

namespace SmartAuth\Tests\Unit;

use PHPUnit\Framework\TestCase;
use SmartAuth\Api\AnnotationsHelper;

/**
 * @coversNothing
 */
class ExtrafieldDeclarationContractTest extends TestCase
{
    public function testDeclaredTypesFitTheTypeColumn(): void
    {
        $root = dirname(__DIR__, 3);
        $src = (string) file_get_contents($root . '/core/modules/modSmartauth.class.php');

        // addExtraField('<name>', '<label>', '<type>', ...)
        preg_match_all("#addExtraField\\(\\s*'([^']+)',\\s*'[^']*',\\s*'([^']+)'#", $src, $m, PREG_SET_ORDER);
        $this->assertNotEmpty($m, 'no addExtraField() call found in modSmartauth');

        foreach ($m as [, $name, $type]) {
            $this->assertLessThanOrEqual(8, strlen($type), "extrafield '$name' is declared with type '$type', longer than llx_extrafields.type (varchar(8))");
        }
    }

    /**
     * smartmaker_annotations is a "text" column on a new install (64 KB on
     * MySQL/MariaDB): a larger accepted payload would be refused or
     * truncated by the database instead of by AnnotationsHelper.
     */
    public function testAnnotationsCapFitsATextColumn(): void
    {
        $root = dirname(__DIR__, 3);
        $src = (string) file_get_contents($root . '/core/modules/modSmartauth.class.php');

        $this->assertMatchesRegularExpression("#addExtraField\\(\\s*'smartmaker_annotations',\\s*'[^']*',\\s*'text'#", $src);
        $this->assertLessThanOrEqual(65535, AnnotationsHelper::MAX_PAYLOAD_BYTES);
    }

    /**
     * The 64 KB cap still holds the largest set AnnotationsHelper keeps:
     * MAX_ANNOTATIONS_PER_FILE part annotations with a realistic ref and label.
     */
    public function testCapHoldsAFullSetOfPartAnnotations(): void
    {
        $annotations = [];
        for ($i = 0; $i < AnnotationsHelper::MAX_ANNOTATIONS_PER_FILE; $i++) {
            $annotations[] = [
                'id' => 'ann-1792661749112-' . str_pad((string) $i, 6, '0', STR_PAD_LEFT),
                'type' => 'product',
                'x' => 49.123456,
                'y' => 50.654321,
                'payload' => ['product_id' => 12345, 'qty' => 1.5, 'ref' => 'REF-ROULEMENT-6204', 'label' => 'Roulement à billes 6204 2RS étanche'],
            ];
        }
        $json = json_encode(AnnotationsHelper::sanitize($annotations), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);

        $this->assertLessThan(AnnotationsHelper::MAX_PAYLOAD_BYTES, strlen($json));
    }
}
