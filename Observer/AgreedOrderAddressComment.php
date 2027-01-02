<?php
/**
 * Keeps, on the order of an accepted quote, what its billing address said before the characters
 * Magento does not take were left out (Model\PricedOrder\AddressFiller).
 *
 * Same event and same kind of comment as AccountPriceOrderComment: saved with the order, for the
 * merchant only, never shown to the buyer and never emailed.
 *
 * @package TackQuote_Quotes
 */

declare(strict_types=1);

namespace TackQuote\Quotes\Observer;

use Magento\Framework\DataObject;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use TackQuote\Quotes\Model\PricedOrder\AddressFiller;

class AgreedOrderAddressComment implements ObserverInterface
{
    /**
     * Note the values as the quote has them.
     *
     * @param Observer $observer
     * @return void
     */
    public function execute(Observer $observer): void
    {
        $quote = $observer->getEvent()->getData('quote');
        $order = $observer->getEvent()->getData('order');
        $values = $quote instanceof DataObject ? $quote->getData(AddressFiller::AS_QUOTED) : null;
        if (!is_array($values) || $values === []
            || !is_object($order) || !method_exists($order, 'addCommentToStatusHistory')
        ) {
            return;
        }

        $order->addCommentToStatusHistory((string) __(
            'Magento does not take every character of the billing address. The quote says: %1',
            '"' . str_replace("\n", ', ', implode('", "', $values)) . '"'
        ));
    }
}
