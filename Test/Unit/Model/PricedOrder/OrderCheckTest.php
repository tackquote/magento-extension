<?php
/**
 * What TackQuote sends is one whole order or it is refused before the store is touched.
 *
 * Mutation proof (Model/PricedOrder/OrderCheck.php):
 *   C1 drop the REFERENCE check              -> testAnythingElseIsRefused (reference)
 *   C2 drop `isset($seen[...])`              -> testTheSameSkuTwiceIsRefused
 *   C3 drop `$quantity > 0`                  -> testALineIsWhole (quantity)
 *
 * @package TackQuote_Quotes
 */

declare(strict_types=1);

namespace TackQuote\Quotes\Test\Unit\Model\PricedOrder;

use PHPUnit\Framework\TestCase;
use TackQuote\Quotes\Model\PricedOrder\Line;
use TackQuote\Quotes\Model\PricedOrder\Order;
use TackQuote\Quotes\Model\PricedOrder\OrderCheck;
use TackQuote\Quotes\Model\PricedOrder\Refused;

/**
 * @covers \TackQuote\Quotes\Model\PricedOrder\OrderCheck
 */
class OrderCheckTest extends TestCase
{
    private function line(array $over = []): Line
    {
        return new Line($over + ['sku' => 'SKU-A', 'quantity' => 2.5, 'unit_price' => '10.00', 'line_total' => '25']);
    }

    private function order(array $over = []): Order
    {
        return new Order($over + [
            'reference' => 'tqo_0123456789abcdef01234567',
            'currency' => 'USD',
            'email' => 'buyer@example.test',
            'lines' => [$this->line()],
            'total' => '25.00',
        ]);
    }

    private function refusal(Order $order): ?Refused
    {
        try {
            (new OrderCheck())->check($order);
        } catch (Refused $e) {
            return $e;
        }

        return null;
    }

    public function testAWholeOrderPasses(): void
    {
        self::assertNull($this->refusal($this->order()));
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: string}>
     */
    public static function broken(): array
    {
        return [
            'reference' => [['reference' => 'Q-000123'], 'reference'],
            'currency' => [['currency' => 'dollars'], 'currency'],
            'email' => [['email' => 'nobody'], 'email'],
            'total' => [['total' => '-1'], 'total'],
            'no lines' => [['lines' => []], 'lines'],
            'lines missing' => [['lines' => null], 'lines'],
        ];
    }

    /**
     * @dataProvider broken
     */
    public function testAnythingElseIsRefused(array $over, string $what): void
    {
        $refused = $this->refusal($this->order($over));

        self::assertNotNull($refused);
        self::assertSame('invalid', $refused->getReason());
        self::assertNull($refused->getPosition());
        self::assertSame('invalid (' . $what . ')', $refused->forLog());
    }

    /**
     * @return array<string, array{0: array<string, mixed>}>
     */
    public static function brokenLines(): array
    {
        return [
            'sku' => [['sku' => ' ']],
            'long sku' => [['sku' => str_repeat('x', 65)]],
            'quantity' => [['quantity' => 0.0]],
            'price' => [['unit_price' => '1.23456']],
            'line total' => [['line_total' => '1e3']],
        ];
    }

    /**
     * @dataProvider brokenLines
     */
    public function testALineIsWhole(array $over): void
    {
        $order = $this->order(['lines' => [$this->line(), $this->line($over + ['sku' => 'SKU-B'])]]);
        $refused = $this->refusal($order);

        self::assertNotNull($refused);
        self::assertSame(1, $refused->getPosition());
    }

    public function testTheSameSkuTwiceIsRefused(): void
    {
        $refused = $this->refusal($this->order(['lines' => [$this->line(), $this->line(['sku' => 'sku-a'])]]));

        self::assertNotNull($refused);
        self::assertSame(1, $refused->getPosition());
    }
}
