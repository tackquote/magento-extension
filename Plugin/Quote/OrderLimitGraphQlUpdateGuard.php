<?php
/**
 * Refuses a GraphQL `updateCartItems` that would break a TackQuote order limit.
 *
 * The mutation sets the quantity on the cart line itself, past Cart::updateItems() and
 * CartItemRepositoryInterface::save(). Every item it names is checked together, as the cart page's
 * form is, and the resolver turns the refusal into the mutation's own error
 * (Magento\QuoteGraphQl\Model\Resolver\UpdateCartItems::resolve(), read in 2.4.8).
 *
 * Magento_QuoteGraphQl is optional, so nothing here names its classes: the subject is untyped and
 * etc/graphql/di.xml holds the class name as text, which is never loaded when it is absent.
 *
 * @package TackQuote_Quotes
 */

declare(strict_types=1);

namespace TackQuote\Quotes\Plugin\Quote;

use Magento\Framework\Exception\LocalizedException;
use Magento\Quote\Model\Quote;
use TackQuote\Quotes\Model\Enforce\CartFormQuantities;
use TackQuote\Quotes\Model\Enforce\OrderLimitChecker;

class OrderLimitGraphQlUpdateGuard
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
     * Check order limits before the mutation changes the cart.
     *
     * @param object $subject
     * @param Quote $cart
     * @param array $items [['cart_item_id' => id, 'quantity' => n], ...]
     * @return void
     * @throws LocalizedException
     * @SuppressWarnings(PHPMD.UnusedFormalParameter)
     */
    public function beforeProcessCartItems($subject, Quote $cart, array $items): void
    {
        $data = [];
        foreach ($items as $item) {
            if (is_array($item) && !empty($item['cart_item_id'])) {
                $data[(int) $item['cart_item_id']] = ['qty' => $item['quantity'] ?? null];
            }
        }

        $this->checker->assertItemQuantities($cart, $this->form->read($cart, $data));
    }
}
