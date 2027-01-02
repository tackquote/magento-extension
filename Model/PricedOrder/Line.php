<?php
/**
 * See Api\Data\PricedOrderLineInterface.
 *
 * @package TackQuote_Quotes
 */

declare(strict_types=1);

namespace TackQuote\Quotes\Model\PricedOrder;

use Magento\Framework\Api\AbstractSimpleObject;
use TackQuote\Quotes\Api\Data\PricedOrderLineInterface;

class Line extends AbstractSimpleObject implements PricedOrderLineInterface
{
    /**
     * @inheritdoc
     */
    public function getSku()
    {
        return $this->_get('sku');
    }

    /**
     * @inheritdoc
     */
    public function setSku($sku)
    {
        return $this->setData('sku', $sku);
    }

    /**
     * @inheritdoc
     */
    public function getQuantity()
    {
        return $this->_get('quantity');
    }

    /**
     * @inheritdoc
     */
    public function setQuantity($quantity)
    {
        return $this->setData('quantity', $quantity);
    }

    /**
     * @inheritdoc
     */
    public function getUnitPrice()
    {
        return $this->_get('unit_price');
    }

    /**
     * @inheritdoc
     */
    public function setUnitPrice($unitPrice)
    {
        return $this->setData('unit_price', $unitPrice);
    }

    /**
     * @inheritdoc
     */
    public function getLineTotal()
    {
        return $this->_get('line_total');
    }

    /**
     * @inheritdoc
     */
    public function setLineTotal($lineTotal)
    {
        return $this->setData('line_total', $lineTotal);
    }
}
