<?php
/**
 * Which order each accepted quote became: one row per reference in `tackquote_priced_order`.
 *
 * The reference is the table's primary key, so of two requests for the same quote only one can
 * claim it. A claim is written before the cart is built and names the cart before the order is
 * placed, so when a request dies half way the next one can look for the order made from that
 * cart (`sales_order.quote_id`) instead of placing a second one.
 *
 * NOT IN `sales_order.ext_order_id`: that column is for the number an ERP gives the order. Magento
 * shows it in the title of the order page (Magento\Sales\Block\Adminhtml\Order\View, 2.4.8), and
 * an ERP export may skip an order that already has one.
 *
 * THE TABLE OUTLIVES THE MODULE. Magento drops a table that no enabled module declares when a
 * module's etc/db_schema_whitelist.json names it, a disabled module's included
 * (Magento\Framework\Setup\Declaration\Schema\Diff\Diff, 2.4.8). So there is no such file here: a
 * module switched off and on again must still know which quotes it placed.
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
     * Take over a claim whose request died before it named a cart.
     *
     * False when it did not die, or when somebody else was first.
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
            ['claim' => $claim, 'claimed_at' => $now],
            ['reference = ?' => $reference, 'claim = ?' => $old, 'quote_id IS NULL', 'order_id IS NULL']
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
     * Keep the order the reference became, under the claim that placed it.
     *
     * @param string $reference
     * @param string $claim
     * @param array $order A row of orderOfCart().
     * @return void
     */
    public function complete(string $reference, string $claim, array $order): void
    {
        $this->resource->getConnection()->update(
            $this->table(),
            [
                'order_id' => (int) $order['order_id'],
                'increment_id' => (string) $order['increment_id'],
                'total' => (string) $order['total'],
                'currency' => (string) $order['currency'],
            ],
            ['reference = ?' => $reference, 'claim = ?' => $claim]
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
     * Whether a cart was made here for an accepted quote.
     *
     * @param int $cartId
     * @return bool
     */
    public function hasCart(int $cartId): bool
    {
        $connection = $this->resource->getConnection();
        $select = $connection->select()->from($this->table())->where('quote_id = ?', $cartId)->limit(1);

        return (bool) $connection->fetchRow($select);
    }

    /**
     * The order made from a cart, or null.
     *
     * @param int $cartId
     * @return array|null See orderBy().
     */
    public function orderOfCart(int $cartId): ?array
    {
        return $this->orderBy('quote_id = ?', $cartId);
    }

    /**
     * An order as it is now, or null when it has been deleted.
     *
     * @param int $orderId
     * @return array|null See orderBy().
     */
    public function order(int $orderId): ?array
    {
        return $this->orderBy('entity_id = ?', $orderId);
    }

    /**
     * One order of Magento's own table, or null.
     *
     * @param string $condition
     * @param int $id
     * @return array{order_id: string, increment_id: string, total: string, currency: string, state: string}|null
     */
    private function orderBy(string $condition, int $id): ?array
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
                    'state' => 'state',
                ]
            )
            ->where($condition, $id)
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
