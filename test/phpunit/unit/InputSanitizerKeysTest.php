<?php

namespace SmartAuth\Tests\Unit;

use PHPUnit\Framework\TestCase;
use SmartAuth\Api\InputSanitizer;

/**
 * Keys of a request body.
 *
 * The default sanitizer rewrote every key with [^a-zA-Z0-9_-]: a payload keyed
 * "member.birth" or by a grid row label ("Fosse 20 m") reached its controller
 * with keys matching nothing, so its values were silently lost. The dot is now
 * kept, and a map whose keys are free text is declared with TYPE_MAP.
 *
 * @covers \SmartAuth\Api\InputSanitizer
 */
class InputSanitizerKeysTest extends TestCase
{
    public function testTheDefaultKeepsTheDotOfAKey(): void
    {
        $result = InputSanitizer::sanitizeAll([
            'member.birth' => '1987-03-14',
            'nested' => ['profile.license_number' => 'A-17', 'level.two' => ['t.ref' => 'asc']],
        ]);

        $this->assertSame('1987-03-14', $result['member.birth']);
        $this->assertSame('A-17', $result['nested']['profile.license_number']);
        $this->assertSame('asc', $result['nested']['level.two']['t.ref']);
    }

    public function testTheDefaultStillRemovesEveryOtherCharacterFromAKey(): void
    {
        $this->assertSame('Fosse20m', InputSanitizer::sanitizeKey('Fosse 20 m'));
        $this->assertSame('script', InputSanitizer::sanitizeKey('<script>'));
        $this->assertSame('ab', InputSanitizer::sanitizeKey("a'b"));
        $this->assertSame('', InputSanitizer::sanitizeKey('!@#'));
        $this->assertSame('0', InputSanitizer::sanitizeKey(0));
        $this->assertSame(InputSanitizer::MAX_SHORT_LENGTH, strlen(InputSanitizer::sanitizeKey(str_repeat('k', 300))));
    }

    public function testAMapKeepsItsFreeTextKeys(): void
    {
        $answers = [
            'creneaux' => ['Fosse 20 m' => 'Oui', "Mer d'Iroise" => 'Non'],
            'jours' => ['Lundi', 'Jeudi'],
        ];

        $result = InputSanitizer::sanitizeByType($answers, InputSanitizer::TYPE_MAP, [], 'answers');

        $this->assertSame($answers, $result);
    }

    public function testAMapCleansItsValuesAndKeysLikeTheDefault(): void
    {
        $result = InputSanitizer::sanitizeMap([
            "row\0\n" => ' <b>value</b> ',
            "\x01" => 'dropped: nothing left of the key',
            'n' => null,
            'count' => 3,
            'ratio' => 0.5,
            'flag' => true,
        ], [], 'answers');

        $this->assertSame(['row' => 'value', 'count' => 3, 'ratio' => 0.5, 'flag' => true], $result);
    }

    public function testAMapRespectsItsLimits(): void
    {
        $this->assertSame([], InputSanitizer::sanitizeMap('not a map', [], 'answers'));
        $this->assertSame(['k' => 'abc'], InputSanitizer::sanitizeMap(['k' => 'abcdef'], ['maxLen' => 3], 'answers'));
        $this->assertSame(['a' => 1, 'b' => 2], InputSanitizer::sanitizeMap(['a' => 1, 'b' => 2, 'c' => 3], ['maxItems' => 2], 'answers'));
        $this->assertSame(
            ['l1' => ['l2' => []], 'ok' => ['x' => 'y']],
            InputSanitizer::sanitizeMap(['l1' => ['l2' => ['l3' => ['l4' => 'too deep']]], 'ok' => ['x' => 'y']], ['maxDepth' => 3], 'answers')
        );
        $this->assertSame(255, strlen(InputSanitizer::sanitizeMap(['k' => str_repeat('a', 300)], [], 'answers')['k']), 'the default length of a value is the usual one');
    }
}
