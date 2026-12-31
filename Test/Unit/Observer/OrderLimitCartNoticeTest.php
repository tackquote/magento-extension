<?php
/**
 * The limits a cart breaks become errors of the quote, which Magento prints on the cart page and
 * stops the checkout for.
 *
 * @package TackQuote_Quotes
 */

declare(strict_types=1);

namespace TackQuote\Quotes\Test\Unit\Observer;

use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Framework\Event\Observer;
use Magento\Quote\Model\Quote;
use PHPUnit\Framework\TestCase;
use TackQuote\Quotes\Model\Enforce\OrderLimitChecker;
use TackQuote\Quotes\Model\QuoteCheckout\QuotedCart;
use TackQuote\Quotes\Observer\OrderLimitCartNotice;

/**
 * @covers \TackQuote\Quotes\Observer\OrderLimitCartNotice
 */
class OrderLimitCartNoticeTest extends TestCase
{
    /**
     * @param string[] $problems
     * @return array[] addErrorInfo() calls
     */
    private function errors(array $problems, bool $acceptedQuote = false): array
    {
        $calls = [];
        $quote = $this->createMock(Quote::class);
        $quote->method('addErrorInfo')->willReturnCallback(static function (...$args) use (&$calls, $quote) {
            $calls[] = $args;

            return $quote;
        });
        $session = $this->getMockBuilder(CheckoutSession::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getQuote'])
            ->getMock();
        $session->method('getQuote')->willReturn($quote);
        $checker = $this->createMock(OrderLimitChecker::class);
        $checker->method('cartProblems')->with($quote)->willReturn($problems);
        $quotedCart = $this->createMock(QuotedCart::class);
        $quotedCart->method('isIntact')->willReturn($acceptedQuote);

        (new OrderLimitCartNotice($checker, $quotedCart, $session))->execute(new Observer());

        return $calls;
    }

    public function testEveryBrokenLimitIsAnErrorOfItsOwn(): void
    {
        $calls = $this->errors(['Tee: too many.', 'Mug: too few.']);

        self::assertSame(['Tee: too many.', 'Mug: too few.'], array_column($calls, 3));
        self::assertCount(2, array_unique(array_column($calls, 0)), 'Quote::addMessage() keeps one per type');
    }

    public function testACartWithinItsLimitsIsLeftAlone(): void
    {
        self::assertSame([], $this->errors([]));
    }

    public function testAnIntactAcceptedQuoteIsExempt(): void
    {
        self::assertSame([], $this->errors(['Tee: too many.'], true));
    }

    public function testACartThatCannotBeLoadedIsLeftToMagento(): void
    {
        $session = $this->getMockBuilder(CheckoutSession::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getQuote'])
            ->getMock();
        $session->method('getQuote')->willThrowException(new \RuntimeException('no cart'));
        $checker = $this->createMock(OrderLimitChecker::class);
        $checker->expects(self::never())->method('cartProblems');

        (new OrderLimitCartNotice($checker, $this->createMock(QuotedCart::class), $session))
            ->execute(new Observer());
    }
}
