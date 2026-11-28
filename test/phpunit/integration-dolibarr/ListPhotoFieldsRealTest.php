<?php

/**
 * Photo list fields (smartlistphoto_) against the real Dolibarr schema:
 * read back through a mapper, ordering, deletion, and the purge of the
 * settings of deleted extrafields.
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 */

namespace SmartAuth\Tests\IntegrationDolibarr;

use SmartAuth\Api\FieldConfigHelper;
use SmartAuth\Api\ListPhotoHelper;
use SmartAuth\DolibarrMapping\dmBase;
use SmartAuth\DolibarrMapping\dmHelper;
use SmartAuth\DolibarrMapping\dmTrait;

require_once DOL_DOCUMENT_ROOT . '/core/lib/files.lib.php';
require_once DOL_DOCUMENT_ROOT . '/projet/class/project.class.php';

/**
 * Mapper publishing two photo list fields of a project.
 */
class ListPhotoTestMapper extends dmBase
{
    use dmTrait;

    protected $type = "object";

    protected $listOfPublishedFields = [
        'rowid' => 'id',
        'options_smartlistphoto_avant' => 'avant',
        'options_smartlistphoto_apres' => 'apres',
    ];

    /**
     * Skip boot(), which needs the full field definitions of a real class.
     *
     * @param \DoliDB $db Database handler
     */
    public function __construct($db)
    {
        $this->_db = $db;
        $this->_dolmapping = new dmHelper();
        $this->_dolmapclassname = static::class;
        $this->_dolobjectclassname = 'Project';
        $this->_cacheDesc = new \stdClass();
    }
}

/**
 * Mapper of a companion object whose extrafields, and therefore whose photo
 * lists, belong to the parent project: the case of a module class extending
 * a core object with its own table (Smartinter over Fichinter).
 */
class ListPhotoCompanionTestMapper extends ListPhotoTestMapper
{
    protected $parentTableElementToUseForExtraFields = 'projet';
}

/**
 * @covers \SmartAuth\Api\ListPhotoHelper
 * @covers \SmartAuth\Api\FieldConfigHelper::deleteOrphans
 */
class ListPhotoFieldsRealTest extends DolibarrRealTestCase
{
    /**
     * Directory of the test photos. Under DOL_DATA_ROOT, as the object
     * directories are in production: llx_ecm_files.filepath is relative to
     * it, while the harness moves $conf->project->multidir_output out of it.
     *
     * @var string
     */
    private $baseDir;

    /** @var list<int> Fake object ids whose ecm rows are removed in tearDown() */
    private $objectIds = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->baseDir = DOL_DATA_ROOT . '/smartauth/test-listphoto-' . getmypid();
    }

    protected function tearDown(): void
    {
        $this->db->query("DROP TRIGGER IF EXISTS smartauth_test_block_ecm_delete");
        dol_delete_dir_recursive($this->baseDir, 0, 1);
        foreach ($this->objectIds as $id) {
            $this->deleteRows('ecm_files', ['src_object_id' => $id]);
        }
        $this->deleteRows('extrafields', ['elementtype' => 'projet', 'name' => 'smartlistphoto_kept']);
        $this->db->query("DELETE FROM " . MAIN_DB_PREFIX . "smartauth_fieldconfig");
        FieldConfigHelper::clearCache();
        parent::tearDown();
    }

    /**
     * A project that is not saved: indexing a file only needs its id, ref
     * and table_element.
     */
    private function project(int $id): \Project
    {
        $project = new \Project($this->db);
        $project->id = $id;
        $project->ref = $this->uniqueRef('PJ');
        $this->objectIds[] = $id;
        return $project;
    }

    /**
     * Store a photo the way Dolibarr indexes an uploaded file of the object.
     *
     * @return int llx_ecm_files rowid
     */
    private function addPhoto(\Project $project, string $field, string $uid): int
    {
        $dir = $this->baseDir . '/' . $project->ref;
        dol_mkdir($dir);
        $file = ListPhotoHelper::basename($field, $uid) . '.jpg';
        file_put_contents($dir . '/' . $file, 'jpg');
        $ecmId = addFileIntoDatabaseIndex($dir, $file, '', 'uploaded', 0, $project);
        $this->assertGreaterThan(0, $ecmId, "indexing $file");
        return (int) $ecmId;
    }

    /**
     * Dolibarr indexes the files of a project under its table_element
     * ("projet"), not its element ("project"): the mapper must find them.
     */
    public function testMapperReadsThePhotosOfAProject(): void
    {
        $project = $this->project(910001);
        $this->addPhoto($project, 'smartlistphoto_avant', 'aaaaaa1');
        $this->addPhoto($project, 'smartlistphoto_avant', 'aaaaaa2');
        $this->addPhoto($project, 'smartlistphoto_apres', 'bbbbbb1');

        $mapped = (new ListPhotoTestMapper($this->db))->exportMappedData($project);

        $this->assertSame(['aaaaaa1', 'aaaaaa2'], array_column($mapped->avant, 'uid'));
        $this->assertSame(['bbbbbb1'], array_column($mapped->apres, 'uid'));
        $this->assertSame('projet', $mapped->avant[0]['element']);
        $this->assertArrayNotHasKey('filepath', $mapped->avant[0], 'filepath is a server-side detail');
    }

    /**
     * An object published through a companion class has its own
     * table_element and names the Dolibarr object its files belong to in
     * parentElementToUseForExtraFields (SmartInterventions publishes a
     * fichinter through Smartinter): the photos are read under the
     * table_element of that object, not of the companion.
     */
    public function testMapperReadsThePhotosOfTheParentElementOfACompanion(): void
    {
        $project = $this->project(910005);
        $this->addPhoto($project, 'smartlistphoto_avant', 'cccccc1');
        $this->addPhoto($project, 'smartlistphoto_avant', 'cccccc2');

        $companion = new class ($this->db) extends \Project {
            /** @var string */
            public $element = 'listphoto_companion';
            /** @var string */
            public $table_element = 'listphoto_companion';
            /** @var string */
            public $parentElementToUseForExtraFields = 'project';
        };
        $companion->id = $project->id;
        $companion->ref = $project->ref;

        $mapped = (new ListPhotoTestMapper($this->db))->exportMappedData($companion);

        $this->assertSame(['cccccc1', 'cccccc2'], array_column($mapped->avant, 'uid'));
        $this->assertSame('projet', $mapped->avant[0]['element']);
    }

    /**
     * A field without photo is an empty list, never the raw column value.
     */
    public function testFieldWithoutPhotoIsAnEmptyList(): void
    {
        $project = $this->project(910002);
        $project->array_options = ['options_smartlistphoto_avant' => '3'];

        $mapped = (new ListPhotoTestMapper($this->db))->exportMappedData($project);

        $this->assertSame([], $mapped->avant);
        $this->assertSame([], $mapped->apres);
    }

    /**
     * The per-export cache never serves a photo list read by a previous
     * export of the same mapper.
     */
    public function testNextExportSeesPhotosAddedSinceThePreviousOne(): void
    {
        $project = $this->project(910003);
        $mapper = new ListPhotoTestMapper($this->db);
        $this->assertSame([], $mapper->exportMappedData($project)->avant);

        $this->addPhoto($project, 'smartlistphoto_avant', 'cccccc1');

        $this->assertSame(['cccccc1'], array_column($mapper->exportMappedData($project)->avant, 'uid'));
    }

    /**
     * Positions drive the order; with the object type given, a row of
     * another object type sharing the id is left alone.
     */
    public function testSetPositionOrdersAndStaysOnItsObjectType(): void
    {
        $project = $this->project(910004);
        $first = $this->addPhoto($project, 'smartlistphoto_avant', 'dddddd1');
        $second = $this->addPhoto($project, 'smartlistphoto_avant', 'dddddd2');

        $this->assertTrue(ListPhotoHelper::setPosition($this->db, $first, 910004, 2, 'projet'));
        $this->assertTrue(ListPhotoHelper::setPosition($this->db, $second, 910004, 1, 'projet'));
        $lists = ListPhotoHelper::listForObject($this->db, 'projet', 910004);
        $this->assertSame(['dddddd2', 'dddddd1'], array_column($lists['smartlistphoto_avant'], 'uid'));

        $this->assertTrue(ListPhotoHelper::setPosition($this->db, $first, 910004, 9, 'fichinter'));
        $lists = ListPhotoHelper::listForObject($this->db, 'projet', 910004);
        $this->assertSame(2, $lists['smartlistphoto_avant'][1]['position']);
    }

    /**
     * Deleting a photo removes its file and its llx_ecm_files row, and
     * leaves the other photos of the field.
     */
    public function testDeleteRemovesFileAndIndex(): void
    {
        global $user;

        $project = $this->project(910005);
        $this->addPhoto($project, 'smartlistphoto_avant', 'eeeeee1');
        $this->addPhoto($project, 'smartlistphoto_avant', 'eeeeee2');
        $photos = ListPhotoHelper::listForObject($this->db, 'projet', 910005)['smartlistphoto_avant'];
        $path = DOL_DATA_ROOT . '/' . $photos[0]['filepath'] . '/' . $photos[0]['filename'];
        $this->assertFileExists($path);

        $this->assertTrue(ListPhotoHelper::delete($this->db, $user, $photos[0]));

        $this->assertFileDoesNotExist($path);
        $this->assertDatabaseMissing('ecm_files', ['rowid' => $photos[0]['ecmfile_id']]);
        $left = ListPhotoHelper::listForObject($this->db, 'projet', 910005)['smartlistphoto_avant'];
        $this->assertSame(['eeeeee2'], array_column($left, 'uid'));
    }

    /**
     * When the index row of a photo cannot be deleted, nothing of the photo
     * is: it stays listed with its file, so the caller can keep what
     * depends on it (SmartInterventions keeps the part lines of its
     * markers).
     */
    public function testDeleteLeavesThePhotoUntouchedWhenItsIndexCannotBeDeleted(): void
    {
        global $user;

        $project = $this->project(910007);
        $this->addPhoto($project, 'smartlistphoto_avant', 'ffffff1');
        $photos = ListPhotoHelper::listForObject($this->db, 'projet', 910007)['smartlistphoto_avant'];
        $path = DOL_DATA_ROOT . '/' . $photos[0]['filepath'] . '/' . $photos[0]['filename'];
        $sql = "CREATE TRIGGER smartauth_test_block_ecm_delete BEFORE DELETE ON " . MAIN_DB_PREFIX . "ecm_files"
            . " BEGIN SELECT RAISE(ABORT, 'forced failure'); END";
        $this->assertNotFalse($this->db->query($sql), $this->db->lasterror());

        $this->assertFalse(ListPhotoHelper::delete($this->db, $user, $photos[0]));

        $this->assertFileExists($path);
        $left = ListPhotoHelper::listForObject($this->db, 'projet', 910007)['smartlistphoto_avant'];
        $this->assertSame(['ffffff1'], array_column($left, 'uid'));
    }

    /**
     * The settings of a deleted extrafield are purged; those of an
     * existing one are kept.
     */
    public function testDeleteOrphansKeepsOnlyExistingExtrafields(): void
    {
        global $user;

        $this->db->query("INSERT INTO " . MAIN_DB_PREFIX . "extrafields (name, entity, elementtype, label, type)"
            . " VALUES ('smartlistphoto_kept', 1, 'projet', 'Kept', 'varchar')");
        $this->assertTrue(FieldConfigHelper::set('projet', 'smartlistphoto_kept', ['max' => 5], (int) $user->id));
        $this->assertTrue(FieldConfigHelper::set('projet', 'smartlistphoto_gone', ['max' => 7], (int) $user->id));

        $this->assertSame(1, FieldConfigHelper::deleteOrphans($this->db));

        $this->assertDatabaseHas('smartauth_fieldconfig', ['element' => 'projet', 'field' => 'smartlistphoto_kept']);
        $this->assertDatabaseMissing('smartauth_fieldconfig', ['element' => 'projet', 'field' => 'smartlistphoto_gone']);
        $this->assertSame(5, FieldConfigHelper::get('projet', 'smartlistphoto_kept')['max']);
        $this->assertSame(20, FieldConfigHelper::get('projet', 'smartlistphoto_gone')['max']);
    }
}
