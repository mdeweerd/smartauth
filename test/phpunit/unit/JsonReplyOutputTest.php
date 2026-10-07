<?php

namespace SmartAuth\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * json_reply() must discard what other code already printed: a notice in
 * front of the JSON makes the whole response unreadable for the client.
 *
 * Copyright (c) 2026 Eric Seigne <eric.seigne@cap-rel.fr>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Affero General Public License as
 * published by the Free Software Foundation, either version 3 of the
 * License, or (at your option) any later version.
 *
 * @covers ::json_reply
 */
class JsonReplyOutputTest extends TestCase
{
    public function testEarlierOutputIsDiscarded(): void
    {
        $script = dirname(__DIR__) . '/fixtures/json_reply_with_noise.php';
        $output = shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script));

        $this->assertSame(array('status' => 'ok'), json_decode((string) $output, true), 'Response: ' . $output);
    }
}
