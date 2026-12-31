<?php
/**
 * What Magento's own cart would refuse, and what the box says about stock.
 *
 * @package TackQuote_Quotes
 */

declare(strict_types=1);

namespace TackQuote\Quotes\Test\Unit\Model\OptionGrid;

use Magento\CatalogInventory\Api\Data\StockItemInterface;
use Magento\CatalogInventory\Api\Data\StockStatusInterface;
use Magento\CatalogInventory\Api\StockRegistryInterface;
use Magento\CatalogInventory\Api\StockStateInterface;
use Magento\Framework\DataObject;
use TackQuote\Quotes\Model\OptionGrid\StoreRules;

class StoreRulesTest extends GridTestCase
{
    /** @var array Asked of Magento's stock check: [id, itemQty, qtyToCheck, origQty, scope]. */
    private $asked = [];

    private function rules(array $item = [], int $stock = 20): StoreRules
    {
        $item += ['min' => 1.0, 'max' => 10000.0, 'step' => false, 'manage' => true, 'backorders' => 0];
        $stockItem = $this->createMock(StockItemInterface::class);
        $stockItem->method('getMinSaleQty')->willReturn($item['min']);
        $stockItem->method('getMaxSaleQty')->willReturn($item['max']);
        $stockItem->method('getQtyIncrements')->willReturn($item['step']);
        $stockItem->method('getManageStock')->willReturn($item['manage']);
        $stockItem->method('getBackorders')->willReturn($item['backorders']);
        $status = $this->createMock(StockStatusInterface::class);
        $status->method('getQty')->willReturn((float) $stock);
        $registry = $this->createMock(StockRegistryInterface::class);
        $registry->method('getStockItem')->willReturn($stockItem);
        $registry->method('getStockStatus')->willReturn($status);
        $state = $this->createMock(StockStateInterface::class);
        $state->method('checkQuoteItemQty')->willReturnCallback(function (...$args) use ($stock) {
            $this->asked = $args;

            return new DataObject(['has_error' => $args[1] > $stock]);
        });

        return new StoreRules($registry, $state, $this->scopeConfig());
    }

    private function judge(StoreRules $rules, int $quantity, int $inLine = 0, ?int $inCart = null): ?array
    {
        $got = $rules->problem($this->child(['id' => 11]), $quantity, $inLine, $inCart ?? $inLine, 1);

        return $got === null ? null : [$got['code'], $got['limit'] ?? null, $got['use'] ?? null, $got['blocks']];
    }

    public function testMagentosLimitsLookAtTheWholeLine(): void
    {
        self::assertNull($this->judge($this->rules(['min' => 6.0]), 6));
        self::assertSame(['MIN_ORDER_QTY', 6, 6, 'cart'], $this->judge($this->rules(['min' => 6.0]), 2));
        self::assertNull($this->judge($this->rules(['min' => 6.0]), 2, 4), '4 are in the line already');

        self::assertSame(['MAX_ORDER_QTY', 5, 5, 'cart'], $this->judge($this->rules(['max' => 5.0]), 6));
        self::assertSame(['MAX_ORDER_QTY', 2, 2, 'cart'], $this->judge($this->rules(['max' => 5.0]), 4, 3));
        self::assertSame(['MAX_ORDER_QTY', 0, null, 'cart'], $this->judge($this->rules(['max' => 5.0]), 1, 5));

        self::assertSame(['ORDER_MULTIPLE', 4, 8, 'cart'], $this->judge($this->rules(['step' => 4.0]), 5));
        self::assertSame(['ORDER_MULTIPLE', 4, 5, 'cart'], $this->judge($this->rules(['step' => 4.0]), 4, 3));
        self::assertSame(
            ['ORDER_MULTIPLE', 4, 8, 'cart'],
            $this->judge($this->rules(['step' => 4.0, 'max' => 10.0]), 9),
            '12 would be over the largest'
        );
    }

    public function testStockCountsEveryUnitInTheCartAndAsksMagento(): void
    {
        self::assertNull($this->judge($this->rules(), 15, 0, 5));
        self::assertSame([11, 20, 20, 15, 1], $this->asked);
        self::assertSame(
            ['INSUFFICIENT_STOCK', null, null, 'cart'],
            $this->judge($this->rules(), 16, 0, 5),
            'the quantity left is not said unless the store says it'
        );
        $this->config = ['cataloginventory/options/not_available_message' => '1'];
        self::assertSame(['INSUFFICIENT_STOCK', 15, 15, 'cart'], $this->judge($this->rules(), 16, 0, 5));
    }

    public function testASoldOutOptionCannotBeAddedButCanBeQuoted(): void
    {
        $sold = $this->child(['id' => 11, 'salable' => false]);

        self::assertSame('cart', $this->rules()->problem($sold, 1, 0, 0, 1)['blocks']);
        self::assertSame('SOLD_OUT', $this->rules()->problem($sold, 1, 0, 0, 1)['code']);
        self::assertSame(['stock' => 'sold_out'], $this->rules()->stockShown($sold, 1));
    }

    public function testTheStockLineSaysOnlyWhatTheProductPageWould(): void
    {
        $child = $this->child(['id' => 11]);

        self::assertSame([], $this->rules([], 3)->stockShown($child, 1), 'no threshold set');
        $this->config = ['cataloginventory/options/stock_threshold_qty' => '5'];
        self::assertSame(['stock' => 'low_stock', 'left' => 3], $this->rules([], 3)->stockShown($child, 1));
        self::assertSame([], $this->rules([], 6)->stockShown($child, 1));
        self::assertSame([], $this->rules([], 0)->stockShown($child, 1));
        self::assertSame([], $this->rules(['manage' => false], 3)->stockShown($child, 1));
        self::assertSame([], $this->rules(['backorders' => 1], 3)->stockShown($child, 1));
    }
}
