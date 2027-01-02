<?php
/**
 * A shopper never reads a sentence TackQuote wrote for developers.
 *
 * Mutation proof (Model/RefusalText.php):
 *   R1 of(): drop the status check                   -> testOnlyAnAnswerAboutTheRequestSaysMore
 *   R2 of(): drop `$fields !== [] ||`                -> testRawTextIsNeverShown
 *   R3 sentence(): answer $message at the end        -> testRawTextIsNeverShown
 *   R4 names(): drop the `explode('.', ...)` part    -> testTheFieldsAreNamedAsOnTheForm
 *
 * @package TackQuote_Quotes
 */

declare(strict_types=1);

namespace TackQuote\Quotes\Test\Unit\Model;

use PHPUnit\Framework\TestCase;
use TackQuote\Quotes\Model\RefusalText;

/**
 * @covers \TackQuote\Quotes\Model\RefusalText
 */
class RefusalTextTest extends TestCase
{
    private const GENERAL = 'We could not send your quote request right now. '
        . 'Please try again later or contact the store.';

    private function shown(string $message, array $fields = [], int $status = 400): string
    {
        return (new RefusalText())->of(['status' => $status, 'message' => $message, 'fields' => $fields]);
    }

    public function testTheFieldsAreNamedAsOnTheForm(): void
    {
        self::assertSame('A valid email address is required.', $this->shown('x', ['phone', 'buyerEmail']));
        self::assertSame(
            'Please check these details. They may be missing, too long or not valid: '
            . 'City, Notes, Company, Details the store asks for.',
            $this->shown('x', ['company.city', 'note', 'lineItems.0.name', 'company.new', 'customFields', 'note'], 422)
        );
    }

    public function testRawTextIsNeverShown(): void
    {
        self::assertSame(self::GENERAL, $this->shown('The widget is required.', ['lineItems']));
        self::assertSame(self::GENERAL, $this->shown('The widget is required.', ['']));
        foreach ([
            'buyerEmail is required',
            'Invalid tenant',
            'Plan limit reached',
            '',
            str_repeat('Industry is required. ', 60),
        ] as $message) {
            self::assertSame(self::GENERAL, $this->shown($message));
        }
    }

    public function testWhatTheSellerAsksForIsShown(): void
    {
        foreach ([
            'Industry is required.',
            'Industry is required. Terms must be accepted.',
            'Size must be one of: 1, 2.5.',
        ] as $message) {
            self::assertSame($message, $this->shown($message));
        }
        self::assertSame(
            'This store sells to businesses only. Please enter your company name.',
            $this->shown('A company name is required to register, this store sells to businesses only.')
        );
        self::assertStringStartsWith(
            'Please use your company email address.',
            $this->shown('Please register with your company email address. Personal and temporary email '
                . 'providers are not accepted for company accounts.')
        );
        self::assertSame(
            'Your attached files have expired. Please attach them again.',
            $this->shown('An attached file has expired or was not uploaded from this session. Please upload it again.')
        );
    }

    public function testOnlyAnAnswerAboutTheRequestSaysMore(): void
    {
        foreach ([0, 401, 403, 404, 429, 500, 503] as $status) {
            self::assertSame(self::GENERAL, $this->shown('Industry is required.', ['buyerEmail'], $status));
        }
        self::assertSame(self::GENERAL, (new RefusalText())->of([]));
    }
}
