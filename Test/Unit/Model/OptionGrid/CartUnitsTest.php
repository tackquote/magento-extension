<?php
/**
 * How much of a product is in the cart, counted for stock, for discounts and for one line.
 *
 * @package TackQuote_Quotes
 */

declare(strict_types=1);

namespace TackQuote\Quotes\Test\Unit\Model\OptionGrid;

use Magento\Framework\Serialize\Serializer\Json;
use TackQuote\Quotes\Model\OptionGrid\CartUnits;
use TackQuote\Quotes\Model\QuoteCheckout\QuotedLine;

class CartUnitsTest extends GridTestCase
{
    public function testTheThreeCounts(): void
    {
        $units = (new CartUnits(new QuotedLine(new Json()), new Json()))->of($this->quote([
            $this->line(11, 3),
            $this->line(11, 4, ['own' => true]),
            $this->line(11, 5, ['custom' => true]),
            $this->line(12, 6, ['data' => '{"tackquote_quote_ref":"tqco_x"}']),
            $this->line(99, 7),
            $this->line(77, 8, ['own' => true]),
        ]), $this->hoodie(), [11, 12, 13, 14]);

        self::assertSame([11 => 12, 12 => 6, 99 => 7], $units['all'], 'all of it uses stock');
        self::assertSame(
            [11 => 12, 99 => 7],
            $units['priced'],
            'an accepted quote counts toward no discount; an option the page no longer shows does'
        );
        self::assertSame([11 => 3, 99 => 7], $units['line'], 'the line another unit would join');
        self::assertSame(['sku' => 'SKU-99', 'choice' => [93 => '1', 94 => '7']], $units['chosen'][99]);
        self::assertArrayNotHasKey(77, $units['chosen'], 'another product');
    }

    public function testADamagedChoiceStillCountsItsUnits(): void
    {
        $units = (new CartUnits(new QuotedLine(new Json()), new Json()))->of(
            $this->quote([$this->line(99, 7, ['choice' => '{broken'])]),
            $this->hoodie(),
            []
        );

        self::assertSame([99 => 7], $units['all']);
        self::assertSame([], $units['chosen'][99]['choice']);
    }
}
