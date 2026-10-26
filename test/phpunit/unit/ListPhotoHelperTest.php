<?php

namespace SmartAuth\Tests\Unit;

use PHPUnit\Framework\TestCase;
use SmartAuth\Api\ListPhotoHelper;

/**
 * Naming rules of the photo list fields (smartlistphoto_<name>): which
 * extrafield is one, and how a photo is named on disk. The stored file name
 * is the only link between a photo, its field and its uid, so these rules
 * must round-trip.
 *
 * @covers \SmartAuth\Api\ListPhotoHelper
 */
class ListPhotoHelperTest extends TestCase
{
    public function testPhotoListFieldNames(): void
    {
        $this->assertTrue(ListPhotoHelper::isField('smartlistphoto_avant'));
        $this->assertTrue(ListPhotoHelper::isField('options_smartlistphoto_avant'));

        // The single photo prefix is not a list, and the reverse holds: every
        // smartphoto_ check compares its 11 chars, here "smartlistph".
        $this->assertFalse(ListPhotoHelper::isField('smartphoto_avant'));
        $this->assertNotSame('smartphoto_', substr(ListPhotoHelper::PREFIX, 0, 11));
        $this->assertFalse(ListPhotoHelper::isField('smartlistphoto_'));
        $this->assertFalse(ListPhotoHelper::isField('smartlistphoto_a-b'));
        $this->assertFalse(ListPhotoHelper::isField(''));
        $this->assertFalse(ListPhotoHelper::isField(null));
    }

    public function testPhotoUid(): void
    {
        // What smartcommon's AnnotatedPhotosUploader mints: a dashless UUID.
        $this->assertSame('4f7c2e9a1b3d4c5e8f60718293a4b5c6', ListPhotoHelper::cleanUid('4f7c2e9a1b3d4c5e8f60718293a4b5c6'));
        // A dash or an underscore would blur the field / uid split of the name.
        $this->assertNull(ListPhotoHelper::cleanUid('4f7c2e9a-1b3d-4c5e-8f60-718293a4b5c6'));
        $this->assertNull(ListPhotoHelper::cleanUid('abc_def123'));
        $this->assertNull(ListPhotoHelper::cleanUid('abc'));
        $this->assertNull(ListPhotoHelper::cleanUid(null));
    }

    public function testStoredNameRoundTrips(): void
    {
        $basename = ListPhotoHelper::basename('smartlistphoto_avant', 'a1b2c3d4e5f6');
        $this->assertSame('options_smartlistphoto_avant-a1b2c3d4e5f6', $basename);
        $this->assertSame(
            ['field' => 'smartlistphoto_avant', 'uid' => 'a1b2c3d4e5f6'],
            ListPhotoHelper::parseBasename($basename . '.jpg')
        );

        // Single photo files and ref-prefixed names are not photo list files.
        $this->assertNull(ListPhotoHelper::parseBasename('options_smartphoto_avant.jpg'));
        $this->assertNull(ListPhotoHelper::parseBasename('FI2610-0001-options_smartlistphoto_avant-a1b2c3d4e5f6.jpg'));
        $this->assertNull(ListPhotoHelper::parseBasename(null));

        $this->assertSame('smartlistphoto_avant/a1b2c3d4e5f6', ListPhotoHelper::annotationKey('smartlistphoto_avant', 'a1b2c3d4e5f6'));
    }
}
