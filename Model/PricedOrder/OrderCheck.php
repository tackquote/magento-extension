<?php
/**
 * The shape of what TackQuote sends, checked before anything is read from or written to the store.
 *
 * @package TackQuote_Quotes
 */

declare(strict_types=1);

namespace TackQuote\Quotes\Model\PricedOrder;

use TackQuote\Quotes\Api\Data\PricedOrderInterface;
use TackQuote\Quotes\Api\Data\PricedOrderLineInterface;

class OrderCheck
{
    /** `tqo_` and 24 hex characters, made by TackQuote from the quote. */
    private const REFERENCE = '/^tqo_[0-9a-f]{24}$/';

    /** An amount Magento can hold: DECIMAL with four decimals, never negative. */
    private const AMOUNT = '/^\d{1,12}(\.\d{1,4})?$/';

    /** As many lines as an accepted quote's checkout link may have (PayloadReader). */
    private const MAX_LINES = 250;

    /** Length of `catalog_product_entity.sku`. */
    private const MAX_SKU = 64;

    /**
     * Refuse a request that could not become exactly one order.
     *
     * @param PricedOrderInterface $order
     * @return void
     * @throws Refused
     */
    public function check(PricedOrderInterface $order): void
    {
        $lines = $order->getLines();
        $right = [
            'reference' => preg_match(self::REFERENCE, (string) $order->getReference()) === 1,
            'currency' => preg_match('/^[A-Z]{3}$/', (string) $order->getCurrency()) === 1,
            'email' => filter_var((string) $order->getEmail(), FILTER_VALIDATE_EMAIL) !== false,
            'total' => preg_match(self::AMOUNT, (string) $order->getTotal()) === 1,
            'lines' => is_array($lines) && $lines !== [] && count($lines) <= self::MAX_LINES,
        ];
        $wrong = array_search(false, $right, true);
        if ($wrong !== false) {
            throw new Refused('invalid', null, $wrong);
        }

        $seen = [];
        foreach (array_values($lines) as $position => $line) {
            $sku = $line instanceof PricedOrderLineInterface ? $this->sku($line) : '';
            // Magento would put the same SKU on one line, at one price.
            if ($sku === '' || isset($seen[mb_strtolower($sku)])) {
                throw new Refused('invalid', $position, $sku === '' ? 'incomplete' : 'same SKU twice');
            }
            $seen[mb_strtolower($sku)] = true;
        }
    }

    /**
     * The line's SKU when the line is complete, else ''.
     *
     * @param PricedOrderLineInterface $line
     * @return string
     */
    private function sku(PricedOrderLineInterface $line): string
    {
        $sku = trim((string) $line->getSku());
        $quantity = (float) $line->getQuantity();
        $complete = mb_strlen($sku) <= self::MAX_SKU
            && is_finite($quantity) && $quantity > 0
            && preg_match(self::AMOUNT, (string) $line->getUnitPrice()) === 1
            && preg_match(self::AMOUNT, (string) $line->getLineTotal()) === 1;

        return $complete ? $sku : '';
    }
}
