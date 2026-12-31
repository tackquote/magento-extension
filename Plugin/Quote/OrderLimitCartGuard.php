<?php
/**
 * Refuses adding a product when the cart's total for its SKU would break the TackQuote order
 * limit the product page states.
 *
 * A `before` plugin on Magento\Quote\Model\Quote::addProduct() (Quote.php:1640), the method every
 * add path funnels into on the storefront (product page, wishlist, reorder through
 * Checkout\Model\Cart) and over the Web API (CartItemPersister for a new line, GraphQL
 * AddProductsToCart): the same interception point and the same area declarations as the
 * quote-only guard (Plugin\Quote\QuoteOnlyCartGuard), ordered after it (sortOrder 20 > 10).
 * A refusal is a LocalizedException, which the storefront and the APIs show as the message.
 *
 * The quantity added is read the way addProduct() reads it (Quote.php:1645-1650): no request is
 * 1, a number is the quantity, a DataObject carries `qty`. A missing or non-positive `qty` is
 * left to Magento (which applies the product's own minimum) and counts as 1 here.
 *
 * WHICH SKU. The one the cart line will carry: a simple, virtual or downloadable product's own; for
 * a configurable the chosen option's, found from `super_attribute` the way the product type finds it
 * (Magento\ConfigurableProduct\Model\Product\Type\Configurable::_prepareProduct(), read in 2.4.8).
 * Without a complete choice Magento refuses the add itself. A bundle or a grouped product puts
 * several SKUs in the cart and is checked on the cart page and at order submit.
 *
 * EDITING a line's options adds the new choice and then drops the old line (Quote::updateItem()),
 * so the old line's units are not counted beside the new ones.
 *
 * An accepted TackQuote quote being put into the cart is not checked (QuotedCart::isBuilding(),
 * set by Model\QuoteCheckout\CartBuilder): the seller accepted those quantities on the quote.
 *
 * @package TackQuote_Quotes
 */

declare(strict_types=1);

namespace TackQuote\Quotes\Plugin\Quote;

use Magento\Catalog\Model\Product;
use Magento\ConfigurableProduct\Model\Product\Type\Configurable;
use Magento\Framework\DataObject;
use Magento\Framework\Exception\LocalizedException;
use Magento\Quote\Model\Quote;
use TackQuote\Quotes\Model\Enforce\CustomPriceApplier;
use TackQuote\Quotes\Model\Enforce\ChosenOption;
use TackQuote\Quotes\Model\Enforce\OrderLimitChecker;
use TackQuote\Quotes\Model\QuoteCheckout\QuotedCart;

class OrderLimitCartGuard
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
     * @var ChosenOption
     */
    private $chosenOption;

    /**
     * The line being edited, while Quote::updateItem() runs.
     *
     * @var int|null
     */
    private $replaces;

    /**
     * @param OrderLimitChecker $checker
     * @param QuotedCart $quotedCart
     * @param ChosenOption $chosenOption
     */
    public function __construct(OrderLimitChecker $checker, QuotedCart $quotedCart, ChosenOption $chosenOption)
    {
        $this->checker = $checker;
        $this->quotedCart = $quotedCart;
        $this->chosenOption = $chosenOption;
    }

    /**
     * Signature mirrors Quote::addProduct(Product $product, $request = null, $processMode = ...).
     *
     * @param Quote $subject
     * @param Product $product
     * @param mixed $request
     * @param string|null $processMode
     * @return void
     * @throws LocalizedException
     * @SuppressWarnings(PHPMD.UnusedFormalParameter)
     */
    public function beforeAddProduct(
        Quote $subject,
        Product $product,
        $request = null,
        $processMode = null
    ): void {
        if ($this->quotedCart->isBuilding()) {
            return;
        }
        $sku = $this->skuOf($product, $request);
        if ($sku === null) {
            return;
        }

        $this->checker->assertAdd(
            $subject,
            $sku,
            $this->requestedQty($request),
            (string) $product->getName(),
            $this->replaces,
            function () use ($product, $request): string {
                return $request instanceof DataObject
                    ? $this->chosenOption->label($product, $request->getData('super_attribute'))
                    : '';
            }
        );
    }

    /**
     * Signature mirrors Quote::updateItem($itemId, $buyRequest, $params = null).
     *
     * `around`, so the line is forgotten also when the update is refused.
     *
     * @param Quote $subject
     * @param callable $proceed
     * @param mixed $itemId
     * @param mixed $buyRequest
     * @param mixed $params
     * @return mixed
     * @SuppressWarnings(PHPMD.UnusedFormalParameter)
     */
    public function aroundUpdateItem(Quote $subject, callable $proceed, $itemId, $buyRequest, $params = null)
    {
        $this->replaces = (int) $itemId;
        try {
            return $proceed($itemId, $buyRequest, $params);
        } finally {
            $this->replaces = null;
        }
    }

    /**
     * The SKU the new cart line will carry, or null when it cannot be told here.
     *
     * @param Product $product
     * @param mixed $request
     * @return string|null
     */
    private function skuOf(Product $product, $request): ?string
    {
        if (in_array((string) $product->getTypeId(), CustomPriceApplier::PRICED_TYPES, true)) {
            return (string) $product->getSku();
        }
        $choice = $request instanceof DataObject ? $request->getData('super_attribute') : null;
        $type = $product->getTypeId() === Configurable::TYPE_CODE ? $product->getTypeInstance() : null;
        if (!$type instanceof Configurable || !is_array($choice)) {
            return null;
        }

        try {
            foreach ($type->getConfigurableAttributes($product) as $attribute) {
                if (empty($choice[$attribute->getData('attribute_id')])) {
                    return null;
                }
            }
            $option = $type->getProductByAttributes($choice, $product);
        } catch (\Exception $e) {
            return null; // The add itself meets the same trouble and says so.
        }

        return $option ? (string) $option->getSku() : null;
    }

    /**
     * The quantity an addProduct() request asks for.
     *
     * @param mixed $request
     * @return float
     */
    public function requestedQty($request): float
    {
        if ($request === null) {
            return 1.0;
        }
        if (is_numeric($request)) {
            $qty = (float) $request;
        } elseif ($request instanceof DataObject) {
            $qty = is_numeric($request->getData('qty')) ? (float) $request->getData('qty') : 1.0;
        } else {
            return 1.0;
        }

        return $qty > 0 ? $qty : 1.0;
    }
}
