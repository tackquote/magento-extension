<?php
/**
 * See Api\Data\PricedOrderInterface.
 *
 * @package TackQuote_Quotes
 */

declare(strict_types=1);

namespace TackQuote\Quotes\Model\PricedOrder;

use Magento\Framework\Api\AbstractSimpleObject;
use TackQuote\Quotes\Api\Data\PricedOrderInterface;

class Order extends AbstractSimpleObject implements PricedOrderInterface
{
    /**
     * @inheritdoc
     */
    public function getReference()
    {
        return $this->_get('reference');
    }

    /**
     * @inheritdoc
     */
    public function setReference($reference)
    {
        return $this->setData('reference', $reference);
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
    public function getEmail()
    {
        return $this->_get('email');
    }

    /**
     * @inheritdoc
     */
    public function setEmail($email)
    {
        return $this->setData('email', $email);
    }

    /**
     * @inheritdoc
     */
    public function getFirstName()
    {
        return $this->_get('first_name');
    }

    /**
     * @inheritdoc
     */
    public function setFirstName($firstName)
    {
        return $this->setData('first_name', $firstName);
    }

    /**
     * @inheritdoc
     */
    public function getLastName()
    {
        return $this->_get('last_name');
    }

    /**
     * @inheritdoc
     */
    public function setLastName($lastName)
    {
        return $this->setData('last_name', $lastName);
    }

    /**
     * @inheritdoc
     */
    public function getLines()
    {
        return $this->_get('lines');
    }

    /**
     * @inheritdoc
     */
    public function setLines($lines)
    {
        return $this->setData('lines', $lines);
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
    public function getBillingAddress()
    {
        return $this->_get('billing_address');
    }

    /**
     * @inheritdoc
     */
    public function setBillingAddress($billingAddress)
    {
        return $this->setData('billing_address', $billingAddress);
    }

    /**
     * @inheritdoc
     */
    public function getShippingAddress()
    {
        return $this->_get('shipping_address');
    }

    /**
     * @inheritdoc
     */
    public function setShippingAddress($shippingAddress)
    {
        return $this->setData('shipping_address', $shippingAddress);
    }
}
