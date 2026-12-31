<?php
/**
 * Minimum and maximum per SKU (each boundary), the order total at submit (each boundary), the
 * notice's own wording, and nothing refused without an answer or without the switch.
 *
 * @package TackQuote_Quotes
 */

declare(strict_types=1);

namespace TackQuote\Quotes\Test\Unit\Model\Enforce;

use Magento\Catalog\Helper\Data as CatalogHelper;
use Magento\Catalog\Model\Product;
use Magento\ConfigurableProduct\Model\Product\Type\Configurable;
use Magento\Framework\DataObject;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Pricing\PriceCurrencyInterface;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Item;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use TackQuote\Quotes\Model\B2bDisplay\Presenter;
use TackQuote\Quotes\Model\B2bDisplay\ResponseMapper;
use TackQuote\Quotes\Model\Config;
use TackQuote\Quotes\Model\Enforce\AnswerMapper;
use TackQuote\Quotes\Model\Enforce\ChosenOption;
use TackQuote\Quotes\Model\Enforce\Eligibility;
use TackQuote\Quotes\Model\Enforce\OrderLimitChecker;
use TackQuote\Quotes\Model\Enforce\OrderLimitProvider;
use TackQuote\Quotes\Model\Enforce\PriceEnforcementSwitch;

/**
 * @covers \TackQuote\Quotes\Model\Enforce\OrderLimitChecker
 */
class OrderLimitCheckerTest extends TestCase
{
    private const BUYER = ['storeId' => 1, 'customerId' => 7, 'email' => 'buyer@example.test', 'currency' => 'USD'];

    /** @var array<string, array|null> SKU => order-limits answer */
    private $answers = [];

    /** @var string[] SKUs TackQuote was asked about */
    private $asked = [];

    /** @var bool */
    private $enabled = true;

    /** @var array|null */
    private $buyer = self::BUYER;

    private function checker(): OrderLimitChecker
    {
        $config = $this->createMock(Config::class);
        $config->method('isEnforceOrderLimitsEnabled')->willReturnCallback(function (): bool {
            return $this->enabled;
        });
        $eligibility = $this->createMock(Eligibility::class);
        $eligibility->method('buyer')->willReturnCallback(function () {
            return $this->buyer;
        });
        $provider = $this->createMock(OrderLimitProvider::class);
        $provider->method('forSku')->willReturnCallback(function (array $buyer, string $sku) {
            $this->asked[] = $sku;

            return $this->answers[$sku] ?? null;
        });
        $priceCurrency = $this->createMock(PriceCurrencyInterface::class);
        $priceCurrency->method('format')->willReturnCallback(
            static function ($amount, $includeContainer, $precision, $scope, $currency) {
                return $currency . ' ' . number_format((float) $amount, 2);
            }
        );
        $presenter = new Presenter(
            $this->createMock(CatalogHelper::class),
            $priceCurrency,
            $this->createMock(PriceEnforcementSwitch::class)
        );

        return new OrderLimitChecker(
            $config,
            $eligibility,
            $provider,
            new ResponseMapper(),
            new AnswerMapper(),
            $presenter,
            $priceCurrency,
            new ChosenOption()
        );
    }

    private static function limited(?int $min, ?int $max, array $more = []): array
    {
        return [
            'status' => 'limited',
            'accountSpecific' => true,
            'limits' => array_merge(
                [[
                    'limitType' => 'product_qty',
                    'sku' => 'A',
                    'min' => $min,
                    'max' => $max,
                    'currency' => null,
                    'message' => 'seller text'
                ]],
                $more
            ),
        ];
    }

    private function line(int $id, string $sku, float $qty, string $name = 'Widget'): Item
    {
        $item = $this->getMockBuilder(Item::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getId', 'getProduct'])
            ->getMock();
        $item->method('getId')->willReturn($id);
        $item->method('getProduct')->willReturn($this->createMock(Product::class));
        $item->setData(['sku' => $sku, 'qty' => $qty, 'name' => $name]);

        return $item;
    }

    /**
     * @param Item[] $items
     */
    private function quote(array $items, float $grandTotal = 0.0): Quote
    {
        $quote = $this->getMockBuilder(Quote::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getAllVisibleItems', 'getStoreId'])
            ->getMock();
        $quote->method('getAllVisibleItems')->willReturn($items);
        $quote->method('getStoreId')->willReturn(1);
        $quote->setData('grand_total', $grandTotal);

        return $quote;
    }

    private function refusal(callable $call): ?string
    {
        try {
            $call();
        } catch (LocalizedException $e) {
            return $e->getMessage();
        }

        return null;
    }

    /**
     * @return array<string, array{0: float, 1: bool}>
     */
    public static function minBoundary(): array
    {
        return ['one below' => [4.0, true], 'at' => [5.0, false], 'above' => [6.0, false]];
    }

    /**
     * @dataProvider minBoundary
     */
    public function testTheMinimumAtAdd(float $qty, bool $refused): void
    {
        $this->answers['A'] = self::limited(5, null);

        $message = $this->refusal(function () use ($qty): void {
            $this->checker()->assertAdd($this->quote([]), 'A', $qty, 'Widget');
        });

        self::assertSame($refused, $message !== null);
    }

    /**
     * @return array<string, array{0: float, 1: bool}>
     */
    public static function maxBoundary(): array
    {
        return ['below' => [49.0, false], 'at' => [50.0, false], 'one above' => [51.0, true]];
    }

    /**
     * @dataProvider maxBoundary
     */
    public function testTheMaximumAtAdd(float $qty, bool $refused): void
    {
        $this->answers['A'] = self::limited(null, 50);

        $message = $this->refusal(function () use ($qty): void {
            $this->checker()->assertAdd($this->quote([]), 'A', $qty, 'Widget');
        });

        self::assertSame($refused, $message !== null);
    }

    public function testTheRefusalRepeatsTheNoticesSentence(): void
    {
        $this->answers['A'] = self::limited(5, 50);

        $message = $this->refusal(function (): void {
            $this->checker()->assertAdd($this->quote([$this->line(1, 'A', 40)]), 'A', 20, 'Widget');
        });

        // The add was refused, so the cart still holds 40: it never says "You have 60".
        self::assertSame(
            'Widget: Order between 5 and 50 units of this product. You have 40 in your cart and tried to add 20.',
            $message
        );
        self::assertStringNotContainsString("\u{2014}", (string) $message);
    }

    /**
     * Devstore Q/A finding #9. Mutations (applied, red, restored):
     *   M1  the add sentence says "You have <total> in your cart" -> this test
     *   M2  the update sentence says "You have" -> testARefusedChangeSaysWhatWasAskedFor
     *   M3  the submit sentence says "You tried to add" -> testTheOrderSubmitSaysWhatIsInTheCart
     */
    public function testARefusedAddToAnEmptyCartSaysWhatWasAttempted(): void
    {
        $this->answers['A'] = self::limited(2, 10);

        $message = $this->refusal(function (): void {
            $this->checker()->assertAdd($this->quote([]), 'A', 1, 'Widget');
        });

        self::assertSame('Widget: Order between 2 and 10 units of this product. You tried to add 1.', $message);
    }

    public function testARefusedChangeSaysWhatWasAskedFor(): void
    {
        $this->answers['A'] = self::limited(5, 50);
        $quote = $this->quote([$this->line(1, 'A', 10)]);

        $message = $this->refusal(function () use ($quote): void {
            $this->checker()->assertItemQuantities($quote, [1 => 51]);
        });

        self::assertSame('Widget: Order between 5 and 50 units of this product. You asked for 51.', $message);
    }

    public function testTheOrderSubmitSaysWhatIsInTheCart(): void
    {
        $this->answers['A'] = self::limited(5, 50);

        $message = $this->refusal(function (): void {
            $this->checker()->assertCart($this->quote([$this->line(1, 'A', 60)]));
        });

        self::assertSame('Widget: Order between 5 and 50 units of this product. You have 60 in your cart.', $message);
    }

    public function testQuantitiesAreSummedPerSkuAcrossLines(): void
    {
        // 10 + 20 meets a minimum of 25 that neither line meets alone.
        $this->answers['A'] = self::limited(25, null);
        $quote = $this->quote([$this->line(1, 'A', 10), $this->line(2, 'A', 20)]);

        self::assertNull($this->refusal(function () use ($quote): void {
            $this->checker()->assertCart($quote);
        }));
    }

    public function testAnUpdateChecksTheNewQuantity(): void
    {
        $this->answers['A'] = self::limited(5, 50);
        $quote = $this->quote([$this->line(1, 'A', 10), $this->line(2, 'B', 1)]);

        self::assertNotNull($this->refusal(function () use ($quote): void {
            $this->checker()->assertItemQuantities($quote, ['1' => 51]);
        }));
        self::assertNotNull($this->refusal(function () use ($quote): void {
            $this->checker()->assertItemQuantities($quote, [1 => 4]);
        }));
        self::assertNull($this->refusal(function () use ($quote): void {
            $this->checker()->assertItemQuantities($quote, [1 => 50]);
        }));
    }

    public function testRemovingALineIsNeverRefusedByItsMinimum(): void
    {
        $this->answers['A'] = self::limited(5, null);
        $quote = $this->quote([$this->line(1, 'A', 10)]);

        self::assertNull($this->refusal(function () use ($quote): void {
            $this->checker()->assertItemQuantities($quote, [1 => 0]);
        }));
    }

    public function testAChangeChecksOnlyTheSkusItTouches(): void
    {
        // B sits below its minimum; changing A must not be refused for it.
        $this->answers['A'] = self::limited(1, 100);
        $this->answers['B'] = [
            'status' => 'limited',
            'limits' => [['limitType' => 'product_qty', 'min' => 10, 'max' => null]]
        ];
        $quote = $this->quote([$this->line(1, 'A', 2), $this->line(2, 'B', 1)]);

        self::assertNull($this->refusal(function () use ($quote): void {
            $this->checker()->assertItemQuantities($quote, [1 => 3]);
            $this->checker()->assertAdd($quote, 'A', 1, 'Widget');
        }));
        self::assertNotNull($this->refusal(function () use ($quote): void {
            $this->checker()->assertCart($quote);
        }), 'the order submit checks every line');
    }

    /**
     * @return array<string, array{0: float, 1: bool}>
     */
    public static function totalMinBoundary(): array
    {
        return ['a cent below' => [499.99, true], 'at' => [500.0, false]];
    }

    /**
     * @dataProvider totalMinBoundary
     */
    public function testTheOrderTotalMinimumAtSubmit(float $total, bool $refused): void
    {
        $this->answers['A'] = self::limited(null, null, [
            ['limitType' => 'order_total', 'min' => 500, 'max' => null, 'currency' => 'USD'],
        ]);

        $message = $this->refusal(function () use ($total): void {
            $this->checker()->assertCart($this->quote([$this->line(1, 'A', 1)], $total));
        });

        self::assertSame($refused, $message !== null);
        if ($refused) {
            self::assertSame('The order total must be at least USD 500.00.', $message);
        }
    }

    /**
     * @return array<string, array{0: float, 1: bool}>
     */
    public static function totalMaxBoundary(): array
    {
        return ['at' => [1000.0, false], 'a cent above' => [1000.01, true]];
    }

    /**
     * @dataProvider totalMaxBoundary
     */
    public function testTheOrderTotalMaximumAtSubmit(float $total, bool $refused): void
    {
        $this->answers['A'] = ['status' => 'limited', 'limits' => [
            ['limitType' => 'order_total', 'min' => null, 'max' => 1000, 'currency' => null],
        ]];

        $message = $this->refusal(function () use ($total): void {
            $this->checker()->assertCart($this->quote([$this->line(1, 'A', 1)], $total));
        });

        self::assertSame($refused, $message !== null);
    }

    public function testAnOrderTotalLimitInAnotherCurrencyDoesNotApply(): void
    {
        $this->answers['A'] = ['status' => 'limited', 'limits' => [
            ['limitType' => 'order_total', 'min' => 500, 'max' => null, 'currency' => 'EUR'],
        ]];

        self::assertNull($this->refusal(function (): void {
            $this->checker()->assertCart($this->quote([$this->line(1, 'A', 1)], 10.0));
        }));
    }

    public function testAnOrderTotalLimitIsNotCheckedWhenAddingToTheCart(): void
    {
        $this->answers['A'] = ['status' => 'limited', 'limits' => [
            ['limitType' => 'order_total', 'min' => 500, 'max' => null, 'currency' => null],
        ]];

        self::assertNull($this->refusal(function (): void {
            $this->checker()->assertAdd($this->quote([], 10.0), 'A', 1, 'Widget');
        }));
    }

    /**
     * A rule TackQuote names for the cart, and the answers of a shirt whose sizes share it.
     */
    private static function rule(?int $min, ?int $max, ?string $group = 'shirt', array $more = []): array
    {
        return $more + [
            'limitType' => $group === null ? 'per_product_qty' : 'product_qty',
            'min' => $min,
            'max' => $max,
            'currency' => null,
            'message' => null,
            'group' => $group,
            'wholeProduct' => $group === 'shirt',
        ];
    }

    private function shirt(array ...$rules): void
    {
        // `limits` is the page's notice; the cart must not read it when `cartRules` is there.
        $page = ['limitType' => 'product_qty', 'min' => 90, 'max' => 95];
        $this->answers['S'] = ['status' => 'limited', 'limits' => [$page], 'cartRules' => $rules];
        $this->answers['M'] = $this->answers['S'];
        $this->answers['MUG'] = ['status' => 'none', 'cartRules' => []];
    }

    private function sizes(float $s, float $m, float $mug = 0.0): Quote
    {
        $lines = [1 => ['S', $s, 'Shirt'], 2 => ['M', $m, 'Shirt'], 3 => ['MUG', $mug, 'Mug']];
        $items = [];
        foreach ($lines as $id => $line) {
            if ($line[1] > 0) {
                $items[] = $this->line($id, ...$line);
            }
        }

        return $this->quote($items);
    }

    private function submit(Quote $quote): ?string
    {
        return $this->refusal(function () use ($quote): void {
            $this->checker()->assertCart($quote);
        });
    }

    private function change(Quote $quote, array $quantities): ?string
    {
        return $this->refusal(function () use ($quote, $quantities): void {
            $this->checker()->assertItemQuantities($quote, $quantities);
        });
    }

    private function add(Quote $quote, string $sku, float $qty): ?string
    {
        return $this->refusal(function () use ($quote, $sku, $qty): void {
            $this->checker()->assertAdd($quote, $sku, $qty, 'Shirt');
        });
    }

    /**
     * A cart with black and white S of one configurable tee; Magento names both lines "Tee".
     */
    private function tees(float $black, float $white): Quote
    {
        $type = $this->createMock(Configurable::class);
        $type->method('getConfigurableAttributesAsArray')->willReturn([
            93 => ['attribute_id' => '93', 'options' => [
                ['value' => '4', 'label' => 'White'],
                ['value' => '5', 'label' => 'Black'],
            ]],
            150 => ['attribute_id' => '150', 'options' => [['value' => '6', 'label' => 'S']]],
        ]);
        $tee = $this->createMock(Product::class);
        $tee->method('getTypeId')->willReturn('configurable');
        $tee->method('getTypeInstance')->willReturn($type);
        $items = [];
        foreach ([['S', $black, '5'], ['M', $white, '4']] as $id => [$sku, $qty, $color]) {
            $item = $this->getMockBuilder(Item::class)
                ->disableOriginalConstructor()
                ->onlyMethods(['getId', 'getProduct', 'getBuyRequest'])
                ->getMock();
            $item->method('getId')->willReturn($id + 1);
            $item->method('getProduct')->willReturn($tee);
            $item->method('getBuyRequest')->willReturn(
                new DataObject(['super_attribute' => [93 => $color, 150 => '6']])
            );
            $item->setData(['sku' => $sku, 'qty' => $qty, 'name' => 'Tee']);
            $items[] = $item;
        }

        return $this->quote($items);
    }

    public function testALimitOnOneOptionNamesIt(): void
    {
        $this->answers['S'] = self::limited(3, 10);
        $this->answers['M'] = self::limited(null, 4);

        self::assertSame([
            'Tee (Black, S): Order between 3 and 10 units. You have 18 in your cart.',
            'Tee (White, S): Maximum order quantity: 4 units. You have 5 in your cart.',
        ], $this->checker()->cartProblems($this->tees(18, 5)));
        self::assertSame(
            'Tee (Black, S): Order between 3 and 10 units. You have 6 in your cart and tried to add 5.',
            $this->add($this->tees(6, 1), 'S', 5)
        );
        $this->answers['L'] = self::limited(null, 4);
        self::assertSame(
            'Shirt (Black, L): Maximum order quantity: 4 units. You tried to add 5.',
            $this->refusal(function (): void {
                $option = static fn (): string => 'Black, L';
                $this->checker()->assertAdd($this->tees(6, 1), 'L', 5, 'Shirt', null, $option);
            })
        );
    }

    /**
     * @return array<string, array{0: array, 1: string}>
     */
    public static function wholeProduct(): array
    {
        return [
            'both' => [self::rule(30, 40), 'Order between 30 and 40 units across all options.'],
            'minimum' => [self::rule(30, null), 'Minimum order quantity: 30 units across all options.'],
            'maximum' => [self::rule(null, 4), 'Maximum order quantity: 4 units across all options.'],
        ];
    }

    /**
     * @dataProvider wholeProduct
     */
    public function testALimitOnTheWholeProductSaysWhatItCounts(array $rule, string $sentence): void
    {
        $this->shirt($rule);

        self::assertSame(
            ['Tee: ' . $sentence . ' You have 12 in your cart.'],
            $this->checker()->cartProblems($this->tees(6, 6))
        );
        self::assertSame(
            ['Tee: ' . $sentence . ' You have 12 in your cart.'],
            $this->checker()->cartProblems($this->tees(12, 0)),
            'also with one option in the cart'
        );
    }

    public function testAPageThatNamesTheOptionGetsTheMessageWithoutIt(): void
    {
        $this->answers['S'] = self::limited(3, 10);
        $checker = $this->checker();
        $add = function () use ($checker): void {
            $checker->assertAdd($this->tees(6, 1), 'S', 6, 'Tee');
        };

        self::assertSame(
            'Order between 3 and 10 units. You have 6 in your cart and tried to add 6.',
            $this->refusal(static function () use ($checker, $add): void {
                $checker->unnamed($add);
            })
        );
        self::assertSame(
            'Tee (Black, S): Order between 3 and 10 units. You have 6 in your cart and tried to add 6.',
            $this->refusal($add),
            'the next page names it again, also after a refusal'
        );
    }

    public function testAWholeProductsSizesAreCountedTogetherAtSubmit(): void
    {
        $this->shirt(self::rule(3, 10));

        self::assertNull($this->submit($this->sizes(2, 2)));
        self::assertNull($this->submit($this->sizes(1, 2)), 'exactly the minimum');
        self::assertNull($this->submit($this->sizes(4, 6, 50)), 'exactly the maximum, beside another product');
        self::assertSame(
            'Shirt: Order between 3 and 10 units of this product. You have 12 in your cart.',
            $this->submit($this->sizes(6, 6)),
            'one message, not one for each size'
        );
        self::assertSame(
            'Shirt: Order between 3 and 10 units of this product. You have 2 in your cart.',
            $this->submit($this->sizes(1, 1))
        );
    }

    public function testChangingOneSizeCountsTheOthers(): void
    {
        $this->shirt(self::rule(3, 10));

        self::assertSame(
            'Shirt: Order between 3 and 10 units of this product. With this change you would have 11 in your cart.',
            $this->change($this->sizes(2, 6), [1 => 5])
        );
        self::assertNull($this->change($this->sizes(2, 6), [1 => 4]));
        self::assertNull($this->change($this->sizes(2, 2), [1 => 1]), '1 S and 2 M meet a minimum of 3');
        self::assertNotNull($this->change($this->sizes(2, 1), [1 => 1]));
        self::assertNull($this->change($this->sizes(2, 2), [1 => 0]), 'taking a size out is never refused');
        self::assertSame(
            'Shirt: Order between 3 and 10 units of this product. You asked for 11.',
            $this->change($this->sizes(2, 0), [1 => 11])
        );
    }

    public function testAddingASizeCountsTheOthersAndLeavesTheMinimumForLater(): void
    {
        $this->shirt(self::rule(3, 10));

        self::assertNull($this->add($this->sizes(0, 0), 'S', 2), 'the other sizes may follow');
        self::assertNull($this->add($this->sizes(0, 6), 'S', 4));
        self::assertSame(
            'Shirt: Order between 3 and 10 units of this product. You have 6 in your cart and tried to add 5.',
            $this->add($this->sizes(0, 6), 'S', 5)
        );
        // A rule set on this very SKU keeps refusing at once.
        $this->shirt(self::rule(3, null, 'only-s'));
        self::assertNotNull($this->add($this->sizes(0, 0), 'S', 2));
    }

    public function testARuleOnEachSkuStaysOnEachSku(): void
    {
        $this->shirt(self::rule(3, 10, null));

        self::assertNull($this->submit($this->sizes(6, 6)));
        self::assertNotNull($this->submit($this->sizes(2, 2)));
    }

    public function testEveryRuleOnASkuIsChecked(): void
    {
        $this->shirt(self::rule(3, 20), self::rule(null, 4, null));
        self::assertSame(
            'Shirt: Maximum order quantity: 4 units. You have 5 in your cart.',
            $this->submit($this->sizes(5, 4))
        );

        $this->shirt(self::rule(null, 4, null), self::rule(null, 5, null));
        self::assertNotNull($this->submit($this->sizes(5, 0)), 'the second rule does not hide the first');
        self::assertSame(
            'Shirt: Maximum order quantity: 4 units. You have 5 in your cart.',
            $this->submit($this->sizes(5, 0)),
            'each rule counts the units once'
        );
        self::assertNull($this->submit($this->sizes(3, 0)));

        // Said twice by two rules, read once.
        $this->shirt(self::rule(null, 4), self::rule(null, 4, 'other'));
        self::assertSame(1, substr_count((string) $this->change($this->sizes(2, 0), [1 => 5]), 'Maximum'));
    }

    public function testAnotherLineIsAskedAboutOnlyWhenItCanDecide(): void
    {
        $this->shirt(self::rule(3, 10));

        $this->change($this->sizes(2, 2, 3), [1 => 3]);
        self::assertSame(['S'], $this->asked, 'met without the others, and the whole cart is within 10');
        $this->change($this->sizes(2, 2, 7), [1 => 3]);
        self::assertSame(['S', 'S', 'M', 'MUG'], $this->asked);
    }

    public function testAMissingAnswerRefusesNoMinimumButStillAMaximum(): void
    {
        $this->shirt(self::rule(3, 10));
        $this->answers['M'] = null;

        self::assertNull($this->submit($this->sizes(2, 2)), 'M may well be a size of the same product');
        self::assertNull($this->change($this->sizes(5, 2), [1 => 2]));
        self::assertNotNull($this->submit($this->sizes(11, 2)));
    }

    public function testAnOlderTackQuoteIsCheckedPerSkuByItsFirstRule(): void
    {
        $this->answers['S'] = self::limited(3, 10, [['limitType' => 'product_qty', 'min' => null, 'max' => 1]]);
        $this->answers['M'] = $this->answers['S'];

        self::assertNull($this->submit($this->sizes(6, 6)));
        self::assertNotNull($this->submit($this->sizes(2, 3)));
    }

    public function testNoAnswerRefusesNothing(): void
    {
        self::assertNull($this->refusal(function (): void {
            $this->checker()->assertAdd($this->quote([]), 'A', 1000, 'Widget');
            $this->checker()->assertCart($this->quote([$this->line(1, 'A', 1000)]));
        }));
    }

    public function testTheSwitchOffOrAnIneligibleCallerRefusesNothing(): void
    {
        $this->answers['A'] = self::limited(5, null);

        $this->enabled = false;
        self::assertNull($this->refusal(function (): void {
            $this->checker()->assertAdd($this->quote([]), 'A', 1, 'Widget');
        }));

        $this->enabled = true;
        $this->buyer = null;
        self::assertNull($this->refusal(function (): void {
            $this->checker()->assertAdd($this->quote([]), 'A', 1, 'Widget');
        }));
    }

    /**
     * What the cart page says; nothing is refused.
     */
    private function problems(Quote $quote): array
    {
        return $this->checker()->cartProblems($quote);
    }

    public function testACartThatIsAlreadyOverALimitIsNamedOnTheCartPage(): void
    {
        $this->answers['A'] = self::limited(3, 10);
        $this->answers['B'] = self::limited(3, 10);
        $quote = $this->quote([$this->line(1, 'A', 18), $this->line(2, 'B', 2, 'Mug'), $this->line(3, 'C', 99)]);
        $this->answers['C'] = ['status' => 'none'];

        self::assertSame([
            'Widget: Order between 3 and 10 units of this product. You have 18 in your cart.',
            'Mug: Order between 3 and 10 units of this product. You have 2 in your cart.',
        ], $this->problems($quote));
    }

    public function testTheCartPageCountsAWholeProductTogether(): void
    {
        $this->shirt(self::rule(3, 10));

        self::assertSame([], $this->problems($this->sizes(2, 2)));
        self::assertSame(
            ['Shirt: Order between 3 and 10 units of this product. You have 12 in your cart.'],
            $this->problems($this->sizes(6, 6))
        );
    }

    public function testTheCartPageIsSilentForAnyoneTheLimitsDoNotHold(): void
    {
        $this->answers['A'] = self::limited(3, 10);
        $quote = $this->quote([$this->line(1, 'A', 18)]);

        $this->buyer = null;
        self::assertSame([], $this->problems($quote));
        $this->buyer = self::BUYER;
        $this->enabled = false;
        self::assertSame([], $this->problems($quote));
        self::assertSame([], $this->asked);
    }

    public function testTheCartPageStopsAskingAtTheFirstFailedLookup(): void
    {
        $this->answers['A'] = self::limited(3, 10);
        $this->answers['D'] = self::limited(3, 10);
        $quote = $this->quote([
            $this->line(1, 'A', 18),
            $this->line(2, 'DOWN', 1),
            $this->line(3, 'D', 18),
        ]);

        self::assertCount(1, $this->problems($quote), 'what was answered is still said');
        self::assertNotContains('D', $this->asked);
    }

    public function testACartOfManyProductsIsCheckedAtTheOrderOnly(): void
    {
        $lines = [];
        for ($i = 0; $i < OrderLimitChecker::PAGE_SKUS; $i++) {
            $this->answers['P' . $i] = self::limited(3, 10);
            $lines[] = $this->line($i + 1, 'P' . $i, 18, 'Product ' . $i);
        }
        self::assertCount(OrderLimitChecker::PAGE_SKUS, $this->problems($this->quote($lines)));

        $lines[] = $this->line(99, 'P0', 1);
        self::assertCount(OrderLimitChecker::PAGE_SKUS, $this->problems($this->quote($lines)), 'lines are not SKUs');

        $lines[] = $this->line(100, 'ONE-MORE', 1);
        self::assertSame([], $this->problems($this->quote($lines)));
    }

    public function testAnOverLimitQuantityMayBeLowered(): void
    {
        $this->answers['A'] = self::limited(3, 10);
        $quote = $this->quote([$this->line(1, 'A', 18)]);

        self::assertNull($this->change($quote, [1 => 12]), 'the cart page still says it is over');
        self::assertNotNull($this->change($quote, [1 => 19]));
        self::assertNotNull($this->change($quote, [1 => 18]), 'no better than before');
        self::assertNotNull($this->change($quote, [1 => 2]), 'below the minimum is still refused');
    }

    public function testLoweringOneSizeOfAnOverLimitProductIsAccepted(): void
    {
        $this->shirt(self::rule(3, 10));

        self::assertNull($this->change($this->sizes(12, 8), [1 => 5]));
        self::assertNotNull($this->change($this->sizes(12, 8), [1 => 5, 2 => 15]));
    }

    public function testEditingALineDoesNotCountItTwice(): void
    {
        $this->answers['A'] = self::limited(3, 10);
        $this->answers['B'] = self::limited(3, 10);
        $quote = $this->quote([$this->line(1, 'A', 8), $this->line(2, 'B', 4)]);
        $edit = function (string $sku, float $qty, ?int $line) use ($quote): ?string {
            return $this->refusal(function () use ($quote, $sku, $qty, $line): void {
                $this->checker()->assertAdd($quote, $sku, $qty, 'Widget', $line);
            });
        };

        self::assertNull($edit('A', 9, 1));
        self::assertNotNull($edit('A', 9, null), 'a plain add joins the line');
        // Line 1 turned into B joins the B already there: 4 + 8.
        self::assertSame(
            'Widget: Order between 3 and 10 units of this product. You asked for 12.',
            $edit('B', 8, 1)
        );
    }
}
