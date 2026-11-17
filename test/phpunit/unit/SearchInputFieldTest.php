<?php

namespace SmartAuth\Tests\Unit;

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 3) . '/lib/smartauth.lib.php';

/**
 * Search filter of the list columns linked to another object.
 *
 * On Dolibarr 19 to 21, showInputField() resolves a link from
 * "<element>@<module>:<field>". The element of the token and log classes
 * ('auth', 'logs') matches no class file, so selectForForms() was left with the
 * bare class name and printed "selectForForms: Error bad setup of field" in the
 * "Device" filter. A link to a SmartAuth class must therefore reach
 * selectForForms() with its full "Class:path" description.
 *
 * @covers ::smartauthShowSearchInputField
 */
class SearchInputFieldTest extends TestCase
{
    public function testSmartAuthLinkGetsTheFullDescription(): void
    {
        $form = new RecordingForm();
        $object = new RecordingObject();
        $val = array('type' => 'integer:SmartAuthDevices:smartauth/class/smartauthdevices.class.php', 'label' => 'SmartAuthDevice');

        $html = smartauthShowSearchInputField($form, $object, $val, 'fk_device_id', '12', 'maxwidth250');

        $this->assertSame('select', $html);
        $this->assertSame(
            array('SmartAuthDevices:smartauth/class/smartauthdevices.class.php', 'search_fk_device_id', 12, '1', '', '', 'maxwidth250'),
            $form->calls[0]
        );
        $this->assertSame(array(), $object->calls, 'showInputField() must not be used for a SmartAuth class');
    }

    public function testEmptySearchValueIsPassedAsZero(): void
    {
        $form = new RecordingForm();
        $val = array('type' => 'integer:SmartAuthDevices:smartauth/class/smartauthdevices.class.php');

        smartauthShowSearchInputField($form, new RecordingObject(), $val, 'fk_device_id', '', 'css');

        $this->assertSame(0, $form->calls[0][2]);
    }

    public function testCoreLinkKeepsShowInputField(): void
    {
        $form = new RecordingForm();
        $object = new RecordingObject();
        $val = array('type' => 'integer:User:user/class/user.class.php', 'label' => 'UserAuthor');

        $html = smartauthShowSearchInputField($form, $object, $val, 'fk_user_creat', '3', 'css');

        $this->assertSame('input', $html);
        $this->assertSame(array(), $form->calls);
        $this->assertSame(array(array($val, 'fk_user_creat', '3', '', '', 'search_', 'css', 1)), $object->calls);
    }

    public function testSellistKeepsShowInputField(): void
    {
        $form = new RecordingForm();
        $object = new RecordingObject();
        $val = array('type' => 'sellist:c_country:label:rowid');

        smartauthShowSearchInputField($form, $object, $val, 'fk_country', '', 'css');

        $this->assertSame(array(), $form->calls);
        $this->assertCount(1, $object->calls);
    }
}

/**
 * Records the selectForForms() calls.
 */
class RecordingForm
{
    /** @var array<int,array<int,mixed>> */
    public $calls = array();

    /**
     * @return string
     */
    public function selectForForms()
    {
        $this->calls[] = func_get_args();
        return 'select';
    }
}

/**
 * Records the showInputField() calls.
 */
class RecordingObject
{
    /** @var array<int,array<int,mixed>> */
    public $calls = array();

    /**
     * @return string
     */
    public function showInputField()
    {
        $this->calls[] = func_get_args();
        return 'input';
    }
}
