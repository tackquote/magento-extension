<?php
/**
 * See Api\Data\PricedOrderResultInterface.
 *
 * @package TackQuote_Quotes
 */

declare(strict_types=1);

namespace TackQuote\Quotes\Model\PricedOrder;

use Magento\Framework\Api\AbstractSimpleObject;
use TackQuote\Quotes\Api\Data\PricedOrderResultInterface;

class Result extends AbstractSimpleObject implements PricedOrderResultInterface
{
    /**
     * @inheritdoc
     */
    public function getStatus()
    {
        return $this->_get('status');
    }

    /**
     * @inheritdoc
     */
    public function setStatus($status)
    {
        return $this->setData('status', $status);
    }

    /**
     * @inheritdoc
     */
    public function getReason()
    {
        return $this->_get('reason');
    }

    /**
     * @inheritdoc
     */
    public function setReason($reason)
    {
        return $this->setData('reason', $reason);
    }

    /**
     * @inheritdoc
     */
    public function getField()
    {
        return $this->_get('field');
    }

    /**
     * @inheritdoc
     */
    public function setField($field)
    {
        return $this->setData('field', $field);
    }

    /**
     * @inheritdoc
     */
    public function getLine()
    {
        return $this->_get('line');
    }

    /**
     * @inheritdoc
     */
    public function setLine($line)
    {
        return $this->setData('line', $line);
    }

    /**
     * @inheritdoc
     */
    public function getOrderId()
    {
        return $this->_get('order_id');
    }

    /**
     * @inheritdoc
     */
    public function setOrderId($orderId)
    {
        return $this->setData('order_id', $orderId);
    }

    /**
     * @inheritdoc
     */
    public function getIncrementId()
    {
        return $this->_get('increment_id');
    }

    /**
     * @inheritdoc
     */
    public function setIncrementId($incrementId)
    {
        return $this->setData('increment_id', $incrementId);
    }

    /**
     * @inheritdoc
     */
    public function getTotal()
    {
        return $this->_get('total');
    }

    /**
     * @inheritdoc
     */
    public function setTotal($total)
    {
        return $this->setData('total', $total);
    }

    /**
     * @inheritdoc
     */
    public function getCurrency()
    {
        return $this->_get('currency');
    }

    /**
     * @inheritdoc
     */
    public function setCurrency($currency)
    {
        return $this->setData('currency', $currency);
    }

    /**
     * @inheritdoc
     */
    public function getOrderState()
    {
        return $this->_get('order_state');
    }

    /**
     * @inheritdoc
     */
    public function setOrderState($orderState)
    {
        return $this->setData('order_state', $orderState);
    }
}
