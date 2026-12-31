<?php
/**
 * The filled boxes go in the cart together; what Magento refuses is named.
 *
 * @package TackQuote_Quotes
 */

declare(strict_types=1);

namespace TackQuote\Quotes\Test\Unit\Model\OptionGrid;

use Magento\Checkout\Model\Cart;
use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Phrase;
use Magento\Framework\Serialize\Serializer\Json;
use TackQuote\Quotes\Model\Enforce\OrderLimitChecker;
use TackQuote\Quotes\Model\OptionGrid\CartAdder;
use TackQuote\Quotes\Model\OptionGrid\CartUnits;
use TackQuote\Quotes\Model\OptionGrid\GridService;
use TackQuote\Quotes\Model\OptionGrid\VariantReader;
use TackQuote\Quotes\Model\QuoteCheckout\QuotedLine;

class CartAdderTest extends GridTestCase
{
    /** @var array Requests given to Magento's cart, a list for each try. */
    private $tries = [[]];

    /** @var int */
    private $saved = 0;

    /** @var bool Whether an order limit leaves the names out of its message. */
    private $unnamed = false;

    /** @var string[] Option ids of a color Magento refuses. */
    private $refuses = [];

    private function add(array $lines): ?array
    {
        $quote = $this->quote([$this->line(11, 5)]);
        $quote->method('getItemsCollection')->willReturnCallback(function (): void {
            $this->tries[] = [];
        });
        $cart = $this->createMock(Cart::class);
        $cart->method('getQuote')->willReturn($quote);
        $cart->method('addProduct')->willReturnCallback(function ($product, array $request) use ($cart) {
            self::assertTrue($this->unnamed, 'the grid names the option itself');
            $this->tries[count($this->tries) - 1][] = $request;
            if (in_array($request['super_attribute'][94], $this->refuses, true)) {
                throw new LocalizedException(new Phrase("Not enough items.\n"));
            }

            return $cart;
        });
        $cart->method('save')->willReturnCallback(function () use ($cart) {
            $this->saved++;

            return $cart;
        });
        $limits = $this->createMock(OrderLimitChecker::class);
        $limits->method('unnamed')->willReturnCallback(function (callable $adding): void {
            $this->unnamed = true;
            try {
                $adding();
            } finally {
                $this->unnamed = false;
            }
        });
        $service = $this->createMock(GridService::class);
        $service->method('cartAnswer')->willReturnCallback(static fn (array $units): array => $units);

        return (new CartAdder(
            $cart,
            $this->createMock(CheckoutSession::class),
            new VariantReader($this->type($this->children()), $this->scopeConfig()),
            new CartUnits(new QuotedLine(new Json()), new Json()),
            $service,
            $limits
        ))->add($this->hoodie(), $lines);
    }

    public function testEveryBoxGoesInAsTheFormWouldPostIt(): void
    {
        $got = $this->add([11 => 2, 14 => 3]);

        self::assertSame([[
            ['product' => 9, 'super_attribute' => [93 => '1', 94 => '7'], 'qty' => 2],
            ['product' => 9, 'super_attribute' => [93 => '2', 94 => '8'], 'qty' => 3],
        ]], $this->tries);
        self::assertSame(['11', '14'], $got['added']);
        self::assertSame([], $got['refused']);
        self::assertSame(1, $this->saved, 'one save');
        self::assertSame([11 => 5], $got['cart']);
    }

    public function testWhatMagentoRefusesIsNamedAndTheRestGoesIn(): void
    {
        $this->refuses = ['8'];
        $got = $this->add([11 => 2, 12 => 3, 99 => 1]);

        self::assertSame(['11'], $got['added']);
        self::assertSame(['99', '12'], $got['refused']);
        self::assertSame('Not enough items.', $got['reasons']->{12});
        self::assertSame('This option is no longer available.', $got['reasons']->{99});
        self::assertCount(2, $this->tries);
        self::assertCount(1, $this->tries[1], 'the second try holds only what fits');
        self::assertSame(1, $this->saved);
    }

    public function testNothingIsSavedWhenAllAreRefused(): void
    {
        $this->refuses = ['7'];
        $got = $this->add([11 => 2]);

        self::assertSame([], $got['added']);
        self::assertSame(0, $this->saved);
    }
}
