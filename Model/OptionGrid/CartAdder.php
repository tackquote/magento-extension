<?php
/**
 * Puts the grid's lines in the cart, each through Magento's own add to cart.
 *
 * Magento\Checkout\Model\Cart::addProduct() is what the product page's form uses, so every rule
 * on it (stock, limits, this module's own cart guards, other modules' observers) applies to
 * each line.
 *
 * WHY A REFUSAL STARTS OVER. Magento\Quote\Model\Quote::addProduct() deletes the line it could
 * not raise, also one that was in the cart before, and expects the caller not to save. Saving the
 * good lines after that would take the shopper's older units out. So the cart in memory is
 * read again and only the lines that were accepted are added again, the way Magento's own
 * Magento\Quote\Model\Cart\AddProductsToCart does.
 *
 * @package TackQuote_Quotes
 */

declare(strict_types=1);

namespace TackQuote\Quotes\Model\OptionGrid;

use Magento\Catalog\Model\Product;
use Magento\Checkout\Model\Cart;
use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Framework\Exception\LocalizedException;
use TackQuote\Quotes\Model\Enforce\OrderLimitChecker;

class CartAdder
{
    /**
     * @var Cart
     */
    private $cart;

    /**
     * @var CheckoutSession
     */
    private $checkoutSession;

    /**
     * @var VariantReader
     */
    private $reader;

    /**
     * @var CartUnits
     */
    private $cartUnits;

    /**
     * @var GridService
     */
    private $service;

    /**
     * @var OrderLimitChecker
     */
    private $orderLimits;

    /**
     * @param Cart $cart
     * @param CheckoutSession $checkoutSession
     * @param VariantReader $reader
     * @param CartUnits $cartUnits
     * @param GridService $service
     * @param OrderLimitChecker $orderLimits
     */
    public function __construct(
        Cart $cart,
        CheckoutSession $checkoutSession,
        VariantReader $reader,
        CartUnits $cartUnits,
        GridService $service,
        OrderLimitChecker $orderLimits
    ) {
        $this->cart = $cart;
        $this->checkoutSession = $checkoutSession;
        $this->reader = $reader;
        $this->cartUnits = $cartUnits;
        $this->service = $service;
        $this->orderLimits = $orderLimits;
    }

    /**
     * Add the lines; what Magento refuses is named with its reason.
     *
     * @param Product $product
     * @param array<int,int> $lines Child id => units.
     * @return array{added: string[], refused: string[], reasons: array, warnings: array, cart: array}|null
     */
    public function add(Product $product, array $lines): ?array
    {
        $options = $this->reader->read($product);
        if ($options === null) {
            return null;
        }
        $reasons = [];
        foreach (array_keys(array_diff_key($lines, $options['choices'])) as $id) {
            $reasons[$id] = (string) __('This option is no longer available.');
        }

        $left = array_diff_key($lines, $reasons);
        while ($left !== []) {
            $refused = $this->tryAll($product, $left, $options['choices']);
            if ($refused === []) {
                $this->cart->save();
                break;
            }
            // A new collection, not clear() on this one: a cart that was never saved has no id,
            // and its cleared collection would load without one, every shopper's lines included
            // (Magento\Quote\Model\ResourceModel\Quote\Item\Collection::setQuote()).
            $this->cart->getQuote()->getItemsCollection(false);
            $reasons += $refused;
            $left = array_diff_key($left, $refused);
        }

        $units = $this->cartUnits->of($this->cart->getQuote(), $product, array_keys($options['products']));

        return [
            'added' => array_map('strval', array_keys($left)),
            'refused' => array_map('strval', array_keys($reasons)),
            // An object in JSON also when empty or numbered from 0.
            'reasons' => (object) array_map(static function (string $reason): string {
                return trim(str_replace("\n", ' ', $reason));
            }, $reasons),
            'warnings' => [],
            'cart' => $this->service->cartAnswer($units['priced']),
        ];
    }

    /**
     * Add every line to the cart in memory.
     *
     * @param Product $product
     * @param array<int,int> $lines
     * @param array<int,array> $choices
     * @return array<int, string> Refused child id => reason.
     */
    private function tryAll(Product $product, array $lines, array $choices): array
    {
        $refused = [];
        foreach ($lines as $id => $quantity) {
            try {
                $this->orderLimits->unnamed(function () use ($product, $choices, $id, $quantity): void {
                    // A copy: the chosen option is kept on the product object itself.
                    $this->cart->addProduct(clone $product, [
                        'product' => (int) $product->getId(),
                        'super_attribute' => $choices[$id],
                        'qty' => $quantity,
                    ]);
                });
            } catch (LocalizedException $e) {
                $refused[$id] = $e->getMessage();
            }
        }
        if ($refused !== []) {
            // Cart::addProduct() left these for its own controller; no page may act on them later.
            $this->checkoutSession->getRedirectUrl(true);
            $this->checkoutSession->getUseNotice(true);
        }

        return $refused;
    }
}
