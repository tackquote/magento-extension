<?php
/**
 * The "My Quotes" tab's reading of TackQuote's `GET /storefront/v1/my-quotes` answer
 * (tack storefront-my-quotes.core.ts): every failure is `unavailable` with nothing from the
 * answer, links are https only, unknown states show no raw value, cursors are shape-checked.
 *
 * @package TackQuote_Quotes
 */

declare(strict_types=1);

namespace TackQuote\Quotes\Test\Unit\Model\Account;

use PHPUnit\Framework\TestCase;
use TackQuote\Quotes\Model\Account\MyQuotesView;

/**
 * @covers \TackQuote\Quotes\Model\Account\MyQuotesView
 */
class MyQuotesViewTest extends TestCase
{
    private const CURSOR = 'MjAyNi0xMC0wMVQwMDowMDowMC4wMDBafGFiYw';

    private function quote(array $over = []): array
    {
        return $over + [
            'number' => 'Q-000123',
            'state' => 'awaiting_response',
            'total' => '1234.50',
            'currency' => 'EUR',
            'totalFormatted' => '1.234,50 €',
            'createdAt' => '2026-12-20T10:00:00.000Z',
            'expiresAt' => '2027-01-19',
            'link' => ['kind' => 'quote', 'url' => 'https://portal.example/p/tok1'],
        ];
    }

    private function listed(array $quotes, $next = null): array
    {
        $data = ['status' => 'listed', 'quotes' => $quotes, 'nextCursor' => $next];

        return ['ok' => true, 'status' => 200, 'data' => $data];
    }

    public function testAListedPageKeepsEveryFieldTheTabShows(): void
    {
        $page = (new MyQuotesView())->fromResult($this->listed([$this->quote()], self::CURSOR));

        self::assertSame(MyQuotesView::LISTED, $page['status']);
        self::assertSame(self::CURSOR, $page['nextCursor']);
        self::assertSame(
            [
                'number' => 'Q-000123',
                'state' => 'awaiting_response',
                'total' => '1.234,50 €',
                'createdAt' => '2026-12-20T10:00:00.000Z',
                'expiresAt' => '2027-01-19',
                'url' => 'https://portal.example/p/tok1',
                'linkKind' => 'quote',
            ],
            $page['rows'][0]
        );
    }

    public function testAnExpiredLinkIsTheSignInKind(): void
    {
        $page = (new MyQuotesView())->fromResult(
            $this->listed([$this->quote(['link' => ['kind' => 'sign_in', 'url' => 'https://portal.example/login']])])
        );

        self::assertSame('sign_in', $page['rows'][0]['linkKind']);
        self::assertSame('https://portal.example/login', $page['rows'][0]['url']);
    }

    /**
     * @dataProvider unsafeLinks
     */
    public function testALinkThatIsNotHttpsIsDropped(string $url): void
    {
        $quote = $this->quote(['link' => ['kind' => 'quote', 'url' => $url]]);
        $page = (new MyQuotesView())->fromResult($this->listed([$quote]));

        self::assertSame('', $page['rows'][0]['url']);
    }

    public static function unsafeLinks(): array
    {
        return [
            'javascript' => ['javascript:alert(1)'],
            'http' => ['http://portal.example/p/tok1'],
            'protocol-relative' => ['//portal.example/p/tok1'],
            'data' => ['data:text/html,<b>x</b>'],
        ];
    }

    public function testAnUnknownStateShowsNoRawValue(): void
    {
        $page = (new MyQuotesView())->fromResult($this->listed([$this->quote(['state' => 'some_future_state'])]));

        self::assertSame('', $page['rows'][0]['state']);
    }

    public function testEveryDocumentedStateIsKept(): void
    {
        $view = new MyQuotesView();
        foreach (MyQuotesView::STATES as $state) {
            $page = $view->fromResult($this->listed([$this->quote(['state' => $state])]));
            self::assertSame($state, $page['rows'][0]['state']);
        }
        self::assertCount(7, MyQuotesView::STATES);
    }

    public function testATotalWithoutTheFormattedTextFallsBackToAmountAndCurrency(): void
    {
        $quote = $this->quote(['totalFormatted' => '']);
        $page = (new MyQuotesView())->fromResult($this->listed([$quote]));

        self::assertSame('EUR 1,234.50', $page['rows'][0]['total']);
    }

    public function testBadDatesAreBlankNotGuessed(): void
    {
        $page = (new MyQuotesView())->fromResult(
            $this->listed([$this->quote(['createdAt' => 'yesterday-ish?', 'expiresAt' => '2027-02-30'])])
        );

        self::assertSame('', $page['rows'][0]['createdAt']);
        self::assertSame('', $page['rows'][0]['expiresAt']);
    }

    public function testARowWithoutANumberIsDropped(): void
    {
        $rows = [$this->quote(['number' => '']), 'nope', $this->quote()];
        $page = (new MyQuotesView())->fromResult($this->listed($rows));

        self::assertCount(1, $page['rows']);
    }

    public function testAnEmptyListIsListedWithNoRows(): void
    {
        $page = (new MyQuotesView())->fromResult($this->listed([]));

        self::assertSame(['status' => MyQuotesView::LISTED, 'rows' => [], 'nextCursor' => ''], $page);
    }

    public function testUnlinkedIsItsOwnState(): void
    {
        $page = (new MyQuotesView())->fromResult(
            ['ok' => true, 'status' => 200, 'data' => ['status' => 'unlinked', 'reason' => 'customer_not_linked']]
        );

        self::assertSame(['status' => MyQuotesView::UNLINKED, 'rows' => [], 'nextCursor' => ''], $page);
    }

    /**
     * @dataProvider failures
     */
    public function testEveryFailureIsUnavailableWithNothingFromTheAnswer(array $result): void
    {
        self::assertSame(
            ['status' => MyQuotesView::UNAVAILABLE, 'rows' => [], 'nextCursor' => ''],
            (new MyQuotesView())->fromResult($result)
        );
    }

    public static function failures(): array
    {
        return [
            'no request made' => [[]],
            'transport failure' => [['ok' => false, 'status' => 0]],
            'scope missing' => [
                ['ok' => false, 'status' => 403, 'message' => 'API key lacks required scope: storefront:read'],
            ],
            'server error' => [['ok' => false, 'status' => 500]],
            'anonymous' => [['ok' => true, 'status' => 200, 'data' => ['status' => 'anonymous']]],
            'unknown status' => [['ok' => true, 'status' => 200, 'data' => ['status' => 'surprise', 'quotes' => []]]],
            'quotes not a list' => [['ok' => true, 'status' => 200, 'data' => ['status' => 'listed', 'quotes' => 'x']]],
            'data not an object' => [['ok' => true, 'status' => 200, 'data' => 'listed']],
        ];
    }

    public function testCursorsAreShapeChecked(): void
    {
        $view = new MyQuotesView();

        self::assertSame(self::CURSOR, $view->cleanCursor(self::CURSOR));
        self::assertSame('ab-_9', $view->cleanCursor(' ab-_9 '));
        self::assertSame('', $view->cleanCursor('abc&limit=50'));
        self::assertSame('', $view->cleanCursor('../../x?y=1'));
        self::assertSame('', $view->cleanCursor(str_repeat('a', 201)));
        self::assertSame(str_repeat('a', 200), $view->cleanCursor(str_repeat('a', 200)));
        self::assertSame('', $view->cleanCursor(['a']));
        self::assertSame('', $view->cleanCursor(null));
    }

    public function testABadNextCursorEndsThePaging(): void
    {
        $page = (new MyQuotesView())->fromResult($this->listed([$this->quote()], 'not a cursor!'));

        self::assertSame('', $page['nextCursor']);
    }
}
