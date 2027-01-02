<?php
/**
 * The free delivery line exists only while TackQuote places an accepted quote.
 *
 * Mutation proof (Model/Carrier/AgreedShipping.php):
 *   S1 collectRates(): drop the isOn() check         -> testAShopperIsNeverOfferedIt
 *   S2 getAllowedMethods(): drop the isOn() check    -> testTheAdminListsLeaveItOut
 *
 * @package TackQuote_Quotes
 */

declare(strict_types=1);

namespace TackQuote\Quotes\Test\Unit\Model\Carrier;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Quote\Model\Quote\Address\RateRequest;
use Magento\Quote\Model\Quote\Address\RateResult\ErrorFactory;
use Magento\Quote\Model\Quote\Address\RateResult\Method;
use Magento\Quote\Model\Quote\Address\RateResult\MethodFactory;
use Magento\Shipping\Model\Rate\Result;
use Magento\Shipping\Model\Rate\ResultFactory;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use TackQuote\Quotes\Model\Carrier\AgreedShipping;
use TackQuote\Quotes\Model\PricedOrder\Placing;

/**
 * @covers \TackQuote\Quotes\Model\Carrier\AgreedShipping
 */
class AgreedShippingTest extends TestCase
{
    /** @var Method[] */
    private $offered = [];

    private function carrier(Placing $placing): AgreedShipping
    {
        $method = $this->getMockBuilder(Method::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['setPrice'])
            ->getMock();
        $method->method('setPrice')->willReturnCallback(static function ($price) use ($method) {
            return $method->setData('price', $price);
        });
        $methods = $this->getMockBuilder(MethodFactory::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['create'])
            ->getMock();
        $methods->method('create')->willReturn($method);
        $result = $this->createMock(Result::class);
        $result->method('append')->willReturnCallback(function ($rate) use ($result) {
            $this->offered[] = $rate;

            return $result;
        });
        $results = $this->getMockBuilder(ResultFactory::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['create'])
            ->getMock();
        $results->method('create')->willReturn($result);
        $errors = $this->getMockBuilder(ErrorFactory::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['create'])
            ->getMock();

        return new AgreedShipping(
            $this->createMock(ScopeConfigInterface::class),
            $errors,
            $this->createMock(LoggerInterface::class),
            $results,
            $methods,
            $placing
        );
    }

    public function testAShopperIsNeverOfferedIt(): void
    {
        self::assertFalse($this->carrier(new Placing())->collectRates($this->createMock(RateRequest::class)));
        self::assertSame([], $this->offered);
    }

    public function testTheAdminListsLeaveItOut(): void
    {
        $placing = new Placing();
        $carrier = $this->carrier($placing);

        self::assertSame([], $carrier->getAllowedMethods());
        $placing->start();
        self::assertSame(['agreed'], array_keys($carrier->getAllowedMethods()));
    }

    public function testAnAcceptedQuoteIsDeliveredAtNoCharge(): void
    {
        $placing = new Placing();
        $placing->start();
        $this->carrier($placing)->collectRates($this->createMock(RateRequest::class));

        self::assertCount(1, $this->offered);
        self::assertSame('tackquote', $this->offered[0]->getData('carrier'));
        self::assertSame('agreed', $this->offered[0]->getData('method'));
        self::assertSame(0, $this->offered[0]->getData('price'));
    }
}
