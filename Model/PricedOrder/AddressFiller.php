<?php
/**
 * The order's addresses: the ones on the quote, else the store's own shipping origin.
 *
 * Magento takes no order without a complete address (Magento\Customer\Model\Address\Validator\
 * General and Country, 2.4.8), and a quote may not have one. A part nobody gave is written as
 * "Not provided" and a phone number as "-", which a person sees at once and every validator of
 * 2.4.8 takes ("N/A" is refused as a city and as a name); TackQuote tells its seller to enter the
 * address before anything is shipped. Without any address the country, region and postcode are the store's
 * (Stores > Configuration > Sales > Shipping Settings > Origin), never an invented place. The order
 * gets a comment that names the missing parts (Observer\AgreedOrderAddressComment).
 *
 * Magento also checks the characters of the billing address, and only when the order is placed
 * (Magento\Quote\Model\CustomerManagement::validateAddresses()). It is asked here already. When it
 * refuses, the characters it does not take are left out one part at a time, and the order gets a
 * comment with the values as quoted (Observer\AgreedOrderAddressComment). The delivery address is
 * not checked by Magento and stays as quoted.
 *
 * @package TackQuote_Quotes
 */

declare(strict_types=1);

namespace TackQuote\Quotes\Model\PricedOrder;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Phrase;
use Magento\Framework\Validator\Exception as ValidatorException;
use Magento\Quote\Api\Data\AddressInterface;
use Magento\Quote\Model\CustomerManagement;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Address;
use Magento\Store\Model\ScopeInterface;
use TackQuote\Quotes\Api\Data\PricedOrderInterface;

class AddressFiller
{
    /** On the cart: the values as quoted that were changed for Magento, by part. In memory only. */
    public const AS_QUOTED = 'tackquote_address_as_quoted';

    /** On the cart: the parts nobody gave, by address (`billing`, `shipping`). In memory only. */
    public const MISSING_PARTS = 'tackquote_address_missing_parts';

    /** The parts that get "Not provided" or "-", in the order of an address. */
    private const PARTS = ['firstname', 'lastname', 'street', 'city', 'postcode', 'telephone'];

    private const MISSING = 'Not provided';

    private const NO_PHONE = '-';

    private const ORIGIN = 'shipping/origin/';

    /**
     * @var ScopeConfigInterface
     */
    private $scopeConfig;

    /**
     * @var CustomerManagement
     */
    private $customerManagement;

    /**
     * @var PlainAddress
     */
    private $plain;

    /**
     * @param ScopeConfigInterface $scopeConfig
     * @param CustomerManagement $customerManagement
     * @param PlainAddress $plain
     */
    public function __construct(
        ScopeConfigInterface $scopeConfig,
        CustomerManagement $customerManagement,
        PlainAddress $plain
    ) {
        $this->scopeConfig = $scopeConfig;
        $this->customerManagement = $customerManagement;
        $this->plain = $plain;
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
        $missing = array_filter([
            'billing' => $this->missing($cart->getBillingAddress()),
            'shipping' => $this->missing($cart->getShippingAddress()),
        ]);
        if ($missing !== []) {
            $cart->setData(self::MISSING_PARTS, $missing);
        }
        $this->accept($cart);
    }

    /**
     * The parts of a written address that nobody gave.
     *
     * @param Address $address
     * @return string[]
     */
    private function missing(Address $address): array
    {
        return array_values(array_filter(self::PARTS, function (string $part) use ($address): bool {
            return $this->value($address, $part) === ($part === 'telephone' ? self::NO_PHONE : self::MISSING);
        }));
    }

    /**
     * Ask Magento for its answer to the billing address, and leave out what it does not take.
     *
     * @param Quote $cart
     * @return void
     * @throws Refused
     */
    private function accept(Quote $cart): void
    {
        $address = $cart->getBillingAddress();
        $quoted = [];
        foreach ($this->plain->fields() as $field) {
            if ($this->isTaken($cart)) {
                break;
            }
            $value = $this->value($address, $field);
            $plain = $this->plain->of($field, $value);
            if ($plain !== $value) {
                $quoted[$field] = $value;
                $this->put($address, $field, $plain);
            }
        }
        if (!$this->isTaken($cart)) {
            throw new Refused('address', null, $this->wrong($cart));
        }
        foreach ($quoted as $field => $value) {
            // It may not have been this part that Magento did not take.
            $plain = $this->value($address, $field);
            $this->put($address, $field, $value);
            if ($this->isTaken($cart)) {
                unset($quoted[$field]);
            } else {
                $this->put($address, $field, $plain);
            }
        }
        if ($quoted !== []) {
            $cart->setData(self::AS_QUOTED, $quoted);
        }
    }

    /**
     * Whether Magento's own check at the moment of placing lets this cart through.
     *
     * @param Quote $cart
     * @return bool
     */
    private function isTaken(Quote $cart): bool
    {
        try {
            $this->customerManagement->validateAddresses($cart);
        } catch (ValidatorException $e) {
            return false;
        }

        return true;
    }

    /**
     * The part without which Magento would take the address, or '' when it is not a single one.
     *
     * @param Quote $cart
     * @return string
     */
    private function wrong(Quote $cart): string
    {
        $address = $cart->getBillingAddress();
        foreach ($this->plain->fields() as $field) {
            $value = $this->value($address, $field);
            $this->put($address, $field, $field === 'telephone' ? self::NO_PHONE : self::MISSING);
            $isIt = $this->isTaken($cart);
            $this->put($address, $field, $value);
            if ($isIt) {
                return $field;
            }
        }

        return '';
    }

    /**
     * One part of an address as text; the street with its lines under each other.
     *
     * @param Address $address
     * @param string $field
     * @return string
     */
    private function value(Address $address, string $field): string
    {
        $value = $address->getData($field);

        return is_array($value) ? implode("\n", $value) : (string) $value;
    }

    /**
     * Write one part of an address.
     *
     * @param Address $address
     * @param string $field
     * @param string $value
     * @return void
     */
    private function put(Address $address, string $field, string $value): void
    {
        if ($field === 'street') {
            $address->setStreet(explode("\n", $value));

            return;
        }
        $address->setData($field, $value);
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
            'telephone' => $this->named($given ? $given->getTelephone() : null, self::NO_PHONE),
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
        $errors = $target->validate();
        if ($errors !== true) {
            throw new Refused('address', null, $this->required((array) $errors));
        }
    }

    /**
     * The first part Magento's check of a complete address names.
     *
     * @param array $errors Phrases with the code of the part as `fieldName`.
     * @return string
     */
    private function required(array $errors): string
    {
        foreach ($errors as $error) {
            $field = $error instanceof Phrase ? $error->getArguments()['fieldName'] ?? null : null;
            if (is_string($field) && preg_match('/^[a-zA-Z]{1,30}$/', $field) === 1) {
                return $field;
            }
        }

        return '';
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
     * The first value that says something, else "Not provided".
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
