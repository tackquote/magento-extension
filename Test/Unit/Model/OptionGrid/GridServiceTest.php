<?php
/**
 * What the grid shows and answers, and when TackQuote is asked.
 *
 * @package TackQuote_Quotes
 */

declare(strict_types=1);

namespace TackQuote\Quotes\Test\Unit\Model\OptionGrid;

use Magento\Catalog\Helper\Image as ImageHelper;
use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Framework\App\CacheInterface;
use Magento\Framework\Locale\FormatInterface;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Store\Model\Store;
use TackQuote\Quotes\Model\Api\StorefrontClient;
use TackQuote\Quotes\Model\Enforce\PriceResolver;
use TackQuote\Quotes\Model\OptionGrid\CartUnits;
use TackQuote\Quotes\Model\OptionGrid\GridService;
use TackQuote\Quotes\Model\OptionGrid\OrderNotes;
use TackQuote\Quotes\Model\OptionGrid\Pricing;
use TackQuote\Quotes\Model\OptionGrid\SellerRules;
use TackQuote\Quotes\Model\OptionGrid\StoreRules;
use TackQuote\Quotes\Model\OptionGrid\Text;
use TackQuote\Quotes\Model\OptionGrid\VariantReader;
use TackQuote\Quotes\Model\QuoteCheckout\QuotedLine;
use TackQuote\Quotes\Model\QuoteOnlyMode;
use TackQuote\Quotes\Model\ServerCapabilities;

class GridServiceTest extends GridTestCase
{
    /** @var array Bodies TackQuote was sent. */
    private $asked = [];

    /** @var array What TackQuote answers. */
    private $answer = [];

    /** @var array<string, string> */
    private $cached = [];

    /** @var array<int> Lifetimes of the cache entries, in order. */
    private $ttls = [];

    /** @var string The buyer the cart charges, '' for none. */
    private $buyer = '';

    /** @var bool */
    private $shown = true;

    /** @var bool */
    private $offered = true;

    /** @var bool */
    private $quoteOnly = false;

    /** @var array */
    private $cart = [];

    /** @var array Calls worth counting. */
    private $did = [];

    /** @var array|null What Magento says about any box. */
    private $storeProblem = null;

    protected function setUp(): void
    {
        $this->answer = self::layout();
    }

    private static function layout(array $cell = [], array $grid = []): array
    {
        return ['ok' => true, 'status' => 201, 'data' => ['status' => 'ok', 'grid' => [
            'cells' => array_map(static function (int $id) use ($cell): array {
                return ['id' => (string) $id] + $cell;
            }, [11, 12, 13, 14]),
            'breaks' => ['x'],
        ] + $grid]];
    }

    private function service(): GridService
    {
        $client = $this->createMock(StorefrontClient::class);
        $client->method('optionGrid')->willReturnCallback(function (array $body) {
            $this->asked[] = $body;

            return $this->answer;
        });
        $capabilities = $this->createMock(ServerCapabilities::class);
        $capabilities->method('supports')->willReturnCallback(function (): bool {
            return $this->offered;
        });
        $capabilities->method('forget')->willReturnCallback(function (): void {
            $this->did[] = 'forget';
        });
        $pricing = $this->createMock(Pricing::class);
        $pricing->method('isShown')->willReturnCallback(fn (): bool => $this->shown);
        $pricing->method('chargedBuyer')->willReturnCallback(fn (): string => $this->buyer);
        $pricing->method('unit')->willReturnCallback(static function ($child, ?float $net): float {
            return $net ?? (float) $child->getPrice();
        });
        $rules = $this->createMock(StoreRules::class);
        $rules->method('stockShown')->willReturn([]);
        $rules->method('problem')->willReturnCallback(function ($child, $quantity, $inLine, $inCart) {
            $this->did[] = [(int) $child->getId(), $quantity, $inLine, $inCart];

            return $this->storeProblem;
        });
        $rules->method('say')->willReturnCallback(static function ($id, $code): array {
            return ['id' => (string) $id, 'code' => $code];
        });
        $resolver = $this->createMock(PriceResolver::class);
        $resolver->method('rememberTogether')->willReturnCallback(function (): void {
            $this->did[] = 'together';
        });
        $mode = $this->createMock(QuoteOnlyMode::class);
        $mode->method('appliesToProduct')->willReturnCallback(fn (): bool => $this->quoteOnly);
        $session = $this->createMock(CheckoutSession::class);
        $session->method('getQuote')->willReturn($this->quote($this->cart));
        $cache = $this->createMock(CacheInterface::class);
        $cache->method('load')->willReturnCallback(fn ($key) => $this->cached[$key] ?? false);
        $cache->method('save')->willReturnCallback(function ($data, $key, $tags, $ttl): bool {
            $this->cached[$key] = $data;
            $this->ttls[] = $ttl;

            return true;
        });

        $notes = $this->createMock(OrderNotes::class);
        $notes->method('of')->willReturnCallback(static fn (array $answer): array => $answer['notes'] ?? []);

        return new GridService(
            $client,
            $capabilities,
            new VariantReader($this->type($this->children()), $this->scopeConfig()),
            new CartUnits(new QuotedLine(new Json()), new Json()),
            $rules,
            $pricing,
            new SellerRules(),
            $resolver,
            $this->createMock(Text::class),
            $mode,
            $session,
            $this->createMock(ImageHelper::class),
            $this->createMock(FormatInterface::class),
            $cache,
            new Json(),
            $notes
        );
    }

    private function store(): Store
    {
        $store = $this->createMock(Store::class);
        $store->method('getId')->willReturn(1);
        $store->method('getWebsiteId')->willReturn(1);
        $store->method('getCurrentCurrencyCode')->willReturn('USD');

        return $store;
    }

    private function describe(): ?array
    {
        return $this->service()->describe($this->hoodie(), $this->store());
    }

    private function evaluate(array $lines): ?array
    {
        return $this->service()->evaluate($this->hoodie(), $lines, $this->store());
    }

    public function testAVisitorSeesTheStoresPricesAndNoBreaks(): void
    {
        $got = $this->describe();

        self::assertSame('store', $got['prices']);
        self::assertSame([10.0, 10.0, 12.0, 12.0], array_column($got['grid']['cells'], 'unitPrice'));
        self::assertSame('Hoodie (S / Red)', $got['grid']['cells'][0]['name']);
        self::assertArrayNotHasKey('breaks', $got['grid'], 'the price breaks are an account\'s');
        self::assertTrue($got['cart']);
        self::assertArrayNotHasKey('buyerEmail', $this->asked[0]);
        self::assertSame('USD', $this->asked[0]['currency']);
    }

    public function testABuyerSeesOnlyPricesTheCartWillCharge(): void
    {
        $this->buyer = 'buyer@example.test';
        $this->answer = self::layout(['unitPrice' => 7.5, 'accountPrice' => true]);
        $got = $this->describe();
        self::assertSame('account', $got['prices']);
        self::assertSame(7.5, $got['grid']['cells'][0]['unitPrice']);
        self::assertSame(['x'], $got['grid']['breaks']);
        self::assertSame('buyer@example.test', $this->asked[0]['buyerEmail']);

        $this->cached = [];
        $this->answer = self::layout(['unitPrice' => 7.5]);
        $got = $this->describe();
        self::assertSame('store', $got['prices'], 'a catalogue price is not the buyer\'s own');
        self::assertSame(10.0, $got['grid']['cells'][0]['unitPrice']);
    }

    public function testPricesSwitchedOffAreInNoPartOfTheAnswer(): void
    {
        $this->shown = false;
        $this->answer = self::layout(['unitPrice' => 7.5, 'accountPrice' => true]);
        $got = $this->describe();
        self::assertSame([], array_column($got['grid']['cells'], 'accountPrice'));
        self::assertNull($got['prices']);
        self::assertSame([], array_column($got['grid']['cells'], 'unitPrice'));

        $check = $this->evaluate([11 => 2]);
        self::assertSame([['id' => '11', 'quantity' => 2]], $check['lines']);
        self::assertArrayNotHasKey('total', $check);
        self::assertArrayNotHasKey('unpriced', $check);
    }

    public function testNoGridWithoutTheServerOrWhenItHasNone(): void
    {
        $this->offered = false;
        self::assertNull($this->describe());
        self::assertSame([], $this->asked);

        $this->offered = true;
        $this->answer = ['ok' => true, 'status' => 201, 'data' => ['status' => 'none']];
        self::assertNull($this->describe());
    }

    public function testAQuoteOnlyProductCannotGoInTheCart(): void
    {
        $this->quoteOnly = true;
        self::assertFalse($this->describe()['cart']);
        self::assertSame([], $this->evaluate([11 => 2])['problems']);
        self::assertSame([], $this->did, 'the cart\'s own limits do not stop a quote request');
    }

    public function testAVisitorsLayoutIsKeptThirtyMinutesAndABuyersPricesOne(): void
    {
        $this->describe();
        $this->describe();
        self::assertCount(1, $this->asked);
        self::assertSame([1800], $this->ttls);

        $this->buyer = 'buyer@example.test';
        $this->describe();
        $this->describe();
        self::assertCount(2, $this->asked, 'never the visitor\'s copy');
        self::assertSame([1800, 60], $this->ttls);
    }

    public function testATroubledServerIsAskedOnceAMinuteForVisitors(): void
    {
        $this->answer = ['ok' => false, 'status' => 0];
        self::assertNull($this->describe());
        self::assertNull($this->describe());
        self::assertCount(1, $this->asked);
        self::assertSame([60], $this->ttls);
    }

    public function testAVisitorsTypingNeverReachesTackQuote(): void
    {
        $this->answer = self::layout(['min' => 6], ['maxTotal' => 20]);
        $this->describe();
        self::assertCount(1, $this->asked);

        $got = $this->evaluate([11 => 2]);
        self::assertSame(['MIN_ORDER_QTY'], array_column($got['problems'], 'code'));
        self::assertSame(['MAX_PARENT_QTY'], array_column($this->evaluate([11 => 21])['problems'], 'code'));
        self::assertSame(20.0, $got['total']);
        self::assertFalse($this->service()->asksOnCheck($this->hoodie(), $this->store()));
        self::assertCount(1, $this->asked, 'judged from the kept layout');
        self::assertNotContains('together', $this->did);
    }

    public function testABuyersCheckIsPricedWithWhatIsInTheCart(): void
    {
        $this->buyer = 'buyer@example.test';
        $this->cart = [
            $this->line(12, 5),
            $this->line(15, 4, ['choice' => '{"93":"3","94":"7"}']),
            $this->line(13, 3, ['data' => '{"tackquote_quote_ref":"tqco_x"}']),
        ];
        $this->answer = ['ok' => true, 'status' => 201, 'data' => ['answer' => ['lines' => [
            ['id' => '11', 'unitPrice' => 7.125, 'accountPrice' => true],
        ], 'problems' => [], 'notes' => ['At least 3.']]]];

        $got = $this->evaluate([11 => 2]);

        self::assertSame(['At least 3.'], $got['notes'], 'the order limits the cart would refuse by');
        $variants = array_column($this->asked[0]['variants'], null, 'id');
        self::assertSame(5, $variants['12']['inCart']);
        self::assertSame(4, $variants['15']['inCart'], 'sold out and gone from the page, still counted by the cart');
        self::assertSame(['L', 'Red'], $variants['15']['values']);
        self::assertArrayNotHasKey('inCart', $variants['13'], 'an accepted quote counts toward no discount');
        self::assertSame([['id' => '11', 'quantity' => 2]], $this->asked[0]['lines']);
        self::assertSame(['id' => '11', 'quantity' => 2, 'unitPrice' => 7.125, 'lineTotal' => 14.25], $got['lines'][0]);
        self::assertSame(14.25, $got['total']);
        self::assertSame(9, $got['cart']['count']);
        self::assertContains('together', $this->did, 'the cart prices the options together too');
        self::assertSame([], $this->ttls, 'never kept');
        self::assertTrue($this->service()->asksOnCheck($this->hoodie(), $this->store()));
    }

    public function testAnOutageShowsTheStoresPriceAndARefusedRouteNone(): void
    {
        $this->buyer = 'buyer@example.test';
        $this->answer = ['ok' => false, 'status' => 0];
        self::assertSame(20.0, $this->evaluate([11 => 2])['total']);
        self::assertSame([[11, 2, 0, 0]], $this->did);

        foreach ([403, 404] as $status) {
            $this->did = [];
            $this->answer = ['ok' => false, 'status' => $status];
            self::assertNull($this->evaluate([11 => 2]), 'the cart may charge line by line now');
            self::assertSame(['forget'], $this->did);
        }
    }

    public function testMagentoIsAskedOnlyAboutBoxesTheSellerAccepts(): void
    {
        $this->answer = self::layout(['min' => 6]);
        $this->storeProblem = ['id' => '12', 'code' => 'INSUFFICIENT_STOCK'];
        $this->cart = [$this->line(12, 5), $this->line(12, 4, ['own' => true])];

        $got = $this->evaluate([11 => 2, 12 => 8, 99 => 1]);

        self::assertSame([
            ['11', 'MIN_ORDER_QTY'],
            ['12', 'INSUFFICIENT_STOCK'],
            ['99', 'NOT_AVAILABLE'],
        ], array_map(static fn (array $p): array => [$p['id'], $p['code']], $got['problems']));
        self::assertSame([[12, 8, 5, 9]], $this->did);
        self::assertSame(1, $got['unpriced']);
        self::assertArrayNotHasKey('total', $got, 'no total that leaves a line out');
    }

    public function testNothingTypedReadsTheCartAlone(): void
    {
        $this->cart = [$this->line(12, 5)];
        $got = $this->evaluate([]);

        self::assertSame(5, $got['cart']['count']);
        self::assertSame([], $this->asked);
    }

    public function testMoreThanAllowedIsSaidNotCut(): void
    {
        $lines = array_fill(1, GridService::MAX_LINES + 1, 1);
        $got = $this->evaluate($lines);

        self::assertCount(GridService::MAX_LINES + 1, $got['lines']);
        self::assertSame('TOO_MANY_LINES', $got['problems'][0]['code']);
        self::assertSame([], $this->asked);
    }

    public function testPostedLinesAreReadStrictly(): void
    {
        $service = $this->service();
        self::assertSame([11 => 5, 12 => 1], $service->parseLines(
            '[{"id":"11","quantity":2},{"id":11,"quantity":3},{"id":"12","quantity":"1"},'
            . '{"id":"13","quantity":0},{"id":["14"],"quantity":1},{"id":"-1","quantity":1},7]'
        ));
        foreach (['', '{broken', 'null', ['x'], null] as $junk) {
            self::assertSame([], $service->parseLines($junk));
        }
        $many = json_encode(array_map(static fn (int $i): array => ['id' => $i, 'quantity' => 1], range(1, 900)));
        self::assertCount(GridService::MAX_LINES + 1, $service->parseLines($many));
    }
}
