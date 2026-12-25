<?php
/**
 * `showWhen` (1.8.0): FormDefinition::isShown() decides every field exactly as the TackQuote
 * server does.
 *
 * Every case in _files/show-when-parity.json was computed by TackQuote's own
 * apps/api/src/common/forms/form-conditions.ts (`visibilityFor()`); see
 * _files/generate-show-when-parity.mjs. The cases go through the code the module really runs
 * (FormDefinition::isShown(), which collectAnswers() and pickFiles() call), not a test copy.
 *
 * MUTATIONS (each turned this red, then was restored; recorded in the 1.8.0 PR):
 *   M1 `contains` compares case-sensitively          -> testEveryFixtureCase red
 *   M2 `gt` reads as `>=`                             -> testEveryFixtureCase red
 *   M3 `match: 'any'` read as all                     -> testEveryFixtureCase red
 *   M4 the "only a field ABOVE" check removed         -> testEveryFixtureCase red
 *   M5 jsTrim() swapped for PHP trim()                -> testEveryFixtureCase red
 *
 * @package TackQuote_Quotes
 */

declare(strict_types=1);

namespace TackQuote\Quotes\Test\Unit\Model\Forms;

use PHPUnit\Framework\TestCase;
use TackQuote\Quotes\Model\Forms\FormDefinition;
use TackQuote\Quotes\Model\Forms\ShowWhen;

/**
 * @covers \TackQuote\Quotes\Model\Forms\FormDefinition
 * @covers \TackQuote\Quotes\Model\Forms\ShowWhen
 */
class ShowWhenParityTest extends TestCase
{
    /**
     * @return array{source: string, commit: string, cases: array<int, array>}
     */
    private function fixture(): array
    {
        $json = file_get_contents(__DIR__ . '/_files/show-when-parity.json');
        self::assertIsString($json);
        $fixture = json_decode($json, true);
        self::assertIsArray($fixture);

        return $fixture;
    }

    public function testTheFixtureComesFromTackQuoteAndIsNotTriviallySmall(): void
    {
        $fixture = $this->fixture();
        self::assertSame('apps/api/src/common/forms/form-conditions.ts', $fixture['source']);
        self::assertMatchesRegularExpression('/^[0-9a-f]{40}$/', $fixture['commit']);
        self::assertGreaterThan(400, count($fixture['cases']));
    }

    public function testEveryFixtureCase(): void
    {
        $definition = new FormDefinition();
        $compared = 0;
        $wrong = [];
        $started = microtime(true);
        foreach ($this->fixture()['cases'] as $case) {
            $byKey = [];
            foreach ($case['fields'] as $field) {
                $byKey[$field['key']] = $field;
            }
            foreach ($case['fields'] as $field) {
                ++$compared;
                $got = $definition->isShown($field, $byKey, $case['values']);
                if ($got !== $case['expect'][$field['key']]) {
                    $wrong[] = $case['name'] . ' :: ' . $field['key'];
                }
            }
        }
        self::assertSame([], array_slice($wrong, 0, 5));
        self::assertGreaterThan(2000, $compared);
        // The 30-field case (each field names the ten above it) only finishes because of the memo.
        self::assertLessThan(10.0, microtime(true) - $started);
    }

    public function testJsTrimIsJavaScriptsTrimNotPhps(): void
    {
        self::assertSame('Eagles', (new ShowWhen())->jsTrim("\u{00A0}Eagles\u{2003}"));
        self::assertSame("Eagles\0", (new ShowWhen())->jsTrim(" Eagles\0"));
    }

    public function testIsSetIsJavaScriptTruthiness(): void
    {
        $showWhen = new ShowWhen();
        self::assertTrue($showWhen->isSet('0'));
        self::assertTrue($showWhen->isSet([]));
        self::assertFalse($showWhen->isSet(0));
        self::assertFalse($showWhen->isSet(''));
        self::assertFalse($showWhen->isSet(null));
    }

    private function form(): array
    {
        return (new FormDefinition())->normalise(['fields' => [
            ['key' => 'trade', 'type' => 'checkbox', 'label' => 'Trade account'],
            ['key' => 'staff', 'type' => 'number', 'label' => 'Staff'],
            [
                'key' => 'licence',
                'type' => 'text',
                'label' => 'Licence',
                'required' => true,
                'showWhen' => ['match' => 'all', 'rules' => [
                    ['field' => 'trade', 'op' => 'equals', 'value' => true],
                    ['field' => 'staff', 'op' => 'gt', 'value' => 50],
                ]],
            ],
        ]])['fields'];
    }

    public function testNormaliseKeepsShowWhen(): void
    {
        self::assertSame('all', $this->form()[2]['showWhen']['match']);
    }

    public function testAHiddenShowWhenFieldIsNotRequiredAndNotSent(): void
    {
        $result = (new FormDefinition())->collectAnswers(
            $this->form(),
            ['trade' => '1', 'staff' => '20', 'licence' => 'L-1']
        );
        self::assertNull($result['error']);
        self::assertArrayNotHasKey('licence', $result['values']);
    }

    public function testTheSameFieldShownIsRequired(): void
    {
        $result = (new FormDefinition())->collectAnswers($this->form(), ['trade' => '1', 'staff' => '51']);
        self::assertSame('Licence is required.', $result['error']);
    }

    public function testTheSameFieldShownAndAnsweredIsSent(): void
    {
        $result = (new FormDefinition())->collectAnswers(
            $this->form(),
            ['trade' => '1', 'staff' => '51', 'licence' => 'L-1']
        );
        self::assertNull($result['error']);
        self::assertSame('L-1', $result['values']['licence']);
    }
}
