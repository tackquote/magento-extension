<?php
/**
 * The accepted quote TackQuote sends to `POST /V1/tackquote/priced-orders`, as the `order` object.
 *
 * @package TackQuote_Quotes
 */

declare(strict_types=1);

namespace TackQuote\Quotes\Api\Data;

/**
 * An accepted quote to place as an order
 *
 * @api
 */
interface PricedOrderInterface
{
    /**
     * Name of this order, the same on every attempt
     *
     * @return string
     */
    public function getReference();

    /**
     * Set what getReference() answers.
     *
     * @param string $reference
     * @return $this
     */
    public function setReference($reference);

    /**
     * Currency the quote is priced in
     *
     * @return string
     */
    public function getCurrency();

    /**
     * Set what getCurrency() answers.
     *
     * @param string $currency
     * @return $this
     */
    public function setCurrency($currency);

    /**
     * The buyer's email
     *
     * @return string
     */
    public function getEmail();

    /**
     * Set what getEmail() answers.
     *
     * @param string $email
     * @return $this
     */
    public function setEmail($email);

    /**
     * The buyer's first name
     *
     * @return string
     */
    public function getFirstName();

    /**
     * Set what getFirstName() answers.
     *
     * @param string $firstName
     * @return $this
     */
    public function setFirstName($firstName);

    /**
     * The buyer's last name
     *
     * @return string
     */
    public function getLastName();

    /**
     * Set what getLastName() answers.
     *
     * @param string $lastName
     * @return $this
     */
    public function setLastName($lastName);

    /**
     * The accepted lines
     *
     * @return \TackQuote\Quotes\Api\Data\PricedOrderLineInterface[]
     */
    public function getLines();

    /**
     * Set what getLines() answers.
     *
     * @param \TackQuote\Quotes\Api\Data\PricedOrderLineInterface[] $lines
     * @return $this
     */
    public function setLines($lines);

    /**
     * What the whole order must come to
     *
     * @return string
     */
    public function getTotal();

    /**
     * Set what getTotal() answers.
     *
     * @param string $total
     * @return $this
     */
    public function setTotal($total);

    /**
     * Billing address, when the quote has one
     *
     * @return \Magento\Quote\Api\Data\AddressInterface|null
     */
    public function getBillingAddress();

    /**
     * Set what getBillingAddress() answers.
     *
     * @param \Magento\Quote\Api\Data\AddressInterface|null $billingAddress
     * @return $this
     */
    public function setBillingAddress($billingAddress);

    /**
     * Delivery address, when the quote has one
     *
     * @return \Magento\Quote\Api\Data\AddressInterface|null
     */
    public function getShippingAddress();

    /**
     * Set what getShippingAddress() answers.
     *
     * @param \Magento\Quote\Api\Data\AddressInterface|null $shippingAddress
     * @return $this
     */
    public function setShippingAddress($shippingAddress);
}
