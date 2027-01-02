<?php
/**
 * The cart carries the accepted prices and comes to the accepted total, or no order is placed.
 *
 * Mutation proof (Model/PricedOrder/CartMaker.php):
 *   K1 add(): drop setCustomPrice()                      -> testEveryLineCarriesItsAgreedPrice
 *   K2 add(): drop setNoDiscount(1)                      -> testEveryLineCarriesItsAgreedPrice
 *   K3 compare(): drop the row total check               -> testALineThatComesToAnotherAmountIsNamed
 *   K4 compare(): drop the tax check                     -> testTaxTheStoreAddsIsNamed
 *   K5 compare(): drop the grand total check             -> testAnotherTotalIsRefused
 *   K6 make(): drop the currency check                   -> testAnotherCurrencyIsRefused
 *   K7 make(): drop unsupported()                        -> testAStoreThatEntersPricesWithTaxIsRefused
 *   K8 add(): drop the quantity comparison               -> testAQuantityMagentoChangesIsRefused
 *   K9 product(): drop `required_options`                -> testAProductThatNeedsAChoiceIsRefused
 *   K10 make(): drop setIsActive(false)                  -> testTheCartIsNobodysShoppingCart
 *   K11 finish(): drop the last compare()                -> testATotalChangedByTheSaveIsRefused
 *   K12 make(): drop discard() in the catch              -> testARefusedCartIsDeleted
 *
 * @package TackQuote_Quotes
 */

declare(strict_types=1);

namespace TackQuote\Quotes\Test\Unit\Model\PricedOrder;

use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Address;
use Magento\Quote\Model\Quote\Item;
use Magento\Quote\Model\Quote\Payment;
use Magento\Quote\Model\QuoteFactory;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use TackQuote\Quotes\Model\Config;
use TackQuote\Quotes\Model\PricedOrder\AddressFiller;
use TackQuote\Quotes\Model\PricedOrder\CartMaker;
use TackQuote\Quotes\Model\PricedOrder\Line;
use TackQuote\Quotes\Model\PricedOrder\Order;
use TackQuote\Quotes\Model\PricedOrder\Refused;

/**
 * @covers \TackQuote\Quotes\Model\PricedOrder\CartMaker
 */
class CartMakerTest extends TestCase
{
    /** @var array<string, array{type: string, required: int}> */
    private $catalog = [
        'SKU-A' => ['type' => 'simple', 'required' => 0],
        'SKU-B' => ['type' => 'virtual', 'required' => 0],
    ];

    /** @var string */
    private $current = 'USD';

    /** @var bool */
    private $taxIncluded = false;

    /** @var Item[] */
    private $items = [];

    /** @var array<string, float> SKU => the quantity Magento keeps instead */
    private $quantities = [];

    /** @var string[] SKUs Magento does not add */
    private $refused = [];

    /** @var float */
    private $tax = 0.0;

    /** @var float */
    private $fee = 0.0;

    /** @var float Added to the total by the second save. */
    private $feeOnSave = 0.0;

    /** @var bool */
    private $rate = true;

    /** @var bool */
    private $checkmo = true;

    /** @var string[] */
    private $paidWith = [];

    /** @var int */
    private $saves = 0;

    /** @var int */
    private $deleted = 0;

    /** @var bool */
    private $deleteFails = false;

    /** @var Quote|null */
    private $cart;

    private function order(array $over = []): Order
    {
        return new Order($over + [
            'currency' => 'USD',
            'email' => 'buyer@example.test',
            'first_name' => 'Ann',
            'last_name' => 'Buyer',
            'total' => '41.00',
            'lines' => [
                new Line(['sku' => 'SKU-A', 'quantity' => 3.0, 'unit_price' => '10.00', 'line_total' => '30.00']),
                new Line(['sku' => 'SKU-B', 'quantity' => 2.0, 'unit_price' => '5.5', 'line_total' => '11.00']),
            ],
        ]);
    }

    private function item(string $sku, float $quantity): Item
    {
        $item = $this->getMockBuilder(Item::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getQty'])
            ->getMock();
        $item->method('getQty')->willReturn($this->quantities[$sku] ?? $quantity);

        return $item;
    }

    private function cart(): Quote
    {
        $address = $this->getMockBuilder(Address::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getShippingRateByCode'])
            ->getMock();
        $address->method('getShippingRateByCode')->willReturnCallback(function (string $code) {
            return $this->rate && $code === 'tackquote_agreed' ? new \stdClass() : false;
        });
        $payment = $this->createMock(Payment::class);
        $payment->method('importData')->willReturnCallback(function (array $data) use ($payment) {
            if (!$this->checkmo) {
                throw new LocalizedException(__('The requested Payment Method is not available.'));
            }
            $this->paidWith[] = $data['method'];

            return $payment;
        });
        $cart = $this->getMockBuilder(Quote::class)
            ->disableOriginalConstructor()
            ->onlyMethods([
                'addProduct',
                'collectTotals',
                'getBillingAddress',
                'getShippingAddress',
                'getPayment',
                'getId',
                'isVirtual',
                'setStoreId',
                'setIsActive',
                'setCustomerIsGuest',
                'setCheckoutMethod',
            ])
            ->getMock();
        $cart->method('getId')->willReturnCallback(function () {
            return $this->saves > 0 ? 9 : null;
        });
        $cart->method('setIsActive')->willReturnCallback(function ($active) use ($cart) {
            return $cart->setData('is_active', $active);
        });
        $cart->method('addProduct')->willReturnCallback(function (Product $product, $quantity) {
            $sku = (string) $product->getSku();
            if (in_array($sku, $this->refused, true)) {
                throw new LocalizedException(__('Product that you are trying to add is not available.'));
            }

            return $this->items[] = $this->item($sku, (float) $quantity);
        });
        $cart->method('collectTotals')->willReturnCallback(function () use ($cart, $address) {
            $address->setData('tax_amount', $this->tax);
            $total = $this->tax + $this->fee;
            foreach ($this->items as $item) {
                // As Magento adds a row up: the price at two decimals, times the quantity.
                $row = round((float) $item->getData('custom_price'), 2) * $item->getQty();
                $item->setData('row_total', $row);
                $total += $row;
            }

            return $cart->setData('grand_total', $total)->setData('base_grand_total', $total);
        });
        $cart->method('getBillingAddress')->willReturn($address);
        $cart->method('getShippingAddress')->willReturn($address);
        $cart->method('getPayment')->willReturn($payment);
        $cart->method('isVirtual')->willReturn(false);

        return $this->cart = $cart;
    }

    private function maker(): CartMaker
    {
        $products = $this->createMock(ProductRepositoryInterface::class);
        $products->method('get')->willReturnCallback(function (string $sku) {
            if (!isset($this->catalog[$sku])) {
                throw new NoSuchEntityException(__('no'));
            }
            $product = $this->createMock(Product::class);
            $product->method('getSku')->willReturn($sku);
            $product->method('getTypeId')->willReturn($this->catalog[$sku]['type']);
            $product->method('getData')->with('required_options')->willReturn($this->catalog[$sku]['required']);

            return $product;
        });
        $carts = $this->createMock(CartRepositoryInterface::class);
        $carts->method('save')->willReturnCallback(function (Quote $cart): void {
            if (++$this->saves === 2) {
                $cart->setData('grand_total', $cart->getData('grand_total') + $this->feeOnSave);
            }
        });
        $carts->method('delete')->willReturnCallback(function (): void {
            $this->deleted++;
            if ($this->deleteFails) {
                throw new \RuntimeException('locked');
            }
        });
        $factory = $this->getMockBuilder(QuoteFactory::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['create'])
            ->getMock();
        $factory->method('create')->willReturnCallback(function (): Quote {
            return $this->cart();
        });
        $store = $this->createMock(Store::class);
        $store->method('getId')->willReturn(1);
        $store->method('getBaseCurrencyCode')->willReturn('USD');
        $store->method('getCurrentCurrencyCode')->willReturnCallback(function (): string {
            return $this->current;
        });
        $stores = $this->createMock(StoreManagerInterface::class);
        $stores->method('getStore')->willReturn($store);
        $config = $this->createMock(Config::class);
        $config->method('catalogPricesIncludeTax')->willReturnCallback(function (): bool {
            return $this->taxIncluded;
        });

        return new CartMaker(
            $products,
            $carts,
            $factory,
            $stores,
            $config,
            $this->createMock(AddressFiller::class),
            $this->createMock(LoggerInterface::class)
        );
    }

    /**
     * @return array{0: string, 1: int|null}|null
     */
    private function refusal(?Order $order = null): ?array
    {
        try {
            $this->maker()->make($order ?? $this->order());
        } catch (Refused $e) {
            return [$e->getReason(), $e->getPosition()];
        }

        return null;
    }

    public function testEveryLineCarriesItsAgreedPrice(): void
    {
        $cart = $this->maker()->make($this->order());

        self::assertSame($this->cart, $cart);
        self::assertCount(2, $this->items);
        self::assertSame(10.0, $this->items[0]->getData('custom_price'));
        self::assertSame(10.0, $this->items[0]->getData('original_custom_price'));
        self::assertSame(5.5, $this->items[1]->getData('custom_price'));
        foreach ($this->items as $item) {
            self::assertSame(1, $item->getData('no_discount'), 'a store cart rule would change the price');
        }
        self::assertSame('tackquote_agreed', $cart->getShippingAddress()->getData('shipping_method'));
        self::assertSame('tackquote', $cart->getShippingAddress()->getData('limit_carrier'));
        self::assertSame(['checkmo'], $this->paidWith);
        self::assertNull($cart->getData('is_super_mode'), 'super mode would switch the stock check off');
    }

    public function testTheCartIsNobodysShoppingCart(): void
    {
        self::assertFalse($this->maker()->make($this->order())->getData('is_active'));
    }

    public function testALineThatComesToAnotherAmountIsNamed(): void
    {
        $lines = $this->order()->getLines();
        // 17.991 becomes 17.99 in Magento: 179.90, not 179.91.
        $lines[1] = new Line([
            'sku' => 'SKU-B',
            'quantity' => 10.0,
            'unit_price' => '17.991',
            'line_total' => '179.91',
        ]);

        self::assertSame(['line_total', 1], $this->refusal($this->order(['lines' => $lines, 'total' => '209.91'])));
    }

    public function testTaxTheStoreAddsIsNamed(): void
    {
        $this->tax = 3.38;

        self::assertSame(['store_tax', null], $this->refusal());
    }

    public function testAnotherTotalIsRefused(): void
    {
        $this->fee = 1.0;

        self::assertSame(['total', null], $this->refusal());
    }

    public function testATotalChangedByTheSaveIsRefused(): void
    {
        $this->feeOnSave = 1.0;

        self::assertSame(['total', null], $this->refusal());
    }

    public function testARefusedCartIsDeleted(): void
    {
        $this->maker()->make($this->order());
        self::assertSame(0, $this->deleted);

        $this->items = [];
        $this->fee = 1.0;
        $this->deleteFails = true;
        self::assertSame(['total', null], $this->refusal(), 'the refusal, not the failed delete');
        self::assertSame(1, $this->deleted);
    }

    public function testAnotherCurrencyIsRefused(): void
    {
        $this->current = 'EUR';

        self::assertSame(['currency', null], $this->refusal());
        self::assertNull($this->cart, 'before a cart is made');
    }

    public function testAStoreThatEntersPricesWithTaxIsRefused(): void
    {
        $this->taxIncluded = true;

        self::assertSame(['tax_included', null], $this->refusal());
    }

    public function testAnUnknownSkuIsNamed(): void
    {
        unset($this->catalog['SKU-B']);

        self::assertSame(['unknown_product', 1], $this->refusal());
        self::assertSame(0, $this->saves);
    }

    public function testAProductThatNeedsAChoiceIsRefused(): void
    {
        $this->catalog['SKU-A']['type'] = 'configurable';
        self::assertSame(['choose_option', 0], $this->refusal());

        $this->catalog['SKU-A'] = ['type' => 'simple', 'required' => 1];
        self::assertSame(['custom_options', 0], $this->refusal());
    }

    public function testAProductMagentoWillNotSellIsNamed(): void
    {
        $this->refused = ['SKU-B'];

        self::assertSame(['not_orderable', 1], $this->refusal());
    }

    public function testAQuantityMagentoChangesIsRefused(): void
    {
        $this->quantities = ['SKU-A' => 2.0];

        self::assertSame(['not_orderable', 0], $this->refusal());
    }

    public function testNoDeliveryMethodOrPaymentMethodIsNamed(): void
    {
        $this->rate = false;
        self::assertSame(['shipping', null], $this->refusal());

        $this->items = [];
        $this->rate = true;
        $this->checkmo = false;
        self::assertSame(['payment', null], $this->refusal());
    }

    public function testAnOrderOfZeroIsFree(): void
    {
        $this->maker()->make($this->order([
            'total' => '0.00',
            'lines' => [
                new Line(['sku' => 'SKU-A', 'quantity' => 1.0, 'unit_price' => '0', 'line_total' => '0.00']),
            ],
        ]));

        self::assertSame(['free'], $this->paidWith);
    }
}
