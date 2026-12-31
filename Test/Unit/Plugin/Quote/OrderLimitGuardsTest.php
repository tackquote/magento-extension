<?php
/**
 * The order-limit plugins hand the checker the right quantities: the add request read as
 * Quote::addProduct() reads it, an API quantity change, and a cart-page update with removals.
 *
 * @package TackQuote_Quotes
 */

declare(strict_types=1);

namespace TackQuote\Quotes\Test\Unit\Plugin\Quote;

use Magento\Catalog\Model\Product;
use Magento\Checkout\Controller\Cart\UpdateItemQty;
use Magento\Checkout\Model\Cart;
use Magento\Checkout\Model\Cart\RequestQuantityProcessor;
use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\ConfigurableProduct\Model\Product\Type\Configurable;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\App\Response\Http as HttpResponse;
use Magento\Framework\DataObject;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Phrase;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Quote\Api\CartItemRepositoryInterface;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Api\Data\CartItemInterface;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\QuoteManagement;
use PHPUnit\Framework\TestCase;
use TackQuote\Quotes\Model\Enforce\CartFormQuantities;
use TackQuote\Quotes\Model\Enforce\ChosenOption;
use TackQuote\Quotes\Model\Enforce\OrderLimitChecker;
use TackQuote\Quotes\Model\QuoteCheckout\QuotedCart;
use TackQuote\Quotes\Model\QuoteCheckout\QuotedLine;
use TackQuote\Quotes\Plugin\Checkout\OrderLimitItemQtyGuard;
use TackQuote\Quotes\Plugin\Checkout\OrderLimitUpdateItemsGuard;
use TackQuote\Quotes\Plugin\Quote\OrderLimitCartGuard;
use TackQuote\Quotes\Plugin\Quote\OrderLimitCartItemRepositoryGuard;
use TackQuote\Quotes\Plugin\Quote\OrderLimitGraphQlUpdateGuard;
use TackQuote\Quotes\Plugin\Quote\OrderLimitSubmitGuard;

/**
 * @covers \TackQuote\Quotes\Plugin\Quote\OrderLimitCartGuard
 * @covers \TackQuote\Quotes\Plugin\Quote\OrderLimitCartItemRepositoryGuard
 * @covers \TackQuote\Quotes\Plugin\Checkout\OrderLimitUpdateItemsGuard
 * @covers \TackQuote\Quotes\Plugin\Checkout\OrderLimitItemQtyGuard
 * @covers \TackQuote\Quotes\Plugin\Quote\OrderLimitGraphQlUpdateGuard
 * @covers \TackQuote\Quotes\Model\Enforce\CartFormQuantities
 * @covers \TackQuote\Quotes\Plugin\Quote\OrderLimitSubmitGuard
 */
class OrderLimitGuardsTest extends TestCase
{
    private static function quotedCart(): QuotedCart
    {
        return new QuotedCart(new QuotedLine(new Json()));
    }

    private static function guard(OrderLimitChecker $checker): OrderLimitCartGuard
    {
        return new OrderLimitCartGuard($checker, self::quotedCart(), new ChosenOption());
    }

    public function testAnAcceptedQuoteBeingPutIntoTheCartIsNotLimitChecked(): void
    {
        $checker = $this->createMock(OrderLimitChecker::class);
        $checker->expects(self::never())->method('assertAdd');
        $quotedCart = self::quotedCart();
        $quotedCart->startBuilding();

        (new OrderLimitCartGuard($checker, $quotedCart, new ChosenOption()))
            ->beforeAddProduct($this->createMock(Quote::class), $this->product('simple'), 7);
    }

    private function product(string $type): Product
    {
        $product = $this->createMock(Product::class);
        $product->method('getTypeId')->willReturn($type);
        $product->method('getSku')->willReturn('A');
        $product->method('getName')->willReturn('Widget');

        return $product;
    }

    /**
     * @return array<string, array{0: mixed, 1: float}>
     */
    public static function requests(): array
    {
        return [
            'no request' => [null, 1.0],
            'a number' => [12, 12.0],
            'a numeric string' => ['3', 3.0],
            'a DataObject' => [new DataObject(['qty' => 25]), 25.0],
            'a DataObject without qty' => [new DataObject([]), 1.0],
            'zero' => [0, 1.0],
            'garbage' => [['qty' => 4], 1.0],
        ];
    }

    /**
     * @dataProvider requests
     * @param mixed $request
     */
    public function testTheAddedQuantityIsReadAsAddProductReadsIt($request, float $expected): void
    {
        $guard = self::guard($this->createMock(OrderLimitChecker::class));

        self::assertSame($expected, $guard->requestedQty($request));
    }

    public function testAnAddOfASimpleProductIsChecked(): void
    {
        $quote = $this->createMock(Quote::class);
        $checker = $this->createMock(OrderLimitChecker::class);
        $checker->expects(self::once())->method('assertAdd')->with($quote, 'A', 7.0, 'Widget');

        self::guard($checker)->beforeAddProduct($quote, $this->product('simple'), 7);
    }

    /**
     * A shirt with a color (93) and a size (150), whose black S is SKU TEE-BK-S.
     */
    private function shirt(): Product
    {
        $option = $this->createMock(Product::class);
        $option->method('getSku')->willReturn('TEE-BK-S');
        $type = $this->createMock(Configurable::class);
        $type->method('getConfigurableAttributes')->willReturn([
            new DataObject(['attribute_id' => '93']),
            new DataObject(['attribute_id' => '150']),
        ]);
        $type->method('getProductByAttributes')->willReturnCallback(static function (array $choice) use ($option) {
            // Like Magento's own: a choice left out finds the first option that fits the rest.
            return ($choice[93] ?? '') === '5' && in_array($choice[150] ?? '', ['', '6'], true) ? $option : null;
        });
        $type->method('getConfigurableAttributesAsArray')->willReturn([
            93 => ['attribute_id' => '93', 'options' => [
                ['value' => '4', 'label' => 'White'],
                ['value' => '5', 'label' => 'Black'],
            ]],
            150 => ['attribute_id' => '150', 'options' => [['value' => '6', 'label' => 'S']]],
        ]);
        $product = $this->createMock(Product::class);
        $product->method('getTypeId')->willReturn('configurable');
        $product->method('getSku')->willReturn('TEE');
        $product->method('getName')->willReturn('Tee');
        $product->method('getTypeInstance')->willReturn($type);

        return $product;
    }

    public function testAnAddOfAConfigurableIsCheckedOnTheChosenOption(): void
    {
        $quote = $this->createMock(Quote::class);
        $checker = $this->createMock(OrderLimitChecker::class);
        $checker->expects(self::once())->method('assertAdd')->with($quote, 'TEE-BK-S', 6.0, 'Tee', null);

        self::guard($checker)->beforeAddProduct(
            $quote,
            $this->shirt(),
            new DataObject(['qty' => 6, 'super_attribute' => [93 => '5', 150 => '6']])
        );
    }

    public function testTheChosenOptionIsNamedForARefusal(): void
    {
        $named = [];
        $checker = $this->createMock(OrderLimitChecker::class);
        $checker->method('assertAdd')->willReturnCallback(
            static function ($cart, $sku, $qty, $name, $line, callable $option) use (&$named): void {
                $named[] = $option();
            }
        );
        $guard = self::guard($checker);
        $quote = $this->createMock(Quote::class);

        $blackS = new DataObject(['super_attribute' => [150 => '6', 93 => '5']]);
        $guard->beforeAddProduct($quote, $this->shirt(), $blackS);
        $guard->beforeAddProduct($quote, $this->product('simple'), 7);
        $guard->beforeAddProduct($quote, $this->product('simple'), new DataObject(['super_attribute' => [93 => '5']]));

        self::assertSame(['Black, S', '', ''], $named, 'in the order of the product page');
    }

    /**
     * @return array<string, array{0: mixed}>
     */
    public static function noOption(): array
    {
        return [
            'a plain quantity' => [7],
            'no choice' => [new DataObject(['qty' => 7])],
            'one of two choices' => [new DataObject(['qty' => 7, 'super_attribute' => [93 => '5']])],
            'an empty choice' => [new DataObject(['qty' => 7, 'super_attribute' => [93 => '5', 150 => '']])],
            'an option that is gone' => [new DataObject(['qty' => 7, 'super_attribute' => [93 => '5', 150 => '9']])],
        ];
    }

    /**
     * @dataProvider noOption
     * @param mixed $request
     */
    public function testAnAddWithoutAnOptionIsLeftToMagento($request): void
    {
        $checker = $this->createMock(OrderLimitChecker::class);
        $checker->expects(self::never())->method('assertAdd');

        self::guard($checker)
            ->beforeAddProduct($this->createMock(Quote::class), $this->shirt(), $request);
    }

    public function testABundleIsLeftToTheCartPage(): void
    {
        $checker = $this->createMock(OrderLimitChecker::class);
        $checker->expects(self::never())->method('assertAdd');

        self::guard($checker)
            ->beforeAddProduct($this->createMock(Quote::class), $this->product('bundle'), 7);
    }

    private static function refused(): void
    {
        throw new \RuntimeException('refused');
    }

    public function testAnEditedLineIsNamedAndForgottenAlsoAfterARefusal(): void
    {
        $quote = $this->createMock(Quote::class);
        $product = $this->product('simple');
        $replaced = [];
        $checker = $this->createMock(OrderLimitChecker::class);
        $checker->method('assertAdd')->willReturnCallback(
            static function ($cart, $sku, $qty, $name, $line) use (&$replaced): void {
                $replaced[] = $line;
            }
        );
        $guard = self::guard($checker);

        try {
            $guard->aroundUpdateItem($quote, static function (...$args) use ($guard, $quote, $product) {
                self::assertSame(['4', 'request', 'params'], $args);
                $guard->beforeAddProduct($quote, $product, 2);
                self::refused();
            }, '4', 'request', 'params');
            self::fail('the refusal must reach the caller');
        } catch (\RuntimeException $e) {
            $guard->beforeAddProduct($quote, $product, 2);
        }

        self::assertSame([4, null], $replaced);
    }

    /**
     * Three lines, 10 units each.
     */
    private function threeLines(): Quote
    {
        $quote = $this->createMock(Quote::class);
        $quote->method('getItemById')->willReturnCallback(static function ($id) {
            return in_array((int) $id, [1, 2, 3], true) ? new DataObject(['id' => $id, 'qty' => 10]) : false;
        });

        return $quote;
    }

    public function testAGraphQlQuantityChangeIsCheckedAsOneCart(): void
    {
        $quote = $this->threeLines();
        $checker = $this->createMock(OrderLimitChecker::class);
        $checker->expects(self::once())->method('assertItemQuantities')->with($quote, [1 => 17.0, 2 => 0.0]);

        (new OrderLimitGraphQlUpdateGuard($checker, new CartFormQuantities()))->beforeProcessCartItems(
            new \stdClass(),
            $quote,
            [
                ['cart_item_id' => '1', 'quantity' => 17.0],
                ['cart_item_id' => 2, 'quantity' => 0],
                ['cart_item_id' => 3],
                ['quantity' => 5],
            ]
        );
    }

    /**
     * Run the cart page's check of its form.
     *
     * @param string|null $refusal What the checker says, null for nothing.
     * @param array $core What Magento's own check answered.
     * @return array The answer the browser gets.
     */
    private function itemQtyAnswer(?string $refusal, array $core, $cart): array
    {
        $body = '';
        $response = $this->createMock(HttpResponse::class);
        $response->method('getContent')->willReturnCallback(static function () use (&$body) {
            return $body;
        });
        $response->method('representJson')->willReturnCallback(static function ($json) use (&$body, $response) {
            $body = $json;

            return $response;
        });
        $request = $this->createMock(RequestInterface::class);
        $request->method('getParam')->with('cart')->willReturn($cart);
        $controller = $this->createMock(UpdateItemQty::class);
        $controller->method('getRequest')->willReturn($request);
        $controller->method('getResponse')->willReturn($response);
        $session = $this->getMockBuilder(CheckoutSession::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getQuote'])
            ->getMock();
        $session->method('getQuote')->willReturn($this->threeLines());
        $processor = $this->createMock(RequestQuantityProcessor::class);
        $processor->method('process')->willReturnArgument(0);
        $checked = false;
        $checker = $this->createMock(OrderLimitChecker::class);
        $checker->method('assertItemQuantities')->willReturnCallback(
            static function ($quote, array $quantities) use ($refusal, &$checked): void {
                $checked = true;
                if ($refusal !== null && $quantities !== []) {
                    throw new LocalizedException(new Phrase($refusal));
                }
            }
        );

        (new OrderLimitItemQtyGuard($checker, new CartFormQuantities(), $processor, $session, new Json()))
            ->aroundExecute($controller, static function () use ($response, $core, $cart, &$checked): void {
                // Magento sets the new quantities on the cart here: the limits must be read before.
                self::assertSame(is_array($cart), $checked);
                $response->representJson(json_encode($core));
            });

        return json_decode($body, true);
    }

    public function testTheCartPageCheckAnswersTheRefusalForEveryChangedLine(): void
    {
        $answer = $this->itemQtyAnswer('Too many.', ['success' => true], [
            1 => ['qty' => '17'],
            2 => ['qty' => '10'],
            3 => ['qty' => '4'],
        ]);

        self::assertFalse($answer['success']);
        self::assertSame(
            [['error' => 'Too many.', 'itemId' => 1], ['error' => 'Too many.', 'itemId' => 3]],
            json_decode($answer['error_message'], true)
        );
    }

    public function testTheCartPageCheckOtherwiseKeepsMagentosAnswer(): void
    {
        $cart = [1 => ['qty' => '17']];
        $stock = ['success' => false, 'error_message' => 'The requested qty is not available'];

        self::assertSame(['success' => true], $this->itemQtyAnswer(null, ['success' => true], $cart));
        self::assertSame($stock, $this->itemQtyAnswer('Too many.', $stock, $cart), 'stock comes first');
        self::assertSame(['success' => true], $this->itemQtyAnswer('Too many.', ['success' => true], null));
    }

    public function testAnApiQuantityChangeOnAnExistingLineIsChecked(): void
    {
        $cart = $this->createMock(Quote::class);
        $cart->method('getItemById')->with(4)->willReturn(new DataObject(['id' => 4]));
        $carts = $this->createMock(CartRepositoryInterface::class);
        $carts->method('get')->with(11)->willReturn($cart);
        $item = $this->createMock(CartItemInterface::class);
        $item->method('getItemId')->willReturn(4);
        $item->method('getQuoteId')->willReturn('11');
        $item->method('getQty')->willReturn(60);
        $checker = $this->createMock(OrderLimitChecker::class);
        $checker->expects(self::once())->method('assertItemQuantities')->with($cart, [4 => 60.0]);

        (new OrderLimitCartItemRepositoryGuard($checker, $carts))
            ->beforeSave($this->createMock(CartItemRepositoryInterface::class), $item);
    }

    public function testANewApiLineIsLeftToTheAddGuard(): void
    {
        $item = $this->createMock(CartItemInterface::class);
        $item->method('getItemId')->willReturn(null);
        $carts = $this->createMock(CartRepositoryInterface::class);
        $carts->expects(self::never())->method('get');
        $checker = $this->createMock(OrderLimitChecker::class);
        $checker->expects(self::never())->method('assertItemQuantities');

        (new OrderLimitCartItemRepositoryGuard($checker, $carts))
            ->beforeSave($this->createMock(CartItemRepositoryInterface::class), $item);
    }

    public function testTheCartPageUpdateIsCheckedWithRemovalsAsZero(): void
    {
        $quote = $this->threeLines();
        $cart = $this->createMock(Cart::class);
        $cart->method('getQuote')->willReturn($quote);
        $checker = $this->createMock(OrderLimitChecker::class);
        $checker->expects(self::once())->method('assertItemQuantities')->with($quote, [1 => 0.0, 2 => 30.0, 3 => 0.0]);

        (new OrderLimitUpdateItemsGuard($checker, new CartFormQuantities()))->beforeUpdateItems($cart, [
            1 => ['qty' => 5, 'remove' => 1],
            2 => ['qty' => '30'],
            3 => ['qty' => 0],
            99 => ['qty' => 4],
            4 => 'junk',
        ]);
    }

    public function testALineTheFormLeavesAsItIsIsNotAChange(): void
    {
        $quote = $this->threeLines();
        $cart = $this->createMock(Cart::class);
        $cart->method('getQuote')->willReturn($quote);
        $checker = $this->createMock(OrderLimitChecker::class);
        $checker->expects(self::once())->method('assertItemQuantities')->with($quote, [2 => 4.0]);

        (new OrderLimitUpdateItemsGuard($checker, new CartFormQuantities()))->beforeUpdateItems($cart, [
            1 => ['qty' => '10'],
            2 => ['qty' => '4'],
        ]);
    }

    public function testTheOrderSubmitChecksTheWholeCart(): void
    {
        $quote = $this->createMock(Quote::class);
        $checker = $this->createMock(OrderLimitChecker::class);
        $checker->expects(self::once())->method('assertCart')->with($quote);

        (new OrderLimitSubmitGuard(
            $checker,
            self::quotedCart()
        ))->beforeSubmit($this->createMock(QuoteManagement::class), $quote);
    }

    public function testAnIntactAcceptedQuoteIsNotLimitCheckedAtSubmit(): void
    {
        $quote = $this->createMock(Quote::class);
        $checker = $this->createMock(OrderLimitChecker::class);
        $checker->expects(self::never())->method('assertCart');
        $quotedCart = $this->createMock(QuotedCart::class);
        $quotedCart->method('isIntact')->with($quote)->willReturn(true);

        (new OrderLimitSubmitGuard(
            $checker,
            $quotedCart
        ))->beforeSubmit($this->createMock(QuoteManagement::class), $quote);
    }
}
