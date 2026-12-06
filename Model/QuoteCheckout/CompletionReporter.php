<?php
/**
 * Tells TackQuote which order an accepted-quote cart became.
 *
 * `POST /integrations/magento/quote-checkout/complete` (Model\QuoteCheckout\CheckoutApiClient)
 * with the checkout reference the cart lines carry, the order's entity id and increment id, its
 * state, its payment method and its money (grand total, total paid, goods subtotal net of the
 * order discount, line count, order currency) and its parent lines (SKU and quantity ordered),
 * which TackQuote compares with the lines the checkout link issued. TackQuote moves the quote's claim to "ordered"
 * with this order and settles the quote only when the money says it was paid in full
 * (`total_paid` covers `grand_total`; `processing` alone can be an authorization), the goods
 * match the quote's, and the method is not `tackquote_net_terms`. A report without the money
 * (module before this field set) only links; TackQuote's order pull then settles it.
 *
 * IDEMPOTENT ON THE SERVER: the same (reference, order) answers the same body however often it is
 * sent, so a retry or a second observer run is harmless; a DIFFERENT order through the same
 * reference is refused (409) and settles nothing.
 *
 * NEVER FAILS AN ORDER: the order already exists when this runs. A lost report (TackQuote
 * unreachable, a 3-second timeout) is logged with the status only; TackQuote's order pull reads
 * the same reference from the order lines' `additional_data` and links the quote then
 * (tack `linkMagentoQuoteCheckoutOrder`).
 *
 * @package TackQuote_Quotes
 */

declare(strict_types=1);

namespace TackQuote\Quotes\Model\QuoteCheckout;

use Magento\Sales\Api\Data\OrderInterface;
use Psr\Log\LoggerInterface;

class CompletionReporter
{
    /** Magento order states (Magento\Sales\Model\Order::STATE_*), the only ones reported. */
    public const STATES = [
        'new',
        'pending_payment',
        'payment_review',
        'processing',
        'complete',
        'closed',
        'canceled',
        'holded',
    ];

    /**
     * @var CheckoutApiClient
     */
    private $client;

    /**
     * @var QuotedLine
     */
    private $quotedLine;

    /**
     * @var LoggerInterface
     */
    private $logger;

    /**
     * @param CheckoutApiClient $client
     * @param QuotedLine $quotedLine
     * @param LoggerInterface $logger
     */
    public function __construct(CheckoutApiClient $client, QuotedLine $quotedLine, LoggerInterface $logger)
    {
        $this->client = $client;
        $this->quotedLine = $quotedLine;
        $this->logger = $logger;
    }

    /**
     * The checkout reference an order's lines carry: exactly one well-formed one, or null.
     *
     * @param OrderInterface $order
     * @return string|null
     */
    public function refOf(OrderInterface $order): ?string
    {
        $refs = [];
        foreach ((array) $order->getItems() as $item) {
            if (!is_object($item) || !method_exists($item, 'getAdditionalData')) {
                continue;
            }
            $marker = $this->quotedLine->fromData($this->quotedLine->decode($item->getAdditionalData()));
            if ($marker !== null) {
                $refs[$marker['ref']] = true;
            }
        }

        return count($refs) === 1 ? (string) array_key_first($refs) : null;
    }

    /**
     * The body `complete` sends for an order, or null when the order is not a quoted one.
     *
     * @param OrderInterface $order
     * @return array{quoteRef: string, orderId: string, incrementId: string, state?: string,
     *               paymentMethod?: string, grandTotal?: string, totalPaid?: string,
     *               goodsSubtotal?: string, lineCount?: int, currency?: string}|null
     */
    public function body(OrderInterface $order): ?array
    {
        $ref = $this->refOf($order);
        $orderId = (string) (int) $order->getEntityId();
        $incrementId = (string) $order->getIncrementId();
        if ($ref === null || $orderId === '0' || preg_match('/^[A-Za-z0-9_-]{1,50}$/', $incrementId) !== 1) {
            return null;
        }
        $body = ['quoteRef' => $ref, 'orderId' => $orderId, 'incrementId' => $incrementId];
        $state = (string) $order->getState();
        if (in_array($state, self::STATES, true)) {
            $body['state'] = $state;
        }
        $payment = $order->getPayment();
        $method = $payment ? (string) $payment->getMethod() : '';
        if (preg_match('/^[A-Za-z0-9_]{1,64}$/', $method) === 1) {
            $body['paymentMethod'] = $method;
        }

        return $body + $this->money($order);
    }

    /**
     * The order's money in ORDER currency (never the `base_*` fields), or nothing when any
     * part is missing: TackQuote then settles from its order pull instead. The goods are
     * `subtotal` (ex tax) plus `discount_amount`, which Magento stores negative.
     *
     * @param OrderInterface $order
     * @return array{lines?: list<array{sku: string, qty: float}>, grandTotal?: string,
     *               totalPaid?: string, goodsSubtotal?: string, lineCount?: int, currency?: string}
     */
    public function money(OrderInterface $order): array
    {
        $grand = $order->getGrandTotal();
        $subtotal = $order->getSubtotal();
        $currency = strtoupper((string) $order->getOrderCurrencyCode());
        if ($grand === null || $subtotal === null || preg_match('/^[A-Z]{3}$/', $currency) !== 1) {
            return [];
        }
        $paid = (float) ($order->getTotalPaid() ?? 0);
        $goods = (float) $subtotal - abs((float) ($order->getDiscountAmount() ?? 0));
        $lines = count((array) $order->getItems());
        if ((float) $grand < 0 || $paid < 0 || $lines < 1) {
            return [];
        }

        $orderLines = [];
        foreach ((array) $order->getItems() as $item) {
            // Parent lines only: a configurable's child repeats its parent's SKU and quantity.
            if (!is_object($item) || !method_exists($item, 'getSku')
                || (method_exists($item, 'getParentItemId') && $item->getParentItemId())) {
                continue;
            }
            $sku = trim((string) $item->getSku());
            if ($sku === '') {
                continue;
            }
            if (strlen($sku) > 64) {
                return [];
            }
            $orderLines[] = ['sku' => $sku, 'qty' => (float) $item->getQtyOrdered()];
        }

        return [
            'lines' => array_slice($orderLines, 0, 1000),
            'grandTotal' => number_format((float) $grand, 4, '.', ''),
            'totalPaid' => number_format($paid, 4, '.', ''),
            'goodsSubtotal' => number_format($goods, 4, '.', ''),
            'lineCount' => min($lines, 10000),
            'currency' => $currency,
        ];
    }

    /**
     * Report the order. Never throws.
     *
     * @param OrderInterface $order
     * @return bool Whether TackQuote recorded it.
     */
    public function report(OrderInterface $order): bool
    {
        try {
            $body = $this->body($order);
            if ($body === null) {
                return false;
            }
            $storeId = $order->getStoreId() !== null ? (int) $order->getStoreId() : null;
            $answer = $this->client->complete($body, $storeId);
            if (!$answer['ok']) {
                $this->logger->warning(sprintf(
                    'TackQuote was not told which order an accepted quote became (HTTP %d); '
                    . 'the order pull will link it.',
                    (int) $answer['status']
                ));

                return false;
            }

            return true;
        } catch (\Throwable $e) {
            $this->logger->warning(sprintf('TackQuote quote checkout report failed (%s).', get_class($e)));

            return false;
        }
    }
}
