<?php
/**
 * The emails of an order placed for an accepted quote do not ask the buyer for a check, and every
 * other order's emails are left alone.
 *
 * @package TackQuote_Quotes
 */

declare(strict_types=1);

namespace TackQuote\Quotes\Test\Unit\Observer;

use Magento\Framework\DataObject;
use Magento\Framework\Escaper;
use Magento\Framework\Event;
use Magento\Framework\Event\Observer;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Payment;
use PHPUnit\Framework\TestCase;
use TackQuote\Quotes\Model\PricedOrder\Ledger;
use TackQuote\Quotes\Observer\AgreedOrderEmailPayment;

/**
 * @covers \TackQuote\Quotes\Observer\AgreedOrderEmailPayment
 */
class AgreedOrderEmailPaymentTest extends TestCase
{
    private const CORE = '<dl>Check / Money order, send check to</dl>';

    private const OURS = '<dl class="payment-method"><dt class="title">As agreed on the quote</dt></dl>';

    /**
     * What the email says about the payment.
     *
     * @param string $method
     * @param string|null $shipping null for a virtual order.
     * @param int[] $placedCarts
     * @return string
     */
    private function html(string $method, ?string $shipping, array $placedCarts = []): string
    {
        $payment = $this->createMock(Payment::class);
        $payment->method('getMethod')->willReturn($method);
        $order = $this->getMockBuilder(Order::class)->disableOriginalConstructor()
            ->onlyMethods(['getPayment', 'getIsVirtual', 'getShippingMethod', 'getQuoteId'])->getMock();
        $order->method('getPayment')->willReturn($payment);
        $order->method('getIsVirtual')->willReturn($shipping === null ? 1 : 0);
        $order->method('getShippingMethod')->willReturn($shipping);
        $order->method('getQuoteId')->willReturn('9');
        $ledger = $this->createMock(Ledger::class);
        $ledger->method('hasCart')->willReturnCallback(static function (int $id) use ($placedCarts): bool {
            return in_array($id, $placedCarts, true);
        });
        $vars = new DataObject(['order' => $order, 'payment_html' => self::CORE, 'store' => 'kept']);

        (new AgreedOrderEmailPayment($ledger, new Escaper()))->execute(
            new Observer(['event' => new Event(['transport' => $vars->getData(), 'transportObject' => $vars])])
        );
        self::assertSame('kept', $vars->getData('store'));

        return $vars->getData('payment_html');
    }

    public function testAnAgreedOrderIsPaidAsAgreed(): void
    {
        self::assertSame(self::OURS, $this->html('checkmo', 'tackquote_agreed'));
    }

    public function testAVirtualAgreedOrderIsKnownByItsCart(): void
    {
        self::assertSame(self::OURS, $this->html('checkmo', null, [9]));
        self::assertSame(self::CORE, $this->html('checkmo', null, [8]));
    }

    public function testEveryOtherOrderKeepsItsOwnWords(): void
    {
        self::assertSame(self::CORE, $this->html('checkmo', 'flatrate_flatrate', [9]));
        self::assertSame(self::CORE, $this->html('banktransfer', 'tackquote_agreed'));
        self::assertSame(self::CORE, $this->html('free', 'tackquote_agreed'));
    }

    public function testAnEmailWithoutAnOrderIsLeftAlone(): void
    {
        $vars = new DataObject(['payment_html' => self::CORE]);
        $observer = new AgreedOrderEmailPayment($this->createMock(Ledger::class), new Escaper());
        $observer->execute(new Observer(['event' => new Event(['transportObject' => $vars])]));
        $observer->execute(new Observer(['event' => new Event(['transport' => []])]));

        self::assertSame(self::CORE, $vars->getData('payment_html'));
    }

    public function testItHearsEveryEmailThatNamesThePayment(): void
    {
        $events = simplexml_load_file(__DIR__ . '/../../../etc/events.xml');
        foreach (['order', 'invoice', 'shipment', 'creditmemo'] as $email) {
            $found = $events->xpath(
                '/config/event[@name="email_' . $email . '_set_template_vars_before"]/observer[@instance="'
                . AgreedOrderEmailPayment::class . '"]'
            );
            self::assertCount(1, $found ?: [], $email);
        }
    }
}
