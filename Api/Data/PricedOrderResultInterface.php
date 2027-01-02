<?php
/**
 * The answer of both `/V1/tackquote/priced-orders` routes.
 *
 * Reasons are codes, never text for a person: TackQuote writes the sentence its seller reads.
 *
 * @package TackQuote_Quotes
 */

declare(strict_types=1);

namespace TackQuote\Quotes\Api\Data;

/**
 * What became of an accepted quote
 *
 * @api
 */
interface PricedOrderResultInterface
{
    /**
     * One of ready, unsupported, placed, replayed or refused
     *
     * @return string
     */
    public function getStatus();

    /**
     * Set what getStatus() answers.
     *
     * @param string $status
     * @return $this
     */
    public function setStatus($status);

    /**
     * Why, when the status is unsupported or refused
     *
     * @return string|null
     */
    public function getReason();

    /**
     * Set what getReason() answers.
     *
     * @param string|null $reason
     * @return $this
     */
    public function setReason($reason);

    /**
     * The part of the address the reason `address` is about, such as city or telephone, when it is one
     *
     * @return string|null
     */
    public function getField();

    /**
     * Set what getField() answers.
     *
     * @param string|null $field
     * @return $this
     */
    public function setField($field);

    /**
     * Position of the line the reason is about, from 0
     *
     * @return int|null
     */
    public function getLine();

    /**
     * Set what getLine() answers.
     *
     * @param int|null $line
     * @return $this
     */
    public function setLine($line);

    /**
     * Magento's id of the order
     *
     * @return int|null
     */
    public function getOrderId();

    /**
     * Set what getOrderId() answers.
     *
     * @param int|null $orderId
     * @return $this
     */
    public function setOrderId($orderId);

    /**
     * Order number the Magento admin shows
     *
     * @return string|null
     */
    public function getIncrementId();

    /**
     * Set what getIncrementId() answers.
     *
     * @param string|null $incrementId
     * @return $this
     */
    public function setIncrementId($incrementId);

    /**
     * Grand total of the order
     *
     * @return string|null
     */
    public function getTotal();

    /**
     * Set what getTotal() answers.
     *
     * @param string|null $total
     * @return $this
     */
    public function setTotal($total);

    /**
     * Currency of the order
     *
     * @return string|null
     */
    public function getCurrency();

    /**
     * Set what getCurrency() answers.
     *
     * @param string|null $currency
     * @return $this
     */
    public function setCurrency($currency);

    /**
     * Magento's state of the order now, such as new or canceled
     *
     * @return string|null
     */
    public function getOrderState();

    /**
     * Set what getOrderState() answers.
     *
     * @param string|null $orderState
     * @return $this
     */
    public function setOrderState($orderState);
}
