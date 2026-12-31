<?php
/**
 * Refuses a cart-page "Update Shopping Cart" that would break a TackQuote order limit.
 *
 * A `before` plugin on Magento\Checkout\Model\Cart::updateItems() (module-checkout
 * Model/Cart.php:517), frontend only, beside the quote-only guard
 * (Plugin\Checkout\QuoteOnlyExistingCartGuard) and ordered after it. The cart page shows
 * the refusal as its error message.
 *
 * @package TackQuote_Quotes
 */

declare(strict_types=1);

namespace TackQuote\Quotes\Plugin\Checkout;

use Magento\Checkout\Model\Cart;
use Magento\Framework\Exception\LocalizedException;
use Magento\Quote\Model\Quote;
use TackQuote\Quotes\Model\Enforce\CartFormQuantities;
use TackQuote\Quotes\Model\Enforce\OrderLimitChecker;

class OrderLimitUpdateItemsGuard
{
    /**
     * @var OrderLimitChecker
     */
    private $checker;

    /**
     * @var CartFormQuantities
     */
    private $form;

    /**
     * @param OrderLimitChecker $checker
     * @param CartFormQuantities $form
     */
    public function __construct(OrderLimitChecker $checker, CartFormQuantities $form)
    {
        $this->checker = $checker;
        $this->form = $form;
    }

    /**
     * Check order limits before cart quantities are updated.
     *
     * @param Cart $subject
     * @param mixed $data
     * @return void
     * @throws LocalizedException
     */
    public function beforeUpdateItems(Cart $subject, $data): void
    {
        if (!is_array($data)) {
            return;
        }
        $quote = $subject->getQuote();
        if (!$quote instanceof Quote) {
            return;
        }

        $this->checker->assertItemQuantities($quote, $this->form->read($quote, $data));
    }
}
