<?php
/**
 * What an accepted quote's address said before it was changed for Magento stays on the order.
 *
 * @package TackQuote_Quotes
 */

declare(strict_types=1);

namespace TackQuote\Quotes\Test\Unit\Observer;

use Magento\Framework\DataObject;
use Magento\Framework\Event;
use Magento\Framework\Event\Observer;
use PHPUnit\Framework\TestCase;
use TackQuote\Quotes\Model\PricedOrder\AddressFiller;
use TackQuote\Quotes\Observer\AgreedOrderAddressComment;

/**
 * @covers \TackQuote\Quotes\Observer\AgreedOrderAddressComment
 */
class AgreedOrderAddressCommentTest extends TestCase
{
    /**
     * @param mixed $values
     * @param mixed $missing
     * @return array The comments on the order.
     */
    private function observe($values, $missing = null): array
    {
        $order = new class {
            /** @var array<int, array> */
            public $comments = [];

            public function addCommentToStatusHistory($comment, $status = false, $isVisibleOnFront = false)
            {
                $this->comments[] = [(string) $comment, $status, $isVisibleOnFront];
            }
        };
        $quote = new DataObject([
            AddressFiller::AS_QUOTED => $values,
            AddressFiller::MISSING_PARTS => $missing,
        ]);
        (new AgreedOrderAddressComment())->execute(
            new Observer(['event' => new Event(['order' => $order, 'quote' => $quote])])
        );

        return $order->comments;
    }

    public function testTheMerchantSeesTheValuesAsQuoted(): void
    {
        self::assertSame(
            [[
                'Magento does not take every character of the billing address. The quote says: '
                . '"St. Louis", "512.555.0111", "1 Main St #4, Dock B"',
                false,
                false,
            ]],
            $this->observe([
                'city' => 'St. Louis',
                'telephone' => '512.555.0111',
                'street' => "1 Main St #4\nDock B",
            ])
        );
    }

    /**
     * @return array<string, array{0: array, 1: string}>
     */
    public static function missing(): array
    {
        return [
            'both the same' => [
                ['billing' => ['city', 'telephone'], 'shipping' => ['city', 'telephone']],
                'City, Phone',
            ],
            'one of them' => [['billing' => ['street']], 'Billing address (Street address)'],
            'different' => [
                ['billing' => ['telephone'], 'shipping' => ['firstname', 'lastname', 'postcode']],
                'Billing address (Phone), Shipping address (First name, Last name, Postal code)',
            ],
        ];
    }

    /**
     * @dataProvider missing
     */
    public function testTheMissingPartsAreNamed(array $parts, string $words): void
    {
        $comments = $this->observe(['city' => 'St. Louis'], $parts);

        self::assertCount(2, $comments);
        self::assertSame([
            'The quote does not have all of the address. Please add what is missing before you ship: ' . $words,
            false,
            false,
        ], $comments[0]);
    }

    public function testNoCommentWhenNothingWasChanged(): void
    {
        self::assertSame([], $this->observe(null));
        self::assertSame([], $this->observe([]));
    }

    public function testItIsRegisteredForTheMomentBeforeTheOrderIsSaved(): void
    {
        $events = simplexml_load_string((string) file_get_contents(dirname(__DIR__, 3) . '/etc/events.xml'));
        $found = $events->xpath(
            '/config/event[@name="sales_model_service_quote_submit_before"]/observer[@instance="'
            . AgreedOrderAddressComment::class . '"]'
        );

        self::assertCount(1, $found);
    }
}
