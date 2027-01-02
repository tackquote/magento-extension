<?php
/**
 * One row per reference; only the request that holds the claim can write to it.
 *
 * Mutation proof (Model/PricedOrder/Ledger.php):
 *   L1 claim(): insert without INSERT_IGNORE       -> testOnlyTheFirstClaims
 *   L2 takeOver(): drop `claim = ?` or `quote_id IS NULL` -> testATakeoverNamesTheClaimItReplaces
 *   L3 nameCart(): drop `claim = ?`                -> testOnlyTheHolderNamesItsCart
 *   L4 release(): drop `order_id IS NULL`          -> testAnOrderIsNeverForgotten
 *   L5 complete(): drop `claim = ?`                -> testOnlyTheHolderKeepsItsOrder
 *   L6 orderBy(): drop the state column            -> testAnOrderIsReadAsItIsNow
 *
 * @package TackQuote_Quotes
 */

declare(strict_types=1);

namespace TackQuote\Quotes\Test\Unit\Model\PricedOrder;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use TackQuote\Quotes\Model\PricedOrder\Ledger;

/**
 * @covers \TackQuote\Quotes\Model\PricedOrder\Ledger
 */
class LedgerTest extends TestCase
{
    /** @var AdapterInterface&MockObject */
    private $connection;

    protected function setUp(): void
    {
        $this->connection = $this->createMock(AdapterInterface::class);
    }

    private function ledger(): Ledger
    {
        $resource = $this->createMock(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($this->connection);
        $resource->method('getTableName')->willReturnCallback(static function (string $name): string {
            return 'pre_' . $name;
        });

        return new Ledger($resource);
    }

    public function testOnlyTheFirstClaims(): void
    {
        $this->connection->expects(self::exactly(2))
            ->method('insertArray')
            ->with(
                'pre_tackquote_priced_order',
                ['reference', 'claim', 'claimed_at'],
                [['ref', 'mine', 7]],
                AdapterInterface::INSERT_IGNORE
            )
            ->willReturnOnConsecutiveCalls(1, 0);

        self::assertTrue($this->ledger()->claim('ref', 'mine', 7));
        self::assertFalse($this->ledger()->claim('ref', 'mine', 7));
    }

    public function testATakeoverNamesTheClaimItReplaces(): void
    {
        $this->connection->expects(self::once())
            ->method('update')
            ->with(
                'pre_tackquote_priced_order',
                ['claim' => 'mine', 'claimed_at' => 7],
                ['reference = ?' => 'ref', 'claim = ?' => 'old', 'quote_id IS NULL', 'order_id IS NULL']
            )
            ->willReturn(0);

        self::assertFalse($this->ledger()->takeOver('ref', 'mine', 'old', 7));
    }

    public function testOnlyTheHolderNamesItsCart(): void
    {
        $this->connection->expects(self::once())
            ->method('update')
            ->with(
                'pre_tackquote_priced_order',
                ['quote_id' => 9],
                ['reference = ?' => 'ref', 'claim = ?' => 'mine', 'order_id IS NULL']
            )
            ->willReturn(1);

        self::assertTrue($this->ledger()->nameCart('ref', 'mine', 9));
    }

    public function testOnlyTheHolderKeepsItsOrder(): void
    {
        $this->connection->expects(self::once())
            ->method('update')
            ->with(
                'pre_tackquote_priced_order',
                ['order_id' => 55, 'increment_id' => '000000055', 'total' => '25.0000', 'currency' => 'USD'],
                ['reference = ?' => 'ref', 'claim = ?' => 'mine']
            );

        $this->ledger()->complete('ref', 'mine', [
            'order_id' => '55',
            'increment_id' => '000000055',
            'total' => '25.0000',
            'currency' => 'USD',
        ]);
    }

    public function testAnOrderIsReadAsItIsNow(): void
    {
        $asked = [];
        $select = $this->createMock(Select::class);
        $select->method('from')->willReturnCallback(function ($table, $columns) use ($select, &$asked) {
            $asked = [$table, $columns['state'] ?? null];

            return $select;
        });
        $select->method('where')->willReturnCallback(function ($condition, $id) use ($select, &$asked) {
            array_push($asked, $condition, $id);

            return $select;
        });
        $select->method('limit')->willReturnSelf();
        $this->connection->method('select')->willReturn($select);
        $this->connection->method('fetchRow')->willReturnOnConsecutiveCalls(['order_id' => '55'], false);

        self::assertSame(['order_id' => '55'], $this->ledger()->order(55));
        self::assertSame(['pre_sales_order', 'state', 'entity_id = ?', 55], $asked);
        self::assertNull($this->ledger()->orderOfCart(9), 'deleted');
        self::assertSame(['pre_sales_order', 'state', 'quote_id = ?', 9], $asked);
    }

    public function testACartMadeHereIsKnown(): void
    {
        $select = $this->createMock(Select::class);
        $select->method('from')->with('pre_tackquote_priced_order')->willReturnSelf();
        $select->expects(self::exactly(2))->method('where')->with('quote_id = ?', 9)->willReturnSelf();
        $select->method('limit')->willReturnSelf();
        $this->connection->method('select')->willReturn($select);
        $this->connection->method('fetchRow')->willReturnOnConsecutiveCalls(['reference' => 'ref'], false);

        self::assertTrue($this->ledger()->hasCart(9));
        self::assertFalse($this->ledger()->hasCart(9));
    }

    public function testAnOrderIsNeverForgotten(): void
    {
        $this->connection->expects(self::once())
            ->method('delete')
            ->with(
                'pre_tackquote_priced_order',
                ['reference = ?' => 'ref', 'claim = ?' => 'mine', 'order_id IS NULL']
            );

        $this->ledger()->release('ref', 'mine');
    }
}
