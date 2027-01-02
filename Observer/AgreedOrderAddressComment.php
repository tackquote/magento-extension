<?php
/**
 * Keeps, on the order of an accepted quote, which parts of its addresses the quote did not have,
 * and what its billing address said before the characters Magento does not take were left out
 * (Model\PricedOrder\AddressFiller).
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
     * Note what is missing, and the values as the quote has them.
     *
     * @param Observer $observer
     * @return void
     */
    public function execute(Observer $observer): void
    {
        $quote = $observer->getEvent()->getData('quote');
        $order = $observer->getEvent()->getData('order');
        if (!$quote instanceof DataObject
            || !is_object($order) || !method_exists($order, 'addCommentToStatusHistory')
        ) {
            return;
        }

        $missing = $quote->getData(AddressFiller::MISSING_PARTS);
        if (is_array($missing) && $missing !== []) {
            $order->addCommentToStatusHistory((string) __(
                'The quote does not have all of the address. Please add what is missing before you ship: %1',
                $this->parts($missing)
            ));
        }

        $values = $quote->getData(AddressFiller::AS_QUOTED);
        if (is_array($values) && $values !== []) {
            $order->addCommentToStatusHistory((string) __(
                'Magento does not take every character of the billing address. The quote says: %1',
                '"' . str_replace("\n", ', ', implode('", "', $values)) . '"'
            ));
        }
    }

    /**
     * The missing parts in words: "City, Phone", or by address when the two differ.
     *
     * @param array $missing Parts by address, from AddressFiller.
     * @return string
     */
    private function parts(array $missing): string
    {
        $words = [
            'firstname' => __('First name'),
            'lastname' => __('Last name'),
            'street' => __('Street address'),
            'city' => __('City'),
            'postcode' => __('Postal code'),
            'telephone' => __('Phone'),
        ];
        $lists = array_map(static function (array $parts) use ($words): string {
            return implode(', ', array_intersect_key($words, array_flip($parts)));
        }, $missing);
        if (($lists['billing'] ?? '') === ($lists['shipping'] ?? null)) {
            return $lists['billing'];
        }

        $addresses = ['billing' => __('Billing address'), 'shipping' => __('Shipping address')];
        $out = [];
        foreach ($lists as $address => $list) {
            $out[] = $addresses[$address] . ' (' . $list . ')';
        }

        return implode(', ', $out);
    }
}
