<?php
/**
 * Which order each accepted quote became: one row per reference in `tackquote_priced_order`.
 *
 * The reference is the table's primary key, so of two requests for the same quote only one can
 * claim it. A claim is written before the cart is built and names the cart before the order is
 * placed, so when a request dies half way the next one can look for the order made from that
 * cart (`sales_order.quote_id`) instead of placing a second one.
 *
 * @package TackQuote_Quotes
 */

declare(strict_types=1);

namespace TackQuote\Quotes\Model\PricedOrder;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;

class Ledger
{
    private const TABLE = 'tackquote_priced_order';

    /** Connection name of the order tables, as Magento_Sales uses it. */
    private const SALES = 'sales';

    /**
     * @var ResourceConnection
     */
    private $resource;

    /**
     * @param ResourceConnection $resource
     */
    public function __construct(ResourceConnection $resource)
    {
        $this->resource = $resource;
    }

    /**
     * The row of a reference, or null.
     *
     * @param string $reference
     * @return array|null
     */
    public function find(string $reference): ?array
    {
        $connection = $this->resource->getConnection();
        $select = $connection->select()->from($this->table())->where('reference = ?', $reference);
        $row = $connection->fetchRow($select);

        return is_array($row) && $row !== [] ? $row : null;
    }

    /**
     * Take a reference nobody has. False when another request was first.
     *
     * @param string $reference
     * @param string $claim
     * @param int $now
     * @return bool
     */
    public function claim(string $reference, string $claim, int $now): bool
    {
        return (int) $this->resource->getConnection()->insertArray(
            $this->table(),
            ['reference', 'claim', 'claimed_at'],
            [[$reference, $claim, $now]],
            AdapterInterface::INSERT_IGNORE
        ) === 1;
    }

    /**
     * Take over a claim whose request died. False when somebody else did, or it came to an order.
     *
     * @param string $reference
     * @param string $claim
     * @param string $old The claim being replaced.
     * @param int $now
     * @return bool
     */
    public function takeOver(string $reference, string $claim, string $old, int $now): bool
    {
        return (int) $this->resource->getConnection()->update(
            $this->table(),
            ['claim' => $claim, 'claimed_at' => $now, 'quote_id' => null],
            ['reference = ?' => $reference, 'claim = ?' => $old, 'order_id IS NULL']
        ) === 1;
    }

    /**
     * Name the cart the order is about to be made from. False when the claim was taken over.
     *
     * @param string $reference
     * @param string $claim
     * @param int $cartId
     * @return bool
     */
    public function nameCart(string $reference, string $claim, int $cartId): bool
    {
        return (int) $this->resource->getConnection()->update(
            $this->table(),
            ['quote_id' => $cartId],
            ['reference = ?' => $reference, 'claim = ?' => $claim, 'order_id IS NULL']
        ) === 1;
    }

    /**
     * Keep the order the reference became.
     *
     * @param string $reference
     * @param array $order A row of orderOfCart().
     * @return void
     */
    public function complete(string $reference, array $order): void
    {
        $this->resource->getConnection()->update(
            $this->table(),
            [
                'order_id' => (int) $order['order_id'],
                'increment_id' => (string) $order['increment_id'],
                'total' => (string) $order['total'],
                'currency' => (string) $order['currency'],
            ],
            ['reference = ?' => $reference]
        );
    }

    /**
     * Give a claim back when no order was placed, so the next attempt can start at once.
     *
     * @param string $reference
     * @param string $claim
     * @return void
     */
    public function release(string $reference, string $claim): void
    {
        $this->resource->getConnection()->delete(
            $this->table(),
            ['reference = ?' => $reference, 'claim = ?' => $claim, 'order_id IS NULL']
        );
    }

    /**
     * The order made from a cart, or null.
     *
     * @param int $cartId
     * @return array{order_id: string, increment_id: string, total: string, currency: string}|null
     */
    public function orderOfCart(int $cartId): ?array
    {
        $connection = $this->resource->getConnection(self::SALES);
        $select = $connection->select()
            ->from(
                $this->resource->getTableName('sales_order', self::SALES),
                [
                    'order_id' => 'entity_id',
                    'increment_id' => 'increment_id',
                    'total' => 'grand_total',
                    'currency' => 'order_currency_code',
                ]
            )
            ->where('quote_id = ?', $cartId)
            ->limit(1);
        $row = $connection->fetchRow($select);

        return is_array($row) && $row !== [] ? $row : null;
    }

    /**
     * Table name with the store's prefix.
     *
     * @return string
     */
    private function table(): string
    {
        return $this->resource->getTableName(self::TABLE);
    }
}
