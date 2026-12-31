<?php
/**
 * At order submit, ask TackQuote again and charge exactly what it answers now.
 *
 * A `before` plugin on Magento\Quote\Model\QuoteManagement::submit() (QuoteManagement.php:556),
 * the interception point every order placement reaches (Luma checkout's `payment-information`,
 * GraphQL placeOrder, REST, PayPal Express review), declared beside the quote-only submit guard
 * and ordered after it (sortOrder 20 > 10): a cart quote-only mode refuses is never priced.
 *
 * submit() does not collect totals itself; it converts the quote's lines and address totals
 * into the order as they stand (submitQuote(), resolveItems() at :657). So after the fresh
 * answer is applied (Model\Enforce\CustomPriceApplier::apply($quote, true), which bypasses every
 * cache), the totals are collected again whenever any line's price changed, BEFORE conversion.
 * While TackQuote answers, a cached price can therefore never reach an order.
 *
 * FAILURE — TackQuote unreachable, an unusable answer, a currency that cannot be confirmed. The
 * last good answer for the same buyer, currency and quantities stands for five minutes
 * (PriceResolver::KEPT_TTL). Without one, every line this module priced goes back to Magento's
 * own price, and:
 *   - a buyer who had been shown an account price is not charged the store's price unseen. The
 *     order stops once, the cart is saved at the store's prices, and the notice asks the buyer to
 *     review it. The next attempt goes through;
 *   - a buyer who saw the store's prices all along is not stopped.
 * Observer\AccountPriceOrderComment records on the order that the store's prices were charged.
 *
 * An unexpected exception is NOT swallowed here: it aborts the order, because placing it would
 * mean charging prices whose source is unknown.
 *
 * @package TackQuote_Quotes
 */

declare(strict_types=1);

namespace TackQuote\Quotes\Plugin\Quote;

use Magento\Framework\Exception\LocalizedException;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\QuoteManagement;
use TackQuote\Quotes\Model\Enforce\CustomPriceApplier;

class AccountPriceSubmitPlugin
{
    /**
     * @var CustomPriceApplier
     */
    private $applier;

    /**
     * @var CartRepositoryInterface
     */
    private $cartRepository;

    /**
     * @param CustomPriceApplier $applier
     * @param CartRepositoryInterface $cartRepository
     */
    public function __construct(CustomPriceApplier $applier, CartRepositoryInterface $cartRepository)
    {
        $this->applier = $applier;
        $this->cartRepository = $cartRepository;
    }

    /**
     * Signature mirrors QuoteManagement::submit(QuoteEntity $quote, $orderData = []).
     *
     * @param QuoteManagement $subject
     * @param Quote $quote
     * @param array $orderData
     * @return void
     * @throws LocalizedException When the buyer must see the prices first.
     * @SuppressWarnings(PHPMD.UnusedFormalParameter)
     */
    public function beforeSubmit(QuoteManagement $subject, Quote $quote, $orderData = []): void
    {
        $changed = $this->applier->apply($quote, true);
        $stop = $quote->getData(CustomPriceApplier::UNCONFIRMED) === true;
        if ($stop) {
            $this->applier->acknowledge($quote);
        }
        if ($changed) {
            $quote->setTotalsCollectedFlag(false);
            $quote->collectTotals();
        }
        if ($stop) {
            $this->cartRepository->save($quote);
            throw new LocalizedException(__(
                'We could not confirm your account prices, so the order was not placed. Please review your cart.'
            ));
        }
    }
}
