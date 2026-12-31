<?php
/**
 * What Magento itself says about one option: its stock line, and what the cart would refuse.
 *
 * Read through Magento_CatalogInventory's own interfaces, which Multi Source Inventory answers
 * where it is installed (Magento\InventoryCatalog\Plugin\CatalogInventory\Api\StockRegistry\
 * AdaptGetStockStatusPlugin gives the salable quantity; Magento\InventorySales\Plugin\StockState\
 * CheckQuoteItemQtyPlugin makes the cart's stock check). So the module needs neither of them.
 *
 * @package TackQuote_Quotes
 */

declare(strict_types=1);

namespace TackQuote\Quotes\Model\OptionGrid;

use Magento\Catalog\Model\Product;
use Magento\CatalogInventory\Api\StockRegistryInterface;
use Magento\CatalogInventory\Api\StockStateInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Store\Model\ScopeInterface;

class StoreRules
{
    /** "Only X left Threshold" (Stores > Configuration > Catalog > Inventory). 0 = never said. */
    private const LEFT_THRESHOLD = 'cataloginventory/options/stock_threshold_qty';

    /** "Not available" message: 1 names the quantity, 2 (the default) does not. */
    private const SAYS_QUANTITY = 'cataloginventory/options/not_available_message';

    /**
     * @var StockRegistryInterface
     */
    private $stockRegistry;

    /**
     * @var StockStateInterface
     */
    private $stockState;

    /**
     * @var ScopeConfigInterface
     */
    private $scopeConfig;

    /**
     * @param StockRegistryInterface $stockRegistry
     * @param StockStateInterface $stockState
     * @param ScopeConfigInterface $scopeConfig
     */
    public function __construct(
        StockRegistryInterface $stockRegistry,
        StockStateInterface $stockState,
        ScopeConfigInterface $scopeConfig
    ) {
        $this->stockRegistry = $stockRegistry;
        $this->stockState = $stockState;
        $this->scopeConfig = $scopeConfig;
    }

    /**
     * The box's stock line, saying only what the store's own product page would say.
     *
     * @param Product $child
     * @param int $websiteId
     * @return array{stock?: string, left?: int}
     */
    public function stockShown(Product $child, int $websiteId): array
    {
        if (!$child->isSalable()) {
            return ['stock' => 'sold_out'];
        }
        $threshold = (float) $this->scopeConfig->getValue(self::LEFT_THRESHOLD, ScopeInterface::SCOPE_STORE);
        if ($threshold <= 0) {
            return [];
        }
        $item = $this->stockRegistry->getStockItem((int) $child->getId(), $websiteId);
        if (!$item->getManageStock() || (int) $item->getBackorders() !== 0) {
            return [];
        }
        $left = $this->left($child, $websiteId);

        return $left > 0 && $left <= $threshold ? ['stock' => 'low_stock', 'left' => $left] : [];
    }

    /**
     * What the cart would refuse about this quantity, or null. None of it stops a quote request.
     *
     * Magento's smallest, largest and step apply to the whole cart line, so the units already
     * in it count; the box is told what it may still hold.
     *
     * @param Product $child
     * @param int $quantity Typed units.
     * @param int $inLine Units already in the line they would join.
     * @param int $inCart Units of this option anywhere in the cart.
     * @param int $websiteId
     * @return array{id: string, code: string, message: string, blocks: string, limit?: int, use?: int}|null
     */
    public function problem(Product $child, int $quantity, int $inLine, int $inCart, int $websiteId): ?array
    {
        $id = (int) $child->getId();
        if (!$child->isSalable()) {
            return $this->say($id, 'SOLD_OUT');
        }

        $item = $this->stockRegistry->getStockItem($id, $websiteId);
        $total = $inLine + $quantity;
        $min = (int) ceil((float) $item->getMinSaleQty());
        $max = (int) floor((float) $item->getMaxSaleQty());
        $step = (int) $item->getQtyIncrements();
        if ($total < $min) {
            return $this->say($id, 'MIN_ORDER_QTY', $min - $inLine, $min - $inLine);
        }
        if ($max > 0 && $total > $max) {
            return $this->say($id, 'MAX_ORDER_QTY', max(0, $max - $inLine), $max - $inLine);
        }
        if ($step > 1 && $total % $step !== 0) {
            $fits = (int) ceil($total / $step) * $step;
            $fits -= $max > 0 && $fits > $max ? $step : 0;

            return $this->say($id, 'ORDER_MULTIPLE', $step, $fits - $inLine);
        }

        $needed = $inCart + $quantity;
        $checked = $this->stockState->checkQuoteItemQty($id, $needed, $needed, $quantity, $websiteId);
        if (!$checked->getHasError()) {
            return null;
        }
        $fits = (int) $this->scopeConfig->getValue(self::SAYS_QUANTITY, ScopeInterface::SCOPE_STORE) === 1
            ? $this->left($child, $websiteId) - $inCart
            : 0;

        return $fits > 0 && $fits < $quantity
            ? $this->say($id, 'INSUFFICIENT_STOCK', $fits, $fits)
            : $this->say($id, 'INSUFFICIENT_STOCK');
    }

    /**
     * One problem in the shape the grid reads. The sentence is the grid's own.
     *
     * @param int $id
     * @param string $code A code the grid knows.
     * @param int|null $limit
     * @param int $use The quantity the box could hold instead, when above 0.
     * @param string $blocks `cart`, or `all` when it cannot be quoted either.
     * @return array{id: string, code: string, message: string, blocks: string, limit?: int, use?: int}
     */
    public function say(int $id, string $code, ?int $limit = null, int $use = 0, string $blocks = 'cart'): array
    {
        $problem = [
            'id' => (string) $id,
            'code' => $code,
            'message' => (string) __('The store did not accept this quantity.'),
            'blocks' => $blocks,
        ];
        if ($limit !== null) {
            $problem['limit'] = $limit;
        }
        if ($use > 0) {
            $problem['use'] = $use;
        }

        return $problem;
    }

    /**
     * Units that can still be sold.
     *
     * @param Product $child
     * @param int $websiteId
     * @return int
     */
    private function left(Product $child, int $websiteId): int
    {
        return (int) floor((float) $this->stockRegistry->getStockStatus((int) $child->getId(), $websiteId)->getQty());
    }
}
