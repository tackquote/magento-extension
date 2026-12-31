<?php
/**
 * How much of a configurable product is in the cart, by option.
 *
 * @package TackQuote_Quotes
 */

declare(strict_types=1);

namespace TackQuote\Quotes\Model\OptionGrid;

use Magento\Catalog\Model\Product;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Item;
use TackQuote\Quotes\Model\QuoteCheckout\QuotedLine;

class CartUnits
{
    /**
     * @var QuotedLine
     */
    private $quotedLine;

    /**
     * @var Json
     */
    private $json;

    /**
     * @param QuotedLine $quotedLine
     * @param Json $json
     */
    public function __construct(QuotedLine $quotedLine, Json $json)
    {
        $this->quotedLine = $quotedLine;
        $this->json = $json;
    }

    /**
     * Units by child id, counted three ways.
     *
     * `all` uses stock. `priced` counts toward a quantity discount, as Model\Enforce does: a
     * line of an accepted quote keeps its quoted price and counts toward none. `line` is the
     * cart line another unit of that option would join, whose quantity Magento's own limits
     * and tier prices look at. `chosen` names each option of the product in the cart: its SKU
     * and what was chosen (attribute id => option id).
     *
     * @param Quote $quote
     * @param Product $product
     * @param int[] $childIds The options shown. A chosen option of the product counts either way.
     * @return array{all: array<int, int>, priced: array<int, int>, line: array<int, int>, chosen: array}
     */
    public function of(Quote $quote, Product $product, array $childIds): array
    {
        $units = ['all' => [], 'priced' => [], 'line' => [], 'chosen' => []];
        foreach ((array) $quote->getAllVisibleItems() as $item) {
            $productId = (int) $item->getProductId();
            $chosen = $item->getOptionByCode('simple_product');
            $ofThis = $productId === (int) $product->getId() && $chosen && $chosen->getProduct();
            $id = $ofThis ? (int) $chosen->getProduct()->getId() : $productId;
            if (!$ofThis && !in_array($id, $childIds, true)) {
                continue;
            }
            if ($ofThis) {
                $units['chosen'][$id] = [
                    'sku' => (string) $chosen->getProduct()->getSku(),
                    'choice' => $this->choice($item),
                ];
            }
            $quantity = (int) $item->getQty();
            $units['all'][$id] = ($units['all'][$id] ?? 0) + $quantity;
            if ($this->quotedLine->isMarked($item)) {
                continue;
            }
            $units['priced'][$id] = ($units['priced'][$id] ?? 0) + $quantity;
            if ($ofThis && !$item->getOptionByCode('option_ids')) {
                $units['line'][$id] = ($units['line'][$id] ?? 0) + $quantity;
            }
        }

        return $units;
    }

    /**
     * What was chosen on a configurable's line (Configurable's `attributes` option).
     *
     * @param Item $item
     * @return array<int|string, string>
     */
    private function choice(Item $item): array
    {
        $option = $item->getOptionByCode('attributes');
        try {
            $choice = $option ? $this->json->unserialize((string) $option->getValue()) : [];
        } catch (\InvalidArgumentException $e) {
            return [];
        }

        return is_array($choice) ? array_filter($choice, 'is_scalar') : [];
    }
}
