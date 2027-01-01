<?php
/**
 * The order ships where the quote says; what nobody said is visibly missing, never invented.
 *
 * Mutation proof (Model/PricedOrder/AddressFiller.php):
 *   F1 write(): drop the validate() check       -> testAnAddressMagentoRefusesIsARefusal
 *   F2 fill(): drop `?? $billing`               -> testTheBillingAddressIsUsedForDelivery
 *   F3 region(): answer null                    -> testTheStateIsMagentosOwnRegion
 *
 * @package TackQuote_Quotes
 */

declare(strict_types=1);

namespace TackQuote\Quotes\Test\Unit\Model\PricedOrder;

use Magento\Directory\Model\Country;
use Magento\Directory\Model\Region;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Quote\Api\Data\AddressInterface;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Address;
use PHPUnit\Framework\TestCase;
use TackQuote\Quotes\Model\PricedOrder\AddressFiller;
use TackQuote\Quotes\Model\PricedOrder\Order;
use TackQuote\Quotes\Model\PricedOrder\Refused;

/**
 * @covers \TackQuote\Quotes\Model\PricedOrder\AddressFiller
 */
class AddressFillerTest extends TestCase
{
    /** @var bool */
    private $valid = true;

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
            return $this->valid ? true : ['"regionId" is required.'];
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
        $order = new Order($addresses + ['email' => 'b@example.test', 'first_name' => 'Ann', 'last_name' => 'Buyer']);
        (new AddressFiller($config))->fill($cart, $order);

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
        self::assertSame('N/A', $billing->getData('street'));
        self::assertSame('N/A', $billing->getData('city'));
        self::assertSame('N/A', $billing->getData('telephone'));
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
}
