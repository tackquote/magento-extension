<?php
/**
 * The merchant's size and color grid settings, and which products can have a grid.
 *
 * @package TackQuote_Quotes
 */

declare(strict_types=1);

namespace TackQuote\Quotes\Model\OptionGrid;

use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Store\Model\ScopeInterface;
use TackQuote\Quotes\Model\Config;

class GridConfig
{
    /** Product attribute: 1 when the merchant switched the grid off for this product. */
    public const PRODUCT_ATTRIBUTE = 'tackquote_no_option_grid';

    private const PREFIX = 'tackquote_quotes/option_grid/';

    /** The one product type whose options are products of their own. */
    private const CONFIGURABLE = 'configurable';

    /**
     * @var ScopeConfigInterface
     */
    private $scopeConfig;

    /**
     * @var Config
     */
    private $config;

    /**
     * @param ScopeConfigInterface $scopeConfig
     * @param Config $config
     */
    public function __construct(ScopeConfigInterface $scopeConfig, Config $config)
    {
        $this->scopeConfig = $scopeConfig;
        $this->config = $config;
    }

    /**
     * Whether products with options show the grid.
     *
     * Needs the quote list: the grid's "Request a quote" fills it.
     *
     * @param int|null $storeId
     * @return bool
     */
    public function isEnabled(?int $storeId = null): bool
    {
        return $this->config->isAddToQuoteEnabled($storeId) && $this->flag('enabled', $storeId);
    }

    /**
     * Whether a visitor who is not signed in sees the store's prices in the grid.
     *
     * @param int|null $storeId
     * @return bool
     */
    public function isVisitorPriceShown(?int $storeId = null): bool
    {
        return $this->flag('visitor_prices', $storeId);
    }

    /**
     * Can this product have a grid, as far as one can tell without reading its options?
     *
     * A product with a required custom option (an engraving text) needs more than a
     * quantity, so its shoppers keep the theme's own form.
     *
     * @param mixed $product
     * @return bool
     */
    public function possible($product): bool
    {
        if (!$product instanceof Product
            || (string) $product->getTypeId() !== self::CONFIGURABLE
            || (int) $product->getStatus() !== Status::STATUS_ENABLED
            || (int) $product->getData(self::PRODUCT_ATTRIBUTE) === 1
        ) {
            return false;
        }
        foreach ((array) $product->getOptions() as $option) {
            if (is_object($option) && $option->getIsRequire()) {
                return false;
            }
        }

        return true;
    }

    /**
     * Read one switch.
     *
     * @param string $field
     * @param int|null $storeId
     * @return bool
     */
    private function flag(string $field, ?int $storeId): bool
    {
        return $this->scopeConfig->isSetFlag(self::PREFIX . $field, ScopeInterface::SCOPE_STORE, $storeId);
    }
}
