<?php

namespace SmartAuth\Tests\Unit;

require_once dirname(__DIR__, 3) . '/api/PushSender.php';

use PHPUnit\Framework\TestCase;
use SmartAuth\Api\PushSender;

/**
 * ttl and urgency come from the request body and end up in HTTP headers sent
 * to the push service: only the values RFC 8030 defines may get through.
 *
 * @covers \SmartAuth\Api\PushSender
 */
class PushSenderOptionsTest extends TestCase
{
    public function testUrgencyOutsideTheRfcValuesFallsBackToNormal(): void
    {
        $this->assertSame('normal', PushSender::normaliseOptions(array('urgency' => "high\r\nX-Injected: 1"))['urgency']);
        $this->assertSame('normal', PushSender::normaliseOptions(array('urgency' => 'urgent'))['urgency']);
    }

    public function testRfcUrgenciesAreKept(): void
    {
        foreach (array('very-low', 'low', 'normal', 'high') as $urgency) {
            $this->assertSame($urgency, PushSender::normaliseOptions(array('urgency' => $urgency))['urgency']);
        }
    }

    public function testTtlIsBounded(): void
    {
        $this->assertSame(0, PushSender::normaliseOptions(array('ttl' => -5))['ttl']);
        $this->assertSame(2419200, PushSender::normaliseOptions(array('ttl' => 99999999))['ttl']);
        $this->assertSame(PushSender::DEFAULT_TTL, PushSender::normaliseOptions(array())['ttl']);
    }
}
