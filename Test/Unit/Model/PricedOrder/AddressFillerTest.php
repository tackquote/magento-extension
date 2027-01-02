<?php
/**
 * The order ships where the quote says; what nobody said is visibly missing, never invented.
 *
 * Mutation proof (Model/PricedOrder/AddressFiller.php):
 *   F1 write(): drop the validate() check       -> testAnAddressMagentoRefusesIsARefusal
 *   F2 fill(): drop `?? $billing`               -> testTheBillingAddressIsUsedForDelivery
 *   F3 region(): answer null                    -> testTheStateIsMagentosOwnRegion
 *   F4 fill(): drop accept()                    -> testWhatMagentoDoesNotTakeIsLeftOut
 *   F5 MISSING: 'N/A' again                     -> testWithoutAnAddressTheStoresOriginIsUsedAndTheRestIsMissing
 *   F6 accept(): keep every change              -> testWhatMagentoDoesNotTakeIsLeftOut (name)
 *   F7 accept(): drop setData(AS_QUOTED)        -> testWhatMagentoDoesNotTakeIsLeftOut
 *   F8 wrong(): answer ''                       -> testAValueThatCannotBeKeptIsARefusalThatNamesThePart
 *   F11 fill(): drop setData(MISSING_PARTS)     -> testWhatTheQuoteDoesNotHaveIsNamed
 *   F12 missing(): drop a part of PARTS         -> testWhatTheQuoteDoesNotHaveIsNamed
 * and Model/PricedOrder/PlainAddress.php:
 *   F9 PHONE_DIGITS: 99                         -> ... (two numbers in one)
 *   F10 phone(): drop `$isPart ||`              -> ... (a word inside)
 *
 * @package TackQuote_Quotes
 */

declare(strict_types=1);

namespace TackQuote\Quotes\Test\Unit\Model\PricedOrder;

use Magento\Directory\Model\Country;
use Magento\Directory\Model\Region;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Phrase;
use Magento\Framework\Validator\Exception as ValidatorException;
use Magento\Quote\Api\Data\AddressInterface;
use Magento\Quote\Model\CustomerManagement;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Address;
use PHPUnit\Framework\TestCase;
use TackQuote\Quotes\Model\PricedOrder\AddressFiller;
use TackQuote\Quotes\Model\PricedOrder\Order;
use TackQuote\Quotes\Model\PricedOrder\PlainAddress;
use TackQuote\Quotes\Model\PricedOrder\Refused;

/**
 * @covers \TackQuote\Quotes\Model\PricedOrder\AddressFiller
 */
class AddressFillerTest extends TestCase
{
    /** @var bool */
    private $valid = true;

    /** @var mixed What the filler left on the cart for the order comment. */
    private $asQuoted;

    /** @var mixed The parts the filler says nobody gave, by address. */
    private $missing;

    /** @var string A part this store never takes. */
    private $never = '';

    private function target(): Address
    {
        $regions = [];
        foreach ([[12, 'CA', 'California'], [43, 'NY', 'New York']] as [$id, $code, $name]) {
            $region = $this->getMockBuilder(Region::class)
                ->disableOriginalConstructor()
                ->onlyMethods(['getId', 'getName'])
                ->getMock();
            $region->method('getId')->willReturn($id);
            $region->method('getName')->willReturn($name);
            $region->setData(['code' => $code, 'default_name' => $name]);
            $regions[] = $region;
        }
        $country = $this->createMock(Country::class);
        $country->method('getRegionCollection')->willReturn(new \ArrayIterator($regions));
        $target = $this->getMockBuilder(Address::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['validate', 'getCountryModel', 'setStreet', 'getCountryId'])
            ->getMock();
        $target->method('validate')->willReturnCallback(function () {
            return $this->valid ? true : [
                new Phrase('"%fieldName" is required. Enter and try again.', ['fieldName' => 'regionId']),
            ];
        });
        $target->method('getCountryModel')->willReturn($country);
        $target->method('getCountryId')->willReturnCallback(static function () use ($target) {
            return $target->getData('country_id');
        });
        $target->method('setStreet')->willReturnCallback(static function ($street) use ($target) {
            return $target->setData('street', $street);
        });

        return $target;
    }

    private function given(array $over = []): AddressInterface
    {
        $values = $over + [
            'getCountryId' => 'us',
            'getRegion' => 'ny',
            'getCity' => 'Albany',
            'getPostcode' => '12207',
            'getStreet' => ['1 Main St', ''],
            'getFirstname' => null,
            'getLastname' => null,
            'getTelephone' => '555 0100',
            'getCompany' => 'Buyer Inc',
        ];
        $address = $this->createMock(AddressInterface::class);
        foreach ($values as $method => $value) {
            $address->method($method)->willReturn($value);
        }

        return $address;
    }

    /**
     * Magento's check at the moment of placing, with Magento's own rules for each part.
     */
    private function magento(): CustomerManagement
    {
        $magento = $this->createMock(CustomerManagement::class);
        $magento->method('validateAddresses')->willReturnCallback(function (Quote $cart): void {
            $billing = $cart->getBillingAddress();
            $customer = new \Magento\Framework\DataObject($billing->getData());
            foreach (['City', 'Telephone', 'Name', 'Street'] as $part) {
                $class = 'Magento\\Customer\\Model\\Validator\\' . $part;
                $arguments = (new \ReflectionClass($class))->getConstructor()
                    ? [new \Magento\Customer\Model\Validator\Pattern\NameValidator()] : [];
                $validator = new $class(...($part === 'Name' ? $arguments : []));
                $subject = $this->getMockBuilder(\Magento\Customer\Model\Customer::class)
                    ->disableOriginalConstructor()
                    ->addMethods(['getCity', 'getTelephone', 'getFirstname', 'getLastname', 'getMiddlename',
                        'getStreet'])
                    ->getMock();
                foreach (['city', 'telephone', 'firstname', 'lastname'] as $field) {
                    $subject->method('get' . ucfirst($field))->willReturn($customer->getData($field));
                }
                $subject->method('getStreet')->willReturn((array) $customer->getData('street'));
                if (!$validator->isValid($subject)) {
                    throw new ValidatorException(null, null, $validator->getMessages());
                }
            }
            if ($this->never !== '' && !in_array($customer->getData($this->never), ['-', 'Not provided'], true)) {
                throw new ValidatorException(null, null, [['no']]);
            }
        });

        return $magento;
    }

    /**
     * @return Address[] Billing, then shipping.
     */
    private function fill(array $addresses, bool $virtual = false): array
    {
        $config = $this->createMock(ScopeConfigInterface::class);
        $config->method('getValue')->willReturnCallback(static function (string $path) {
            return ['shipping/origin/country_id' => 'US', 'shipping/origin/region_id' => '12',
                'shipping/origin/postcode' => '90034'][$path] ?? null;
        });
        $cart = $this->createMock(Quote::class);
        $billing = $this->target();
        $shipping = $this->target();
        $cart->method('getBillingAddress')->willReturn($billing);
        $cart->method('getShippingAddress')->willReturn($shipping);
        $cart->method('isVirtual')->willReturn($virtual);
        $cart->method('setData')->willReturnCallback(function ($key, $value) use ($cart) {
            if ($key === AddressFiller::MISSING_PARTS) {
                $this->missing = $value;
            } else {
                self::assertSame(AddressFiller::AS_QUOTED, $key);
                $this->asQuoted = $value;
            }

            return $cart;
        });
        $order = new Order($addresses + ['email' => 'b@example.test', 'first_name' => 'Ann', 'last_name' => 'Buyer']);
        (new AddressFiller($config, $this->magento(), new PlainAddress()))->fill($cart, $order);

        return [$billing, $shipping];
    }

    public function testTheStateIsMagentosOwnRegion(): void
    {
        [, $shipping] = $this->fill(['shipping_address' => $this->given()]);

        self::assertSame('US', $shipping->getData('country_id'));
        self::assertSame(43, $shipping->getData('region_id'));
        self::assertSame('New York', $shipping->getData('region'));
        self::assertSame('1 Main St', $shipping->getData('street'));
        self::assertSame('Ann', $shipping->getData('firstname'), 'the buyer, when the address names nobody');
        self::assertSame('Buyer Inc', $shipping->getData('company'));
    }

    public function testTheBillingAddressIsUsedForDelivery(): void
    {
        [$billing, $shipping] = $this->fill(['billing_address' => $this->given(['getCity' => 'Utica'])]);

        self::assertSame('Utica', $billing->getData('city'));
        self::assertSame('Utica', $shipping->getData('city'));
    }

    public function testWithoutAnAddressTheStoresOriginIsUsedAndTheRestIsMissing(): void
    {
        [$billing] = $this->fill([]);

        self::assertSame('US', $billing->getData('country_id'));
        self::assertSame(12, $billing->getData('region_id'));
        self::assertSame('90034', $billing->getData('postcode'));
        self::assertSame(['Not provided'], (array) $billing->getData('street'));
        self::assertSame('Not provided', $billing->getData('city'));
        self::assertSame('-', $billing->getData('telephone'));
    }

    public function testWhatTheQuoteDoesNotHaveIsNamed(): void
    {
        $nothing = ['getCity' => '', 'getStreet' => ['', ' '], 'getPostcode' => null, 'getTelephone' => null];
        $this->fill([
            'shipping_address' => $this->given(['getCity' => ' ']),
            'billing_address' => $this->given($nothing),
            'first_name' => null,
            'last_name' => '',
        ]);
        self::assertSame(
            [
                'billing' => ['firstname', 'lastname', 'street', 'city', 'postcode', 'telephone'],
                'shipping' => ['firstname', 'lastname', 'city'],
            ],
            $this->missing
        );

        $this->fill([]);
        self::assertSame(['street', 'city', 'telephone'], $this->missing['billing']);

        $this->missing = null;
        $this->fill(['billing_address' => $this->given(['getCity' => 'St. Louis'])]);
        self::assertNull($this->missing);
        $this->fill(['billing_address' => $this->given(['getTelephone' => ''])], true);
        self::assertSame(['billing' => ['telephone']], $this->missing);
    }

    public function testNoDeliveryAddressForAnOrderWithNothingToDeliver(): void
    {
        [$billing, $shipping] = $this->fill(['billing_address' => $this->given()], true);

        self::assertSame('Albany', $billing->getData('city'));
        self::assertNull($shipping->getData('city'));
    }

    public function testAnAddressMagentoRefusesIsARefusal(): void
    {
        $this->valid = false;
        $this->expectException(Refused::class);
        $this->expectExceptionMessage('address');

        $this->fill(['billing_address' => $this->given()]);
    }

    public function testTheIncompletePartIsNamed(): void
    {
        $this->valid = false;
        try {
            $this->fill(['billing_address' => $this->given()]);
            self::fail('no refusal');
        } catch (Refused $e) {
            self::assertSame('regionId', $e->getField());
        }
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string, 3: string}>
     */
    public static function punctuation(): array
    {
        return [
            'St. Louis' => ['getCity', 'city', 'St. Louis', 'St Louis'],
            'no space' => ['getCity', 'city', 'St.Louis', 'St Louis'],
            'D.C.' => ['getCity', 'city', 'Washington, D.C.', 'Washington DC'],
            'with a state' => ['getCity', 'city', 'Portland, OR', 'Portland OR'],
            'curly apostrophe' => ['getCity', 'city', "L\u{2019}Aquila", "L'Aquila"],
            'accents stay' => ['getCity', 'city', "Saint-J\u{e9}r\u{f4}me, QC", "Saint-J\u{e9}r\u{f4}me QC"],
            'dots' => ['getTelephone', 'telephone', '512.555.0111', '5125550111'],
            'extension' => ['getTelephone', 'telephone', '+1 (512) 555-0111 ext. 5', '+15125550111'],
            'x extension' => ['getTelephone', 'telephone', '512-555-0111x5', '5125550111'],
            'area code with a slash' => ['getTelephone', 'telephone', '030/1234567', '0301234567'],
            'two numbers' => ['getTelephone', 'telephone', '512.555.0111 / 512.555.0112', '5125550111'],
            'word before' => ['getTelephone', 'telephone', 'Tel: 512 555 0111', '5125550111'],
            'name' => ['getFirstname', 'firstname', 'Ann (Buying)', 'Ann Buying'],
        ];
    }

    /**
     * @dataProvider punctuation
     */
    public function testWhatMagentoDoesNotTakeIsLeftOut(string $from, string $part, string $quoted, string $plain): void
    {
        [$billing, $shipping] = $this->fill(['billing_address' => $this->given([$from => $quoted])]);

        self::assertSame($plain, $billing->getData($part));
        self::assertSame($quoted, $shipping->getData($part), 'Magento does not check where it ships to');
        self::assertSame([$part => $quoted], $this->asQuoted);
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    public static function good(): array
    {
        return [
            'phone' => ['getTelephone', 'telephone', '+1 (512) 555-0111'],
            'city' => ['getCity', 'city', "Coeur d'Alene"],
            'street' => ['getCompany', 'company', 'A & B, Inc.'],
        ];
    }

    /**
     * @dataProvider good
     */
    public function testWhatMagentoTakesIsNotTouched(string $from, string $part, string $value): void
    {
        [$billing] = $this->fill(['billing_address' => $this->given([$from => $value])]);

        self::assertSame($value, $billing->getData($part));
        self::assertNull($this->asQuoted);
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    public static function unusable(): array
    {
        return [
            'city of digits' => ['getCity', 'city', '12345 1'],
            'two numbers in one' => ['getTelephone', 'telephone', '512 555 0111 512 555 0112'],
            'a word inside' => ['getTelephone', 'telephone', '1-800-FLOWERS'],
            'a number in words' => ['getTelephone', 'telephone', 'ask + for Ann'],
        ];
    }

    /**
     * @dataProvider unusable
     */
    public function testAValueThatCannotBeKeptIsARefusalThatNamesThePart(
        string $from,
        string $part,
        string $value
    ): void {
        try {
            $this->fill(['billing_address' => $this->given([$from => $value])]);
            self::fail('no refusal');
        } catch (Refused $e) {
            self::assertSame('address', $e->getReason());
            self::assertSame($part, $e->getField());
            self::assertStringNotContainsString($value, $e->forLog());
        }
    }

    public function testARefusalOfAPartWeDoNotLookAtNamesNone(): void
    {
        $this->never = 'postcode';
        try {
            $this->fill(['billing_address' => $this->given()]);
            self::fail('no refusal');
        } catch (Refused $e) {
            self::assertSame('address', $e->getReason());
            self::assertSame('', $e->getField());
        }
    }
}
