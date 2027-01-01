<?php
/**
 * One row per reference; only the request that holds the claim can write to it.
 *
 * Mutation proof (Model/PricedOrder/Ledger.php):
 *   L1 claim(): insert without INSERT_IGNORE       -> testOnlyTheFirstClaims
 *   L2 takeOver(): drop `claim = ?`                -> testATakeoverNamesTheClaimItReplaces
 *   L3 nameCart(): drop `claim = ?`                -> testOnlyTheHolderNamesItsCart
 *   L4 release(): drop `order_id IS NULL`          -> testAnOrderIsNeverForgotten
 *
 * @package TackQuote_Quotes
 */

declare(strict_types=1);

namespace TackQuote\Quotes\Test\Unit\Model\PricedOrder;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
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
                ['claim' => 'mine', 'claimed_at' => 7, 'quote_id' => null],
                ['reference = ?' => 'ref', 'claim = ?' => 'old', 'order_id IS NULL']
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
