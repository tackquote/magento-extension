<?php
/**
 * An accepted quote becomes one Magento order, whatever happens on the way.
 *
 * Mutation proof (Model/PricedOrder/Management.php):
 *   M1 place(): drop the `$earlier !== null` answer          -> testARepeatAnswersTheFirstOrder
 *   M2 orderOf(): answer null without orderOfCart()          -> testADeadRequestsOrderIsFound
 *   M3 claim(): drop the CLAIM_SECONDS comparison            -> testAnotherRequestIsPlacingIt
 *   M4 placeClaimed(): drop the nameCart() check             -> testALostClaimPlacesNothing
 *   M5 placeClaimed(): drop release() in the Refused catch   -> testARefusalGivesTheClaimBack
 *   M6 placeClaimed(): refuse on any exception without orderOfCart() -> testAnOrderSavedBeforeAnErrorCounts
 *   M7 drop `finally`                                        -> testTheFlagsAreOnOnlyWhilePlacing
 *
 * @package TackQuote_Quotes
 */

declare(strict_types=1);

namespace TackQuote\Quotes\Test\Unit\Model\PricedOrder;

use Magento\Framework\Event\ManagerInterface;
use Magento\Framework\Math\Random;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Framework\Stdlib\DateTime\DateTime;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\QuoteManagement;
use Magento\Sales\Model\Order as SalesOrder;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use TackQuote\Quotes\Api\Data\PricedOrderResultInterfaceFactory;
use TackQuote\Quotes\Model\PricedOrder\CartMaker;
use TackQuote\Quotes\Model\PricedOrder\Ledger;
use TackQuote\Quotes\Model\PricedOrder\Management;
use TackQuote\Quotes\Model\PricedOrder\Order;
use TackQuote\Quotes\Model\PricedOrder\OrderCheck;
use TackQuote\Quotes\Model\PricedOrder\Placing;
use TackQuote\Quotes\Model\PricedOrder\Refused;
use TackQuote\Quotes\Model\PricedOrder\Result;
use TackQuote\Quotes\Model\QuoteCheckout\QuotedCart;
use TackQuote\Quotes\Model\QuoteCheckout\QuotedLine;

/**
 * @covers \TackQuote\Quotes\Model\PricedOrder\Management
 */
class ManagementTest extends TestCase
{
    private const REFERENCE = 'tqo_0123456789abcdef01234567';
    private const NOW = 1800000000;
    private const PLACED = [
        'order_id' => '55',
        'increment_id' => '000000055',
        'total' => '25.0000',
        'currency' => 'USD',
    ];

    /** @var array|null The ledger's row. */
    private $row;

    /** @var array|null The order Magento holds for cart 9. */
    private $sales;

    /** @var string[] What was called on the ledger, in order. */
    private $calls = [];

    /** @var bool Whether the claim can still name its cart. */
    private $holds = true;

    /** @var \Throwable|null What building the cart throws. */
    private $makeFails;

    /** @var \Throwable|null What submit throws after $sales is set. */
    private $submitFails;

    /** @var int */
    private $submitted = 0;

    /** @var bool[] The two flags as submit saw them. */
    private $flags = [];

    /** @var string[] */
    private $events = [];

    /** @var string|null */
    private $unsupported;

    /** @var Placing */
    private $placing;

    /** @var QuotedCart */
    private $quotedCart;

    private function ledger(): Ledger
    {
        $ledger = $this->createMock(Ledger::class);
        $ledger->method('find')->willReturnCallback(function () {
            return $this->row;
        });
        $ledger->method('claim')->willReturnCallback(function (): bool {
            $this->calls[] = 'claim';

            return true;
        });
        $ledger->method('takeOver')->willReturnCallback(function (string $ref, string $claim, string $old): bool {
            $this->calls[] = 'takeOver ' . $old;

            return true;
        });
        $ledger->method('nameCart')->willReturnCallback(function (string $ref, string $claim, int $cart): bool {
            $this->calls[] = 'nameCart ' . $cart;

            return $this->holds;
        });
        $ledger->method('complete')->willReturnCallback(function (string $ref, array $order): void {
            $this->calls[] = 'complete ' . $order['order_id'];
        });
        $ledger->method('release')->willReturnCallback(function (): void {
            $this->calls[] = 'release';
        });
        $ledger->method('orderOfCart')->willReturnCallback(function (int $cart) {
            return $cart === 9 ? $this->sales : null;
        });

        return $ledger;
    }

    private function management(): Management
    {
        $cart = $this->getMockBuilder(Quote::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getId'])
            ->getMock();
        $cart->method('getId')->willReturn(9);
        $maker = $this->createMock(CartMaker::class);
        $maker->method('unsupported')->willReturnCallback(function () {
            return $this->unsupported;
        });
        $maker->method('make')->willReturnCallback(function () use ($cart) {
            if ($this->makeFails) {
                throw $this->makeFails;
            }

            return $cart;
        });
        $this->placing = new Placing();
        $this->quotedCart = new QuotedCart(new QuotedLine(new Json()));
        $quotes = $this->createMock(QuoteManagement::class);
        $quotes->method('submit')->willReturnCallback(function () {
            $this->submitted++;
            $this->flags = [$this->placing->isOn(), $this->quotedCart->isBuilding()];
            if ($this->submitFails) {
                throw $this->submitFails;
            }
            $this->sales = self::PLACED;

            return $this->createMock(SalesOrder::class);
        });
        $results = $this->getMockBuilder(PricedOrderResultInterfaceFactory::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['create'])
            ->getMock();
        $results->method('create')->willReturnCallback(static function (): Result {
            return new Result();
        });
        $random = $this->createMock(Random::class);
        $random->method('getUniqueHash')->willReturn('mine');
        $clock = $this->createMock(DateTime::class);
        $clock->method('gmtTimestamp')->willReturn(self::NOW);
        $events = $this->createMock(ManagerInterface::class);
        $events->method('dispatch')->willReturnCallback(function (string $name): void {
            $this->events[] = $name;
        });

        return new Management(
            $this->createMock(OrderCheck::class),
            $maker,
            $this->ledger(),
            $this->placing,
            $this->quotedCart,
            $quotes,
            $results,
            $random,
            $clock,
            $events,
            $this->createMock(LoggerInterface::class)
        );
    }

    private function place(): Result
    {
        $result = $this->management()->place(new Order(['reference' => self::REFERENCE]));
        self::assertInstanceOf(Result::class, $result);

        return $result;
    }

    public function testTheFirstRequestPlacesTheOrder(): void
    {
        $result = $this->place();

        self::assertSame('placed', $result->getStatus());
        self::assertSame(55, $result->getOrderId());
        self::assertSame('000000055', $result->getIncrementId());
        self::assertSame('25.0000', $result->getTotal());
        self::assertSame('USD', $result->getCurrency());
        // The claim comes before the cart, the cart's id before the order.
        self::assertSame(['claim', 'nameCart 9', 'complete 55'], $this->calls);
        self::assertSame(['checkout_submit_all_after'], $this->events);
    }

    public function testARepeatAnswersTheFirstOrder(): void
    {
        $this->row = self::PLACED + ['claim' => 'other', 'claimed_at' => self::NOW - 5, 'quote_id' => '9'];
        $result = $this->place();

        self::assertSame('replayed', $result->getStatus());
        self::assertSame(55, $result->getOrderId());
        self::assertSame(0, $this->submitted);
    }

    public function testADeadRequestsOrderIsFound(): void
    {
        $this->row = ['claim' => 'other', 'claimed_at' => self::NOW - 5, 'quote_id' => '9', 'order_id' => null];
        $this->sales = self::PLACED;
        $result = $this->place();

        self::assertSame('replayed', $result->getStatus());
        self::assertSame(['complete 55'], $this->calls);
        self::assertSame(0, $this->submitted);
    }

    public function testAnotherRequestIsPlacingIt(): void
    {
        $this->row = ['claim' => 'other', 'claimed_at' => self::NOW - 5, 'quote_id' => '9', 'order_id' => null];
        $result = $this->place();

        self::assertSame('refused', $result->getStatus());
        self::assertSame('busy', $result->getReason());
        self::assertSame(0, $this->submitted);
        self::assertSame([], $this->calls);
    }

    public function testADeadClaimIsTakenOver(): void
    {
        $this->row = [
            'claim' => 'other',
            'claimed_at' => self::NOW - Management::CLAIM_SECONDS,
            'quote_id' => null,
            'order_id' => null,
        ];

        self::assertSame('placed', $this->place()->getStatus());
        self::assertSame('takeOver other', $this->calls[0]);
    }

    public function testALostClaimPlacesNothing(): void
    {
        $this->holds = false;
        $result = $this->place();

        self::assertSame('busy', $result->getReason());
        self::assertSame(0, $this->submitted);
    }

    public function testARefusalGivesTheClaimBack(): void
    {
        $this->makeFails = new Refused('line_total', 2);
        $result = $this->place();

        self::assertSame('refused', $result->getStatus());
        self::assertSame('line_total', $result->getReason());
        self::assertSame(2, $result->getLine());
        self::assertSame(['claim', 'release'], $this->calls);
        self::assertSame(0, $this->submitted);
    }

    public function testMagentosOwnRefusalGivesTheClaimBack(): void
    {
        $this->submitFails = new \RuntimeException('SQLSTATE secret');
        $result = $this->place();

        self::assertSame('not_accepted', $result->getReason(), 'never the text of an exception');
        self::assertSame(['claim', 'nameCart 9', 'release'], $this->calls);
    }

    public function testAnOrderSavedBeforeAnErrorCounts(): void
    {
        $this->sales = self::PLACED;
        $this->submitFails = new \RuntimeException('an observer failed');

        self::assertSame('placed', $this->place()->getStatus());
        self::assertSame(['claim', 'nameCart 9', 'complete 55'], $this->calls);
    }

    public function testTheFlagsAreOnOnlyWhilePlacing(): void
    {
        $this->submitFails = new \RuntimeException('x');
        $this->place();

        self::assertSame([true, true], $this->flags);
        self::assertFalse($this->placing->isOn());
        self::assertFalse($this->quotedCart->isBuilding());
    }

    public function testTheCheckSaysWhatTheStoreCannotDo(): void
    {
        self::assertSame('ready', $this->management()->check()->getStatus());
        $this->unsupported = 'tax_included';
        $result = $this->management()->check();
        self::assertSame('unsupported', $result->getStatus());
        self::assertSame('tax_included', $result->getReason());
    }
}
