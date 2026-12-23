<?php
/**
 * The order an accepted-quote cart became is reported once per order, the same way every time,
 * and never breaks the order.
 *
 * Mutation proof:
 *   R1 report an order whose lines name two references   -> testTwoReferencesAreNotReported
 *   R2 let a failed report throw                          -> testAFailedReportNeverThrows
 *
 * @package TackQuote_Quotes
 */

declare(strict_types=1);

namespace TackQuote\Quotes\Test\Unit\Model\QuoteCheckout;

use Magento\Framework\Serialize\Serializer\Json;
use Magento\Sales\Api\Data\OrderPaymentInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Item as OrderItem;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use TackQuote\Quotes\Model\QuoteCheckout\CheckoutApiClient;
use TackQuote\Quotes\Model\QuoteCheckout\CompletionReporter;
use TackQuote\Quotes\Model\QuoteCheckout\QuotedLine;

/**
 * @covers \TackQuote\Quotes\Model\QuoteCheckout\CompletionReporter
 */
class CompletionReporterTest extends TestCase
{
    private const REF = 'tqco_AAAAAAAAAAAAAAAAAAAAAA';

    /** @var array<int, array> */
    private $sent = [];

    private function marker(string $ref = self::REF): string
    {
        return (string) json_encode([
            QuotedLine::REF => $ref,
            QuotedLine::NUMBER => 'TK-2026-000123',
            QuotedLine::PRICE => 10.0,
            QuotedLine::QTY => 3,
            QuotedLine::LINES => 1,
            QuotedLine::CURRENCY => 'USD',
        ]);
    }

    /**
     * @param string[] $additional Each line's additional_data.
     */
    private function order(array $additional, string $method = 'checkmo', string $state = 'processing'): Order
    {
        $items = [];
        foreach ($additional as $data) {
            $item = $this->createMock(OrderItem::class);
            $item->method('getAdditionalData')->willReturn($data);
            $items[] = $item;
        }
        $payment = $this->createMock(OrderPaymentInterface::class);
        $payment->method('getMethod')->willReturn($method);
        $order = $this->createMock(Order::class);
        $order->method('getItems')->willReturn($items);
        $order->method('getEntityId')->willReturn(901);
        $order->method('getIncrementId')->willReturn('000000901');
        $order->method('getState')->willReturn($state);
        $order->method('getPayment')->willReturn($payment);
        $order->method('getStoreId')->willReturn(1);

        return $order;
    }

    private function reporter(array $answer = ['ok' => true, 'status' => 200]): CompletionReporter
    {
        $client = $this->createMock(CheckoutApiClient::class);
        $client->method('complete')->willReturnCallback(function (array $body, $storeId) use ($answer) {
            $this->sent[] = [$body, $storeId];
            if (isset($answer['throw'])) {
                throw new \RuntimeException('network');
            }

            return $answer;
        });

        return new CompletionReporter($client, new QuotedLine(new Json()), $this->createMock(LoggerInterface::class));
    }

    public function testTheReportNamesTheReferenceTheOrderAndItsState(): void
    {
        self::assertTrue($this->reporter()->report($this->order([$this->marker(), $this->marker()])));
        self::assertSame(
            [[
                'quoteRef' => self::REF,
                'orderId' => '901',
                'incrementId' => '000000901',
                'state' => 'processing',
                'paymentMethod' => 'checkmo',
            ], 1],
            $this->sent[0]
        );
    }

    public function testTheReportCarriesTheOrderMoneyInOrderCurrency(): void
    {
        $order = $this->order([$this->marker(), $this->marker()]);
        $order->method('getGrandTotal')->willReturn(1917.6);
        $order->method('getTotalPaid')->willReturn(1917.6);
        $order->method('getSubtotal')->willReturn(2022.0);
        $order->method('getDiscountAmount')->willReturn(-404.4);
        $order->method('getOrderCurrencyCode')->willReturn('usd');
        self::assertTrue($this->reporter()->report($order));
        $body = $this->sent[0][0];
        self::assertSame('1917.6000', $body['grandTotal']);
        self::assertSame('1917.6000', $body['totalPaid']);
        self::assertSame('1617.6000', $body['goodsSubtotal']);
        self::assertSame(2, $body['lineCount']);
        self::assertSame('USD', $body['currency']);
        // The mocked items carry no SKU: they are not order lines, so none are listed.
        self::assertSame([], $body['lines']);
    }

    public function testTheReportListsTheParentLinesSkuAndQuantity(): void
    {
        $parent = $this->createMock(OrderItem::class);
        $parent->method('getAdditionalData')->willReturn($this->marker());
        $parent->method('getSku')->willReturn('WS12-M');
        $parent->method('getQtyOrdered')->willReturn(2.0);
        $parent->method('getParentItemId')->willReturn(null);
        $child = $this->createMock(OrderItem::class);
        $child->method('getAdditionalData')->willReturn(null);
        $child->method('getSku')->willReturn('WS12-M');
        $child->method('getQtyOrdered')->willReturn(2.0);
        $child->method('getParentItemId')->willReturn(5);
        $payment = $this->createMock(OrderPaymentInterface::class);
        $payment->method('getMethod')->willReturn('checkmo');
        $order = $this->createMock(Order::class);
        $order->method('getItems')->willReturn([$parent, $child]);
        $order->method('getEntityId')->willReturn(901);
        $order->method('getIncrementId')->willReturn('000000901');
        $order->method('getState')->willReturn('processing');
        $order->method('getPayment')->willReturn($payment);
        $order->method('getGrandTotal')->willReturn(50.0);
        $order->method('getTotalPaid')->willReturn(50.0);
        $order->method('getSubtotal')->willReturn(44.0);
        $order->method('getOrderCurrencyCode')->willReturn('USD');
        self::assertTrue($this->reporter()->report($order));
        self::assertSame([['sku' => 'WS12-M', 'qty' => 2.0]], $this->sent[0][0]['lines']);
    }

    public function testNoCurrencyMeansNoMoneyFields(): void
    {
        $order = $this->order([$this->marker()]);
        $order->method('getGrandTotal')->willReturn(100.0);
        $order->method('getSubtotal')->willReturn(100.0);
        $order->method('getOrderCurrencyCode')->willReturn(null);
        self::assertTrue($this->reporter()->report($order));
        self::assertArrayNotHasKey('grandTotal', $this->sent[0][0]);
        self::assertArrayNotHasKey('currency', $this->sent[0][0]);
    }

    public function testTheSameOrderIsReportedTheSameWayEveryTime(): void
    {
        // The server is idempotent on (reference, order): a repeat is harmless only if the
        // repeat is the same report.
        $reporter = $this->reporter();
        $order = $this->order([$this->marker()], 'tackquote_net_terms');
        $reporter->report($order);
        $reporter->report($order);

        self::assertCount(2, $this->sent);
        self::assertSame($this->sent[0], $this->sent[1]);
        self::assertSame('tackquote_net_terms', $this->sent[0][0]['paymentMethod']);
    }

    public function testAnOrdinaryOrderIsNotReported(): void
    {
        self::assertFalse($this->reporter()->report($this->order([null, '{"other":1}'])));
        self::assertSame([], $this->sent);
    }

    public function testTwoReferencesAreNotReported(): void
    {
        $order = $this->order([$this->marker(), $this->marker('tqco_BBBBBBBBBBBBBBBBBBBBBB')]);

        self::assertFalse($this->reporter()->report($order));
        self::assertSame([], $this->sent);
    }

    public function testAnUnknownStateIsLeftOut(): void
    {
        $this->reporter()->report($this->order([$this->marker()], 'checkmo', 'paid'));

        self::assertArrayNotHasKey('state', $this->sent[0][0]);
    }

    public function testAFailedReportNeverThrows(): void
    {
        self::assertFalse($this->reporter(['ok' => false, 'status' => 503])->report($this->order([$this->marker()])));
        self::assertFalse($this->reporter(['throw' => true])->report($this->order([$this->marker()])));
    }
}
