<?php

namespace SmartAuth\Tests\Unit\OAuth2;

use PHPUnit\Framework\TestCase;

/**
 * bcrypt refuses a NUL byte: the dummy timing hash must never be built from
 * raw random bytes (about 6% of the processes drew one and the login of an
 * unknown account then failed with a ValueError).
 *
 * @coversNothing
 */
class DummyTimingHashTest extends TestCase
{
    public function testDummyHashIsNotBuiltFromRawRandomBytes(): void
    {
        $src = (string) file_get_contents(dirname(__DIR__, 4) . '/api/OAuth2/SubjectAuthenticator.php');

        $this->assertDoesNotMatchRegularExpression('/password_hash\([^;]*\.\s*random_bytes\(/', $src);
    }
}
