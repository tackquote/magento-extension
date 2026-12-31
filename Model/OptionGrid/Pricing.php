<?php
/**
 * Whose price the grid shows, and what that price is.
 *
 * ONE NUMBER in the grid, the cart and the checkout:
 *   - the store's price of an option is worked out as the cart works out a configurable line
 *     (Magento\ConfigurableProduct\Model\Product\Type\Configurable\Price::getFinalPrice() asks
 *     the chosen simple product's price for the line's quantity), converted and rounded as the
 *     line is (Magento\Quote\Model\Quote\Item\AbstractItem::calcRowTotal());
 *   - a buyer's account price is shown only when Model\Enforce would charge it. With "Charge
 *     account prices in the cart" off, or on a server that cannot price a product's options
 *     together, the cart charges the store's price, so the grid shows that.
 *
 * @package TackQuote_Quotes
 */

declare(strict_types=1);

namespace TackQuote\Quotes\Model\OptionGrid;

use Magento\Catalog\Helper\Data as CatalogHelper;
use Magento\Catalog\Model\Product;
use Magento\Customer\Model\Session as CustomerSession;
use Magento\Framework\Pricing\PriceCurrencyInterface;
use Magento\Quote\Model\Quote;
use Magento\Store\Model\Store;
use TackQuote\Quotes\Model\Enforce\Eligibility;
use TackQuote\Quotes\Model\Enforce\PriceEnforcementSwitch;
use TackQuote\Quotes\Model\Enforce\PriceResolver;
use TackQuote\Quotes\Model\QuoteOnlyMode;

class Pricing
{
    /**
     * @var CustomerSession
     */
    private $customerSession;

    /**
     * @var GridConfig
     */
    private $gridConfig;

    /**
     * @var QuoteOnlyMode
     */
    private $quoteOnlyMode;

    /**
     * @var PriceEnforcementSwitch
     */
    private $switch;

    /**
     * @var Eligibility
     */
    private $eligibility;

    /**
     * @var PriceResolver
     */
    private $resolver;

    /**
     * @var PriceCurrencyInterface
     */
    private $priceCurrency;

    /**
     * @var CatalogHelper
     */
    private $catalogHelper;

    /**
     * @param CustomerSession $customerSession
     * @param GridConfig $gridConfig
     * @param QuoteOnlyMode $quoteOnlyMode
     * @param PriceEnforcementSwitch $switch
     * @param Eligibility $eligibility
     * @param PriceResolver $resolver
     * @param PriceCurrencyInterface $priceCurrency
     * @param CatalogHelper $catalogHelper
     */
    public function __construct(
        CustomerSession $customerSession,
        GridConfig $gridConfig,
        QuoteOnlyMode $quoteOnlyMode,
        PriceEnforcementSwitch $switch,
        Eligibility $eligibility,
        PriceResolver $resolver,
        PriceCurrencyInterface $priceCurrency,
        CatalogHelper $catalogHelper
    ) {
        $this->customerSession = $customerSession;
        $this->gridConfig = $gridConfig;
        $this->quoteOnlyMode = $quoteOnlyMode;
        $this->switch = $switch;
        $this->eligibility = $eligibility;
        $this->resolver = $resolver;
        $this->priceCurrency = $priceCurrency;
        $this->catalogHelper = $catalogHelper;
    }

    /**
     * Is this shopper signed in?
     *
     * @return bool
     */
    public function isSignedIn(): bool
    {
        return (bool) $this->customerSession->isLoggedIn();
    }

    /**
     * May this shopper see prices in the grid?
     *
     * `can_show_price` is what category permissions and other price-hiding modules set on a
     * product (Magento\Catalog\Pricing\Render\FinalPriceBox and Adobe Commerce read it).
     *
     * @param Product $product
     * @param int $storeId
     * @return bool
     */
    public function isShown(Product $product, int $storeId): bool
    {
        return ($this->isSignedIn() || $this->gridConfig->isVisitorPriceShown($storeId))
            && !$this->quoteOnlyMode->shouldHidePrices($storeId)
            && $product->getData('can_show_price') !== false;
    }

    /**
     * The buyer whose account prices the cart would charge for this product, or ''.
     *
     * @param Product $product
     * @param Quote $quote
     * @param int $storeId
     * @return string Email address.
     */
    public function chargedBuyer(Product $product, Quote $quote, int $storeId): string
    {
        if (!$this->isShown($product, $storeId)
            || !$this->switch->isOn($storeId)
            || $this->quoteOnlyMode->appliesToProduct($product, $storeId)
        ) {
            return '';
        }
        $buyer = $this->eligibility->buyer($quote);

        return $buyer !== null && $this->resolver->countsTogether($storeId) ? $buyer['email'] : '';
    }

    /**
     * What one unit costs as this store shows prices, or null without a price.
     *
     * @param Product $child The option.
     * @param float|null $net TackQuote's net price in the shopper's currency, or null for the store's.
     * @param int $quantity Units on the cart line, which the store's tier prices look at.
     * @param Store $store
     * @return float|null
     */
    public function unit(Product $child, ?float $net, int $quantity, Store $store): ?float
    {
        if ($net !== null) {
            // Net by contract; the cart is only given it where catalog prices exclude tax.
            return $this->shown($child, $this->priceCurrency->round($net), $store, false);
        }
        if ($child->getPrice() === null) {
            return null;
        }
        $child->setCustomerGroupId((int) $this->customerSession->getCustomerGroupId());
        $price = (float) $child->getPriceModel()->getFinalPrice($quantity, $child);

        return $this->shown($child, (float) $this->priceCurrency->convertAndRound($price, $store), $store, null);
    }

    /**
     * A price with or without tax, as the catalog shows prices.
     *
     * @param Product $child
     * @param float $price
     * @param Store $store
     * @param bool|null $includesTax Null: as the store's catalog prices are entered.
     * @return float
     */
    private function shown(Product $child, float $price, Store $store, ?bool $includesTax): float
    {
        return (float) $this->catalogHelper->getTaxPrice(
            $child,
            $price,
            null,
            null,
            null,
            null,
            $store,
            $includesTax
        );
    }
}
