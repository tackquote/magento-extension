<?php
/**
 * The three grid endpoints: who may ask, how often, and which products.
 *
 * @package TackQuote_Quotes
 */

declare(strict_types=1);

namespace TackQuote\Quotes\Test\Unit\Controller\Grid;

use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\CsrfAwareActionInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\Json as JsonResult;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\TestCase;
use TackQuote\Quotes\Controller\Grid\Add;
use TackQuote\Quotes\Controller\Grid\Check;
use TackQuote\Quotes\Controller\Grid\Context;
use TackQuote\Quotes\Controller\Grid\Show;
use TackQuote\Quotes\Model\OptionGrid\CartAdder;
use TackQuote\Quotes\Model\OptionGrid\GridConfig;
use TackQuote\Quotes\Model\OptionGrid\GridService;
use TackQuote\Quotes\Model\SubmissionThrottle;

class GridControllersTest extends TestCase
{
    /** @var array Buckets over their limit. */
    private $over = [];

    /** @var array<string, array> Bucket => [max, window]. */
    private $counted = [];

    /** @var array Status, headers and data of the answer. */
    private $sent = [];

    /** @var array */
    private $is = [];

    /** @var array Calls of the service. */
    private $did = [];

    protected function setUp(): void
    {
        $this->is = ['enabled' => true, 'possible' => true, 'visible' => true, 'sites' => ['1'], 'exists' => true,
            'asks' => false, 'answer' => ['ok' => 1], 'lines' => [11 => 2], 'id' => '9'];
    }

    private function ask(string $class): array
    {
        $product = $this->createMock(Product::class);
        $product->method('isVisibleInSiteVisibility')->willReturn($this->is['visible']);
        $product->method('getWebsiteIds')->willReturn($this->is['sites']);
        $repository = $this->createMock(ProductRepositoryInterface::class);
        $repository->method('getById')->willReturnCallback(function () use ($product) {
            if (!$this->is['exists']) {
                throw new NoSuchEntityException();
            }

            return $product;
        });
        $request = $this->createMock(RequestInterface::class);
        $request->method('getParam')->willReturnCallback(fn ($name) => $name === 'product_id' ? $this->is['id'] : '');
        $store = $this->createMock(Store::class);
        $store->method('getId')->willReturn(1);
        $store->method('getWebsiteId')->willReturn('1');
        $stores = $this->createMock(StoreManagerInterface::class);
        $stores->method('getStore')->willReturn($store);
        $grid = $this->createMock(GridConfig::class);
        $grid->method('isEnabled')->willReturn($this->is['enabled']);
        $grid->method('possible')->willReturn($this->is['possible']);
        $service = $this->createMock(GridService::class);
        $service->method('parseLines')->willReturn($this->is['lines']);
        $service->method('asksOnCheck')->willReturn($this->is['asks']);
        $adder = $this->createMock(CartAdder::class);
        foreach ([[$service, 'describe'], [$service, 'evaluate'], [$adder, 'add']] as [$mock, $method]) {
            $mock->method($method)->willReturnCallback(function () use ($method) {
                $this->did[] = $method;

                return $this->is['answer'];
            });
        }
        $throttle = $this->createMock(SubmissionThrottle::class);
        $throttle->method('isExceededFor')->willReturnCallback(function ($bucket, $max, $window): bool {
            $this->counted[$bucket] = [$max, $window];

            return in_array($bucket, $this->over, true);
        });
        $result = $this->createMock(JsonResult::class);
        foreach (['setHeader', 'setHttpResponseCode', 'setData'] as $method) {
            $result->method($method)->willReturnCallback(function (...$args) use ($method, $result) {
                $this->sent[$method] = $args;

                return $result;
            });
        }
        $factory = $this->createMock(JsonFactory::class);
        $factory->method('create')->willReturn($result);

        $context = new Context($request, $factory, $stores, $repository, $grid, $service, $throttle);
        $action = new $class($context, $class === Add::class ? $adder : $service);
        self::assertInstanceOf(HttpPostActionInterface::class, $action, 'POST only');
        self::assertNotInstanceOf(CsrfAwareActionInterface::class, $action, 'Magento checks the form key');
        $action->execute();
        self::assertSame(['Cache-Control', 'no-store, private', true], $this->sent['setHeader']);

        return [$this->sent['setHttpResponseCode'][0], $this->sent['setData'][0]];
    }

    public function testEachAnswers(): void
    {
        foreach ([Show::class => 'describe', Check::class => 'evaluate', Add::class => 'add'] as $class => $method) {
            $this->did = [];
            self::assertSame([200, ['ok' => 1]], $this->ask($class));
            self::assertSame([$method], $this->did);
        }
        self::assertSame(['gridshow' => [60, 300], 'gridcheck' => [300, 300], 'gridadd' => [30, 300]], $this->counted);
    }

    /**
     * @dataProvider refusedProducts
     */
    public function testAProductThePageCouldNotShowIsNotServed(array $is): void
    {
        $this->is = $is + $this->is;

        self::assertSame([200, ['status' => 'none']], $this->ask(Show::class));
        self::assertSame([503, ['code' => 'grid_unavailable']], $this->ask(Check::class));
        self::assertSame([503, ['code' => 'grid_unavailable']], $this->ask(Add::class));
        self::assertSame([], $this->did);
    }

    public static function refusedProducts(): array
    {
        return [
            'grid switched off' => [['enabled' => false]],
            'product switched off' => [['possible' => false]],
            'not visible on its own' => [['visible' => false]],
            'on another website' => [['sites' => ['2']]],
            'deleted' => [['exists' => false]],
            'no id' => [['id' => 'x']],
        ];
    }

    public function testTooManyRequestsAreRefusedBeforeAnyWork(): void
    {
        $this->over = ['gridshow', 'gridcheck', 'gridadd'];
        foreach ([Show::class, Check::class, Add::class] as $class) {
            self::assertSame([429, ['code' => 'rate_limited']], $this->ask($class));
        }
        self::assertSame([], $this->did);
    }

    public function testChecksThatAskTackQuoteHaveALowerLimit(): void
    {
        $this->over = ['gridpriced'];
        self::assertSame(200, $this->ask(Check::class)[0], 'a visitor\'s check asks nothing');
        self::assertArrayNotHasKey('gridpriced', $this->counted);

        $this->is['asks'] = true;
        self::assertSame(429, $this->ask(Check::class)[0]);
        self::assertSame([120, 300], $this->counted['gridpriced']);

        $this->is['lines'] = [];
        self::assertSame(200, $this->ask(Check::class)[0], 'reading the cart asks nothing');
    }

    public function testAnAddWithNothingOrTooMuchAddsNothing(): void
    {
        foreach ([[], array_fill(1, GridService::MAX_LINES + 1, 1)] as $lines) {
            $this->is['lines'] = $lines;
            self::assertSame(503, $this->ask(Add::class)[0]);
        }
        self::assertSame([], $this->did);
    }
}
