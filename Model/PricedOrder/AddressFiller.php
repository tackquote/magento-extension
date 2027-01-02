<?php
/**
 * The order's addresses: the ones on the quote, else the store's own shipping origin.
 *
 * Magento takes no order without a complete address (Magento\Customer\Model\Address\Validator\
 * General and Country, 2.4.8), and a quote may not have one. A part nobody gave is written as
 * "N/A", which a person sees at once; TackQuote tells its seller to enter the address before
 * anything is shipped. Without any address the country, region and postcode are the store's
 * (Stores > Configuration > Sales > Shipping Settings > Origin), never an invented place.
 *
 * @package TackQuote_Quotes
 */

declare(strict_types=1);

namespace TackQuote\Quotes\Model\PricedOrder;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Quote\Api\Data\AddressInterface;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Address;
use Magento\Store\Model\ScopeInterface;
use TackQuote\Quotes\Api\Data\PricedOrderInterface;

class AddressFiller
{
    private const MISSING = 'N/A';

    private const ORIGIN = 'shipping/origin/';

    /**
     * @var ScopeConfigInterface
     */
    private $scopeConfig;

    /**
     * @param ScopeConfigInterface $scopeConfig
     */
    public function __construct(ScopeConfigInterface $scopeConfig)
    {
        $this->scopeConfig = $scopeConfig;
    }

    /**
     * Write both addresses on the cart.
     *
     * @param Quote $cart
     * @param PricedOrderInterface $order
     * @return void
     * @throws Refused
     */
    public function fill(Quote $cart, PricedOrderInterface $order): void
    {
        $billing = $order->getBillingAddress();
        $shipping = $order->getShippingAddress();
        $storeId = (int) $cart->getStoreId();

        $this->write($cart->getBillingAddress(), $billing ?? $shipping, $order, $storeId);
        if (!$cart->isVirtual()) {
            $this->write($cart->getShippingAddress(), $shipping ?? $billing, $order, $storeId);
        }
    }

    /**
     * Write one address, and let Magento say whether it is complete.
     *
     * @param Address $target
     * @param AddressInterface|null $given
     * @param PricedOrderInterface $order
     * @param int $storeId
     * @return void
     * @throws Refused
     */
    private function write(Address $target, ?AddressInterface $given, PricedOrderInterface $order, int $storeId): void
    {
        $place = $given === null ? $this->origin($storeId) : $this->place($given);
        $target->addData([
            'email' => (string) $order->getEmail(),
            'firstname' => $this->named($given ? $given->getFirstname() : null, $order->getFirstName()),
            'lastname' => $this->named($given ? $given->getLastname() : null, $order->getLastName()),
            'company' => $given ? $given->getCompany() : null,
            'telephone' => $this->named($given ? $given->getTelephone() : null),
            'country_id' => $place['country'],
            'city' => $this->named($place['city']),
            'postcode' => $this->named($place['postcode']),
            'region' => $place['region'],
            'region_id' => null,
            'save_in_address_book' => 0,
            'same_as_billing' => 0,
        ]);
        $target->setStreet($place['street'] === [] ? [self::MISSING] : $place['street']);

        $region = $this->region($target, $place['region_id'], $place['region']);
        if ($region !== null) {
            $target->addData($region);
        }
        if ($target->validate() !== true) {
            throw new Refused('address');
        }
    }

    /**
     * Magento's own region for a code, a name or an id, or null.
     *
     * @param Address $target
     * @param int $id
     * @param string $name
     * @return array{region_id: int, region: string}|null
     */
    private function region(Address $target, int $id, string $name): ?array
    {
        if ((string) $target->getCountryId() === '') {
            return null;
        }
        $wanted = mb_strtolower($name);
        foreach ($target->getCountryModel()->getRegionCollection() as $region) {
            $matches = $id > 0
                ? (int) $region->getId() === $id
                : $wanted !== '' && in_array(
                    $wanted,
                    [
                        mb_strtolower((string) $region->getData('code')),
                        mb_strtolower((string) $region->getData('default_name')),
                        mb_strtolower((string) $region->getName()),
                    ],
                    true
                );
            if ($matches) {
                return ['region_id' => (int) $region->getId(), 'region' => (string) $region->getName()];
            }
        }

        return null;
    }

    /**
     * Where the quote says.
     *
     * @param AddressInterface $given
     * @return array{country: string, region_id: int, region: string, city: string, postcode: string, street: array}
     */
    private function place(AddressInterface $given): array
    {
        return [
            'country' => strtoupper(trim((string) $given->getCountryId())),
            'region_id' => 0,
            'region' => trim((string) $given->getRegion()),
            'city' => (string) $given->getCity(),
            'postcode' => (string) $given->getPostcode(),
            'street' => $this->lines((array) $given->getStreet()),
        ];
    }

    /**
     * Where the store ships from.
     *
     * @param int $storeId
     * @return array{country: string, region_id: int, region: string, city: string, postcode: string, street: array}
     */
    private function origin(int $storeId): array
    {
        $region = $this->setting('region_id', $storeId);

        return [
            'country' => $this->setting('country_id', $storeId),
            'region_id' => ctype_digit($region) ? (int) $region : 0,
            'region' => ctype_digit($region) ? '' : $region,
            'city' => '',
            'postcode' => $this->setting('postcode', $storeId),
            'street' => [],
        ];
    }

    /**
     * One setting of the store's shipping origin.
     *
     * @param string $name
     * @param int $storeId
     * @return string
     */
    private function setting(string $name, int $storeId): string
    {
        return trim((string) $this->scopeConfig->getValue(
            self::ORIGIN . $name,
            ScopeInterface::SCOPE_STORE,
            $storeId
        ));
    }

    /**
     * Street lines that say something.
     *
     * @param array $street
     * @return string[]
     */
    private function lines(array $street): array
    {
        $lines = array_map(static function ($line): string {
            return trim((string) $line);
        }, $street);

        return array_values(array_filter($lines, static function (string $line): bool {
            return $line !== '';
        }));
    }

    /**
     * The first value that says something, else "N/A".
     *
     * @param string|null $given
     * @param string|null $otherwise
     * @return string
     */
    private function named(?string $given, ?string $otherwise = null): string
    {
        foreach ([$given, $otherwise] as $value) {
            if (trim((string) $value) !== '') {
                return trim((string) $value);
            }
        }

        return self::MISSING;
    }
}
