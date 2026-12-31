<?php
/**
 * The whole cart priced in one call, a product's options counting together: which route is
 * used, what is sent, what may be charged, and what happens when the server cannot answer.
 *
 * @package TackQuote_Quotes
 */

declare(strict_types=1);

namespace TackQuote\Quotes\Test\Unit\Model\Enforce;

use Magento\Framework\App\CacheInterface;
use Magento\Framework\Serialize\Serializer\Json;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use TackQuote\Quotes\Model\Api\StorefrontClient;
use TackQuote\Quotes\Model\Enforce\AnswerMapper;
use TackQuote\Quotes\Model\Enforce\PriceResolver;
use TackQuote\Quotes\Model\ServerCapabilities;

/**
 * @covers \TackQuote\Quotes\Model\Enforce\PriceResolver
 * @covers \TackQuote\Quotes\Model\Enforce\AnswerMapper
 */
class CartPricingTest extends TestCase
{
    private const BUYER = ['storeId' => 2, 'customerId' => 7, 'email' => 'buyer@example.test', 'currency' => 'USD'];

    /** @var StorefrontClient&MockObject */
    private $client;

    /** @var ServerCapabilities&MockObject */
    private $capabilities;

    /** @var array<string, string> */
    private $cacheData = [];

    /** @var bool What the ping lists. */
    private $listed = true;

    /** @var array<int, array> cartPricing() calls. */
    private $asked = [];

    /** @var array */
    private $answer;

    protected function setUp(): void
    {
        $this->answer = ['ok' => true, 'status' => 200, 'data' => ['buyerMatched' => true, 'items' => [
            ['sku' => 'TEE-S', 'quantity' => 6, 'unitPrice' => 7.5, 'source' => 'price_book', 'accountPrice' => true],
            ['sku' => '1002', 'quantity' => 6, 'unitPrice' => 8, 'source' => 'pricing_rule', 'accountPrice' => true],
            ['sku' => 'MUG', 'quantity' => 1, 'unitPrice' => 3, 'source' => 'catalog'],
            ['sku' => 'PEN', 'quantity' => 1, 'unitPrice' => null, 'source' => 'unpriced', 'accountPrice' => true],
        ]]];
        $this->client = $this->createMock(StorefrontClient::class);
        $this->client->method('cartPricing')->willReturnCallback(function (...$call): array {
            $this->asked[] = $call;

            return $this->answer;
        });
        $this->capabilities = $this->createMock(ServerCapabilities::class);
        $this->capabilities->method('supports')->willReturnCallback(function (string $capability): bool {
            self::assertSame('cart_option_prices', $capability);

            return $this->listed;
        });
    }

    private function resolver(): PriceResolver
    {
        $cache = $this->createMock(CacheInterface::class);
        $cache->method('load')->willReturnCallback(fn ($id) => $this->cacheData[$id] ?? false);
        $cache->method('save')->willReturnCallback(function ($data, $id): bool {
            $this->cacheData[$id] = (string) $data;

            return true;
        });
        $cache->method('remove')->willReturnCallback(function ($id): bool {
            unset($this->cacheData[$id]);

            return true;
        });

        return new PriceResolver($this->client, new AnswerMapper(), $cache, new Json(), $this->capabilities);
    }

    private static function lines(): array
    {
        return [
            ['sku' => 'TEE-S', 'quantity' => 6],
            ['sku' => '1002', 'quantity' => 6],
            ['sku' => 'MUG', 'quantity' => 1],
            ['sku' => 'PEN', 'quantity' => 1],
        ];
    }

    public function testTheWholeCartGoesOutOnceAndOnlyTheBuyersOwnPricesAreCharged(): void
    {
        $this->client->expects(self::never())->method('resolvePricing');
        $this->client->expects(self::never())->method('get');

        $result = $this->resolver()->resolve(self::BUYER, self::lines());

        self::assertCount(1, $this->asked);
        self::assertSame(['buyer@example.test', 'USD', 2], array_slice($this->asked[0], 1));
        self::assertContains(['sku' => '1002', 'quantity' => 6], $this->asked[0][0], 'a numeric SKU stays text');
        self::assertEquals(['prices' => [
            AnswerMapper::lineKey('TEE-S', 6) => 7.5,
            AnswerMapper::lineKey('1002', 6) => 8.0,
        ], 'fallback' => false], $result, 'the catalogue price and the missing price stay Magento\'s');
    }

    public function testASkuOnTwoLinesIsOneProductWithAllItsUnits(): void
    {
        $result = $this->resolver()->resolve(self::BUYER, [
            ['sku' => 'TEE-S', 'quantity' => 2],
            ['sku' => 'TEE-S', 'quantity' => 4],
        ]);

        self::assertSame([['sku' => 'TEE-S', 'quantity' => 6]], $this->asked[0][0]);
        self::assertSame(
            [AnswerMapper::lineKey('TEE-S', 2) => 7.5, AnswerMapper::lineKey('TEE-S', 4) => 7.5],
            $result['prices']
        );
    }

    public function testAnUnknownBuyerIsChargedNothing(): void
    {
        $this->answer['data']['buyerMatched'] = false;

        self::assertSame(
            ['prices' => [], 'fallback' => false],
            $this->resolver()->resolve(self::BUYER, self::lines())
        );
    }

    public function testAnOutageKeepsTheStoresPricesAndStaysOnTheRouteThatWorks(): void
    {
        $this->resolver()->resolve(self::BUYER, self::lines());
        $this->answer = ['ok' => false, 'status' => 0];
        $this->listed = false;

        $later = $this->resolver();
        self::assertSame(
            ['prices' => [], 'fallback' => true],
            $later->resolve(self::BUYER, [['sku' => 'TEE-S', 'quantity' => 9]])
        );
        self::assertTrue($later->countsTogether(2), 'a ping that fails must not move the cart to other prices');
    }

    /**
     * @dataProvider refusals
     */
    public function testARefusedRouteIsForgottenButTheRequestDoesNotChangeItsMind(int $status): void
    {
        $this->capabilities->expects(self::once())->method('forget')->with(2);
        $this->answer = ['ok' => false, 'status' => $status];
        $this->cacheData['tackquote_enforce_price_cart_route_2'] = '1';

        $resolver = $this->resolver();
        self::assertTrue($resolver->resolve(self::BUYER, self::lines(), true)['fallback']);
        $this->listed = false;
        self::assertTrue($resolver->resolve(self::BUYER, self::lines())['fallback'], 'the same answer in one request');
        self::assertCount(1, $this->asked);
        self::assertFalse($this->resolver()->countsTogether(2), 'the next request asks the older route');
    }

    public static function refusals(): array
    {
        return ['older server' => [404], 'unknown field' => [400], 'lapsed' => [403]];
    }

    public function testMoreThanFiveHundredProductsIsAFallback(): void
    {
        $lines = [];
        for ($i = 0; $i < 501; $i++) {
            $lines[] = ['sku' => 'S' . $i, 'quantity' => 1];
        }

        self::assertTrue($this->resolver()->resolve(self::BUYER, $lines)['fallback']);
        self::assertCount(500, $this->asked[0][0]);
    }

    public function testTheAnswerIsReusedAndAskedAgainForAnOrder(): void
    {
        $this->resolver()->resolve(self::BUYER, self::lines());
        $this->resolver()->resolve(self::BUYER, self::lines());
        self::assertCount(1, $this->asked);

        $this->resolver()->resolve(self::BUYER, self::lines(), true);
        self::assertCount(2, $this->asked);
    }
}
