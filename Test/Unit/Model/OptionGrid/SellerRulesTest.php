<?php
/**
 * The seller's quantity rules, judged on the store without asking TackQuote.
 *
 * @package TackQuote_Quotes
 */

declare(strict_types=1);

namespace TackQuote\Quotes\Test\Unit\Model\OptionGrid;

use PHPUnit\Framework\TestCase;
use TackQuote\Quotes\Model\OptionGrid\SellerRules;

class SellerRulesTest extends TestCase
{
    /**
     * [id, code, limit, use or null] of each problem.
     */
    private function judge(array $cell, int $quantity, array $grid = []): array
    {
        $cells = [['id' => '11'] + $cell, ['id' => '12']];

        return array_map(static function (array $problem): array {
            self::assertSame('all', $problem['blocks'], 'it cannot be quoted either');
            self::assertNotSame('', $problem['message']);

            return [$problem['id'], $problem['code'], $problem['limit'], $problem['use'] ?? null];
        }, (new SellerRules())->problems(['cells' => $cells] + $grid, [11 => $quantity]));
    }

    /**
     * @dataProvider boxes
     */
    public function testABox(array $cell, int $quantity, array $expected): void
    {
        self::assertEquals($expected === [] ? [] : [array_merge(['11'], $expected)], $this->judge($cell, $quantity));
    }

    public static function boxes(): array
    {
        return [
            'no rule' => [[], 1, []],
            'at the smallest' => [['min' => 6], 6, []],
            'under the smallest' => [['min' => 6], 5, ['MIN_ORDER_QTY', 6, 6]],
            'under the smallest, which is no whole step' => [['min' => 5, 'step' => 4], 2, ['MIN_ORDER_QTY', 5, 5]],
            'at the largest' => [['max' => 9], 9, []],
            'over the largest' => [['max' => 9], 10, ['MAX_ORDER_QTY', 9, 9]],
            'over the largest, which is no whole step' => [
                ['max' => 10, 'step' => 4], 12, ['MAX_ORDER_QTY', 10, 8],
            ],
            'a whole step' => [['step' => 4], 8, []],
            'between two steps' => [['step' => 4], 5, ['ORDER_MULTIPLE', 4, 8]],
            'the next step is too many' => [['step' => 4, 'max' => 10], 9, ['ORDER_MULTIPLE', 4, 8]],
            'seven tenths go into 21, whatever the computer makes of it' => [['step' => 0.7], 21, []],
            'no whole quantity fits' => [['min' => 1, 'step' => 0.4, 'max' => 1.4], 1, ['ORDER_MULTIPLE', 0.4, null]],
            'the largest leaves no whole step above the smallest' => [
                ['min' => 9, 'step' => 4, 'max' => 10], 9, ['ORDER_MULTIPLE', 4, null],
            ],
            'a step of zero is none' => [['step' => 0], 3, []],
        ];
    }

    public function testTheProductsTotalCountsEveryTypedBox(): void
    {
        self::assertEquals([[null, 'MIN_PARENT_QTY', 12, null]], $this->judge([], 11, ['minTotal' => 12]));
        self::assertSame([], $this->judge([], 12, ['minTotal' => 12, 'maxTotal' => 12]));
        self::assertEquals([[null, 'MAX_PARENT_QTY', 12, null]], $this->judge([], 13, ['maxTotal' => 12]));

        $problems = (new SellerRules())->problems(
            ['cells' => [['id' => '11'], ['id' => '12']], 'minTotal' => 12],
            [11 => 5, 12 => 6]
        );
        self::assertSame(11, $problems[0]['actual']);
        self::assertSame([], (new SellerRules())->problems(['cells' => [['id' => '11']], 'minTotal' => 12], [77 => 1]));
    }
}
