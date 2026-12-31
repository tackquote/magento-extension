<?php
/**
 * Which of the seller's order limits the grid mentions.
 *
 * @package TackQuote_Quotes
 */

declare(strict_types=1);

namespace TackQuote\Quotes\Test\Unit\Model\OptionGrid;

use PHPUnit\Framework\TestCase;
use TackQuote\Quotes\Model\Config;
use TackQuote\Quotes\Model\OptionGrid\OrderNotes;

class OrderNotesTest extends TestCase
{
    private function said(array $answer, bool $applied = true): array
    {
        $config = $this->createMock(Config::class);
        $config->method('isEnforceOrderLimitsEnabled')->with(3)->willReturn($applied);

        return (new OrderNotes($config))->of($answer, 3);
    }

    public function testOnlyTheKindsTheCartApplies(): void
    {
        $answer = [
            'notes' => ['One product.', 'Money.', 'Items.', 'Products.', 'Each.', 'Unnamed.'],
            'noteTypes' => ['product_qty', 'order_total', 'order_item_count', 'unique_items', 'per_product_qty'],
        ];
        self::assertSame(['One product.', 'Money.', 'Each.'], $this->said($answer));
        self::assertSame([], $this->said($answer, false), 'a store that does not apply order limits');
    }

    public function testAnOlderServerOrAnotherShapeSaysNothing(): void
    {
        self::assertSame([], $this->said([]));
        self::assertSame([], $this->said(['notes' => 'x', 'noteTypes' => 'y']));
        self::assertSame([], $this->said(['notes' => ['x']]));
    }

    public function testBounded(): void
    {
        $notes = [['x'], ' ', str_repeat("\u{e9}", 600), 'b', 'c', 'd', 'e', 'f'];
        self::assertSame(
            [str_repeat("\u{e9}", 500), 'b', 'c', 'd', 'e'],
            $this->said(['notes' => $notes, 'noteTypes' => array_fill(0, 8, 'product_qty')])
        );
    }
}
