<?php
/**
 * Whose price the grid shows: never one the cart would not charge.
 *
 * @package TackQuote_Quotes
 */

declare(strict_types=1);

namespace TackQuote\Quotes\Test\Unit\Model\OptionGrid;

use Magento\Catalog\Helper\Data as CatalogHelper;
use Magento\Customer\Model\Session as CustomerSession;
use Magento\Framework\Pricing\PriceCurrencyInterface;
use Magento\Store\Model\Store;
use TackQuote\Quotes\Model\Config;
use TackQuote\Quotes\Model\Enforce\Eligibility;
use TackQuote\Quotes\Model\Enforce\PriceEnforcementSwitch;
use TackQuote\Quotes\Model\Enforce\PriceResolver;
use TackQuote\Quotes\Model\OptionGrid\GridConfig;
use TackQuote\Quotes\Model\OptionGrid\Pricing;
use TackQuote\Quotes\Model\QuoteOnlyMode;

class PricingTest extends GridTestCase
{
    /** @var array Last arguments of the tax helper. */
    private $taxed = [];

    private function pricing(array $is = []): Pricing
    {
        $is += ['in' => true, 'visitors' => true, 'hidden' => false, 'only' => false,
            'switch' => true, 'buyer' => true, 'together' => true];
        $this->config = ['tackquote_quotes/option_grid/visitor_prices' => $is['visitors'] ? '1' : '0'];

        $session = $this->createMock(CustomerSession::class);
        $session->method('isLoggedIn')->willReturn($is['in']);
        $session->method('getCustomerGroupId')->willReturn(2);
        $mode = $this->createMock(QuoteOnlyMode::class);
        $mode->method('shouldHidePrices')->willReturn($is['hidden']);
        $mode->method('appliesToProduct')->willReturn($is['only']);
        $switch = $this->createMock(PriceEnforcementSwitch::class);
        $switch->method('isOn')->willReturn($is['switch']);
        $eligibility = $this->createMock(Eligibility::class);
        $eligibility->method('buyer')->willReturn($is['buyer'] ? ['email' => 'buyer@example.test'] : null);
        $resolver = $this->createMock(PriceResolver::class);
        $resolver->method('countsTogether')->willReturn($is['together']);
        $currency = $this->createMock(PriceCurrencyInterface::class);
        $currency->method('round')->willReturnCallback(static fn ($price) => round((float) $price, 2));
        $currency->method('convertAndRound')->willReturnCallback(static fn ($price) => round($price * 2, 2));
        $helper = $this->createMock(CatalogHelper::class);
        $helper->method('getTaxPrice')->willReturnCallback(function (...$args) {
            $this->taxed = $args;

            return round($args[1] * 1.1, 2);
        });

        return new Pricing(
            $session,
            new GridConfig($this->scopeConfig(), $this->createMock(Config::class)),
            $mode,
            $switch,
            $eligibility,
            $resolver,
            $currency,
            $helper
        );
    }

    public function testVisitorsSeePricesUnlessTheSellerSwitchedThemOff(): void
    {
        self::assertTrue($this->pricing(['in' => false])->isShown($this->hoodie(), 1));
        self::assertFalse($this->pricing(['in' => false, 'visitors' => false])->isShown($this->hoodie(), 1));
        self::assertTrue($this->pricing(['visitors' => false])->isShown($this->hoodie(), 1));
    }

    public function testAHiddenPriceStaysHidden(): void
    {
        self::assertFalse($this->pricing(['hidden' => true])->isShown($this->hoodie(), 1));
        self::assertFalse($this->pricing()->isShown($this->hoodie(['can_show_price' => false]), 1));
    }

    /**
     * @dataProvider notCharged
     */
    public function testAnAccountPriceIsAskedForOnlyWhenTheCartChargesIt(array $is): void
    {
        self::assertSame('', $this->pricing($is)->chargedBuyer($this->hoodie(), $this->quote(), 1));
    }

    public static function notCharged(): array
    {
        return [
            'enforcement off' => [['switch' => false]],
            'not a buyer' => [['buyer' => false]],
            'the server cannot price the options together' => [['together' => false]],
            'prices hidden' => [['hidden' => true]],
            'the product is quote-only' => [['only' => true]],
        ];
    }

    public function testTheBuyerTheCartChargesIsNamed(): void
    {
        self::assertSame(
            'buyer@example.test',
            $this->pricing()->chargedBuyer($this->hoodie(), $this->quote(), 1)
        );
    }

    public function testTheStoresPriceIsTheCartLinesConvertedRoundedAndTaxedAsShown(): void
    {
        $store = $this->createMock(Store::class);
        $child = $this->child(['id' => 11, 'price' => 10.333]);
        $child->expects(self::once())->method('setCustomerGroupId')->with(2);

        self::assertSame(22.74, $this->pricing()->unit($child, null, 1, $store), '10.333 x 2 = 20.67, with tax');
        self::assertNull($this->taxed[7], 'as the catalog is entered');
        self::assertSame(
            19.8,
            $this->pricing()->unit($this->child(['id' => 11, 'price' => 10.0]), null, 10, $store),
            'the store tier price of a line of 10'
        );
        self::assertNull($this->pricing()->unit($this->child(['id' => 11, 'price' => null]), null, 1, $store));
    }

    public function testAnAccountPriceIsNetAndInTheShoppersCurrencyAlready(): void
    {
        $store = $this->createMock(Store::class);

        self::assertSame(8.25, $this->pricing()->unit($this->child(['id' => 11]), 7.499, 1, $store));
        self::assertFalse($this->taxed[7]);
    }
}
