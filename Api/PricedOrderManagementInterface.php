<?php
/**
 * REST service behind `GET` and `POST /V1/tackquote/priced-orders` (etc/webapi.xml).
 *
 * TackQuote places the order of an accepted quote here, at the prices the buyer accepted. Both
 * routes need the ACL resource TackQuote_Quotes::priced_orders, so the GET tells TackQuote the
 * truth about the integration's permission: 404 from a store without this module version, 401
 * from an integration that was not given the resource.
 *
 * Type names are written out in full because Magento's Web API reads them from these comments.
 *
 * @package TackQuote_Quotes
 */

declare(strict_types=1);

namespace TackQuote\Quotes\Api;

/**
 * Places the orders of accepted quotes
 *
 * @api
 */
interface PricedOrderManagementInterface
{
    /**
     * Whether this store can place an order at agreed prices.
     *
     * @return \TackQuote\Quotes\Api\Data\PricedOrderResultInterface
     */
    public function check();

    /**
     * Place the order of an accepted quote, once per reference.
     *
     * A refusal is an answer, not an exception: Magento hides the text of an unexpected
     * exception outside developer mode (Magento\Framework\Webapi\ErrorProcessor::maskException()).
     *
     * @param \TackQuote\Quotes\Api\Data\PricedOrderInterface $order
     * @return \TackQuote\Quotes\Api\Data\PricedOrderResultInterface
     */
    public function place(\TackQuote\Quotes\Api\Data\PricedOrderInterface $order);
}
