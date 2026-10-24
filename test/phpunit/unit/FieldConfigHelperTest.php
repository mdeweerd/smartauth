<?php

namespace SmartAuth\Tests\Unit;

use PHPUnit\Framework\TestCase;
use SmartAuth\Api\FieldConfigHelper;

/**
 * Settings of the PWA fields (llx_smartauth_fieldconfig): which fields have
 * some, their defaults and bounds, and the merge of a stored row with them.
 * The database is a stub answering the SELECT of get().
 *
 * @covers \SmartAuth\Api\FieldConfigHelper
 */
class FieldConfigHelperTest extends TestCase
{
    /** @var mixed */
    private $savedDb;

    protected function setUp(): void
    {
        global $conf, $db;

        if (!is_object($conf)) {
            $conf = new \stdClass();
        }
        $conf->entity = 1;
        $this->savedDb = $db;
        FieldConfigHelper::clearCache();
    }

    protected function tearDown(): void
    {
        global $db;

        $db = $this->savedDb;
        FieldConfigHelper::clearCache();
    }

    /**
     * Database stub returning one stored params value, or failing.
     *
     * @param string|null $params Stored JSON, null for no row
     * @param bool        $fails  Make the query fail (missing table)
     * @return object
     */
    private function dbReturning($params, bool $fails = false)
    {
        return new class ($params, $fails) {
            /** @var string|null */
            private $params;
            /** @var bool */
            private $fails;
            /** @var list<string> */
            public $queries = [];

            /**
             * @param string|null $params
             * @param bool        $fails
             */
            public function __construct($params, $fails)
            {
                $this->params = $params;
                $this->fails = $fails;
            }

            /**
             * @param string $sql
             * @return bool|string
             */
            public function query($sql)
            {
                $this->queries[] = $sql;
                return $this->fails ? false : 'resql';
            }

            /**
             * @param mixed $resql
             * @return object|null
             */
            public function fetch_object($resql)
            {
                return $this->params === null ? null : (object) ['params' => $this->params];
            }

            /**
             * @param mixed $resql
             * @return void
             */
            public function free($resql)
            {
            }

            /**
             * @param string $s
             * @return string
             */
            public function escape($s)
            {
                return addslashes($s);
            }

            /**
             * @return string
             */
            public function lasterror()
            {
                return "Table 'llx_smartauth_fieldconfig' doesn't exist";
            }
        };
    }

    public function testOnlyKnownPrefixesHaveSettings(): void
    {
        $this->assertSame('smartlistphoto_', FieldConfigHelper::typeOf('smartlistphoto_avant'));
        $this->assertSame('smartlistphoto_', FieldConfigHelper::typeOf('options_smartlistphoto_avant'));
        $this->assertNull(FieldConfigHelper::typeOf('smartlistphoto_'));
        $this->assertNull(FieldConfigHelper::typeOf('smartphoto_avant'));
        $this->assertNull(FieldConfigHelper::typeOf('note'));
        $this->assertNull(FieldConfigHelper::typeOf(null));
        $this->assertSame([], FieldConfigHelper::get('fichinter', 'smartphoto_avant'));
    }

    public function testNormalizeBoundsAndDefaults(): void
    {
        $this->assertSame(['max' => 20], FieldConfigHelper::normalize('smartlistphoto_', []));
        $this->assertSame(['max' => 15], FieldConfigHelper::normalize('smartlistphoto_', ['max' => 15]));
        // A posted form gives strings.
        $this->assertSame(['max' => 15], FieldConfigHelper::normalize('smartlistphoto_', ['max' => '15']));
        $this->assertSame(['max' => 100], FieldConfigHelper::normalize('smartlistphoto_', ['max' => 500]));
        $this->assertSame(['max' => 1], FieldConfigHelper::normalize('smartlistphoto_', ['max' => 0]));
        $this->assertSame(['max' => 20], FieldConfigHelper::normalize('smartlistphoto_', ['max' => 'abc']));
        // Unknown settings are dropped.
        $this->assertSame(['max' => 20], FieldConfigHelper::normalize('smartlistphoto_', ['other' => 1]));
        $this->assertSame(['max' => 20], FieldConfigHelper::normalize('smartlistphoto_', 'not an array'));
    }

    public function testGetMergesTheStoredRowWithTheDefaults(): void
    {
        global $db;

        $db = $this->dbReturning('{"max":15}');
        $this->assertSame(['max' => 15], FieldConfigHelper::get('fichinter', 'options_smartlistphoto_avant'));
        $this->assertStringContainsString("element = 'fichinter' AND field = 'smartlistphoto_avant'", $db->queries[0]);

        // Cached for the request: no second query.
        FieldConfigHelper::get('fichinter', 'smartlistphoto_avant');
        $this->assertCount(1, $db->queries);
    }

    public function testGetFallsBackToTheDefaults(): void
    {
        global $db;

        // No row for the field.
        $db = $this->dbReturning(null);
        $this->assertSame(['max' => 20], FieldConfigHelper::get('fichinter', 'smartlistphoto_avant'));

        // Table not created yet (module updated, not reactivated).
        FieldConfigHelper::clearCache();
        $db = $this->dbReturning(null, true);
        $this->assertSame(['max' => 20], FieldConfigHelper::get('fichinter', 'smartlistphoto_avant'));

        // Corrupted row.
        FieldConfigHelper::clearCache();
        $db = $this->dbReturning('{not json');
        $this->assertSame(['max' => 20], FieldConfigHelper::get('fichinter', 'smartlistphoto_avant'));
    }

    public function testSetRefusesAFieldWithoutSettings(): void
    {
        $this->assertFalse(FieldConfigHelper::set('fichinter', 'smartphoto_avant', ['max' => 3], 1));
        $this->assertFalse(FieldConfigHelper::set("fichinter' OR 1=1", 'smartlistphoto_avant', ['max' => 3], 1));
    }
}
