<?php
/**
 * The cart page names every order limit the cart breaks, and the checkout does not open.
 *
 * A cart can be over a limit without a refusal: a guest's lines join the customer's cart at
 * sign-in (Quote::merge(), which must not fail), or the seller sets a rule afterwards.
 *
 * HOW. The message becomes an error OF THE QUOTE, before the action runs. Magento does the rest
 * (read in 2.4.8): the cart page prints the quote's messages (Block\Cart\ValidationMessages) and
 * drops its checkout buttons (cart/methods.phtml, `hasError()`); the checkout page and the
 * multishipping checkout send a cart with an error back to the cart page
 * (Checkout\Controller\Index\Index::execute(), Multishipping\Controller\Checkout::dispatch()).
 * Nothing is saved: the error lives for this request.
 *
 * An accepted quote's cart is exempt while it is intact, as at order submit.
 *
 * @package TackQuote_Quotes
 */

declare(strict_types=1);

namespace TackQuote\Quotes\Observer;

use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use TackQuote\Quotes\Model\Enforce\OrderLimitChecker;
use TackQuote\Quotes\Model\QuoteCheckout\QuotedCart;

class OrderLimitCartNotice implements ObserverInterface
{
    /**
     * @var OrderLimitChecker
     */
    private $checker;

    /**
     * @var QuotedCart
     */
    private $quotedCart;

    /**
     * @var CheckoutSession
     */
    private $checkoutSession;

    /**
     * @param OrderLimitChecker $checker
     * @param QuotedCart $quotedCart
     * @param CheckoutSession $checkoutSession Injected as a Proxy (etc/frontend/di.xml).
     */
    public function __construct(
        OrderLimitChecker $checker,
        QuotedCart $quotedCart,
        CheckoutSession $checkoutSession
    ) {
        $this->checker = $checker;
        $this->quotedCart = $quotedCart;
        $this->checkoutSession = $checkoutSession;
    }

    /**
     * Put the broken limits on the quote.
     *
     * @param Observer $observer
     * @return void
     * @SuppressWarnings(PHPMD.UnusedFormalParameter)
     */
    public function execute(Observer $observer): void
    {
        try {
            $quote = $this->checkoutSession->getQuote();
        } catch (\Exception $e) {
            return;
        }
        if ($this->quotedCart->isIntact($quote)) {
            return;
        }

        foreach ($this->checker->cartProblems($quote) as $index => $message) {
            // The type is also the message's key on the quote: one per message, or only the first shows.
            $quote->addErrorInfo('tackquote_order_limit_' . $index, 'tackquote', null, $message);
        }
    }
}
