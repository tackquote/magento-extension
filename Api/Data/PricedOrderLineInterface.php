<?php
/**
 * One line of an accepted quote. Prices are text so that no decimal is lost on the way.
 *
 * @package TackQuote_Quotes
 */

declare(strict_types=1);

namespace TackQuote\Quotes\Api\Data;

/**
 * A line of an accepted quote
 *
 * @api
 */
interface PricedOrderLineInterface
{
    /**
     * SKU of the product, or of the chosen size or color
     *
     * @return string
     */
    public function getSku();

    /**
     * Set what getSku() answers.
     *
     * @param string $sku
     * @return $this
     */
    public function setSku($sku);

    /**
     * Accepted quantity
     *
     * @return float
     */
    public function getQuantity();

    /**
     * Set what getQuantity() answers.
     *
     * @param float $quantity
     * @return $this
     */
    public function setQuantity($quantity);

    /**
     * Accepted price of one, before tax
     *
     * @return string
     */
    public function getUnitPrice();

    /**
     * Set what getUnitPrice() answers.
     *
     * @param string $unitPrice
     * @return $this
     */
    public function setUnitPrice($unitPrice);

    /**
     * What the line must come to, before tax
     *
     * @return string
     */
    public function getLineTotal();

    /**
     * Set what getLineTotal() answers.
     *
     * @param string $lineTotal
     * @return $this
     */
    public function setLineTotal($lineTotal);
}
