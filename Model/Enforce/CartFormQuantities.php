<?php
/**
 * The quantities a posted cart form changes: [quote item id => quantity], 0 for a removal.
 *
 * The form posts every line. One that keeps its quantity is left out, so a cart with two products
 * over their limits can be corrected one at a time.
 *
 * `$data` is `[itemId => ['qty' => n, 'remove' => ...], ...]`, read as core reads it
 * (Magento\Checkout\Model\Cart::updateItems()): a `remove` flag or a quantity of 0 removes the line.
 *
 * @package TackQuote_Quotes
 */

declare(strict_types=1);

namespace TackQuote\Quotes\Model\Enforce;

use Magento\Quote\Model\Quote;

class CartFormQuantities
{
    /**
     * Read the form.
     *
     * @param Quote $quote
     * @param array $data
     * @return array<int|string, float>
     */
    public function read(Quote $quote, array $data): array
    {
        $quantities = [];
        foreach ($data as $itemId => $itemInfo) {
            $item = is_array($itemInfo) ? $quote->getItemById($itemId) : false;
            if (!$item) {
                continue;
            }
            $quantity = null;
            if (!empty($itemInfo['remove'])) {
                $quantity = 0.0;
            } elseif (isset($itemInfo['qty']) && is_numeric($itemInfo['qty'])) {
                $quantity = max(0.0, (float) $itemInfo['qty']);
            }
            if ($quantity !== null && $quantity !== (float) $item->getQty()) {
                $quantities[$itemId] = $quantity;
            }
        }

        return $quantities;
    }
}
