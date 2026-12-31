<?php
/**
 * How often the two housekeeping reads really go out, whatever Magento's cron schedule is.
 *
 * @package TackQuote_Quotes
 */

declare(strict_types=1);

namespace TackQuote\Quotes\Test\Unit\Model;

use Magento\Framework\FlagManager;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use TackQuote\Quotes\Model\AskSchedule;
use TackQuote\Quotes\Model\RegistrationConfigProvider;
use TackQuote\Quotes\Model\ServerCapabilities;

/**
 * @covers \TackQuote\Quotes\Model\AskSchedule
 */
class AskScheduleTest extends TestCase
{
    private const START = 1798761600;

    /** @var array<string, mixed> The fake flag table. */
    private $flagRows = [];

    private function schedule(): AskSchedule
    {
        $flags = $this->createMock(FlagManager::class);
        $flags->method('getFlagData')->willReturnCallback(fn ($code) => $this->flagRows[$code] ?? null);
        $flags->method('saveFlag')->willReturnCallback(function ($code, $value) {
            $this->flagRows[$code] = $value;

            return true;
        });
        $flags->method('deleteFlag')->willReturnCallback(function ($code) {
            unset($this->flagRows[$code]);

            return true;
        });

        return new AskSchedule($flags, $this->createMock(LoggerInterface::class));
    }

    /**
     * Run the cron job every minute.
     *
     * @param string $question
     * @param int $every
     * @param int $minutes
     * @param callable $status Minute => null (answered) or the failed status.
     * @param string $key
     * @return int[] The minutes TackQuote was asked in.
     */
    private function cron(string $question, int $every, int $minutes, callable $status, string $key = 'k'): array
    {
        $schedule = $this->schedule();
        $asked = [];
        for ($minute = 0; $minute < $minutes; $minute++) {
            $now = self::START + $minute * 60;
            if ($schedule->isDue($question, $key, $every, $now)) {
                $asked[] = $minute;
                $schedule->asked($question, $key, $every, $status($minute), $now);
            }
        }

        return $asked;
    }

    public function testAMonthOfCronCostsAboutTwoThousandTwoHundredCallsForEachKey(): void
    {
        $month = 30 * 24 * 60;
        $answered = static fn () => null;

        $ping = count($this->cron(AskSchedule::PING, ServerCapabilities::EVERY, $month, $answered));
        $policy = count(
            $this->cron(AskSchedule::REGISTRATION, RegistrationConfigProvider::EVERY, $month, $answered)
        );

        // One more than the periods in the month: the very first run asks at once.
        self::assertEqualsWithDelta(720, $ping, 1);
        self::assertEqualsWithDelta(1440, $policy, 1);
    }

    public function testStoresAskAtDifferentMinutes(): void
    {
        $minutes = [];
        for ($store = 0; $store < 200; $store++) {
            $this->flagRows = [];
            $asked = $this->cron(AskSchedule::PING, 3600, 121, static fn () => null, 'store ' . $store);
            $minutes[] = $asked[1] % 60;
        }
        $perMinute = array_count_values($minutes);

        self::assertGreaterThan(45, count($perMinute), 'spread over the hour');
        self::assertLessThan(15, max($perMinute));
    }

    public function testNoAnswerIsRetriedAfterFiveMinutesThreeTimesThenTheNormalPace(): void
    {
        foreach ([0, 429, 500, 503] as $status) {
            $this->flagRows = [];
            $asked = $this->cron(AskSchedule::PING, 3600, 200, static fn () => $status);

            self::assertSame([0, 5, 10, 15], array_slice($asked, 0, 4));
            self::assertSame(60, $asked[5] - $asked[4], 'one try an hour while the outage lasts');
            self::assertSame(60, $asked[6] - $asked[5]);
        }
    }

    public function testAnAnswerEndsTheRetriesAndALaterOutageStartsThemAgain(): void
    {
        $asked = $this->cron(
            AskSchedule::REGISTRATION,
            1800,
            100,
            static fn ($minute) => $minute === 0 || $minute >= 40 ? 0 : null
        );

        self::assertSame([0, 5], array_slice($asked, 0, 2));
        $outage = array_values(array_filter($asked, static fn ($minute) => $minute >= 40));
        self::assertSame([5, 5, 5], [
            $outage[1] - $outage[0],
            $outage[2] - $outage[1],
            $outage[3] - $outage[2],
        ]);
    }

    public function testARefusalWaitsForTheNormalTime(): void
    {
        $asked = $this->cron(AskSchedule::PING, 3600, 130, static fn () => 401);

        self::assertSame(60, $asked[2] - $asked[1]);
        self::assertLessThanOrEqual(4, count($asked));
    }

    public function testTheWaitItAnswersIsWhenItIsDueAgain(): void
    {
        $schedule = $this->schedule();
        self::assertSame(300, $schedule->asked(AskSchedule::PING, 'k', 3600, 0, self::START));

        $wait = $schedule->asked(AskSchedule::PING, 'k', 3600, 403, self::START);
        self::assertGreaterThan(0, $wait);
        self::assertLessThanOrEqual(3600, $wait);
        self::assertFalse($schedule->isDue(AskSchedule::PING, 'k', 3600, self::START + $wait - 1));
        self::assertTrue($schedule->isDue(AskSchedule::PING, 'k', 3600, self::START + $wait));
    }

    public function testKeysAreSeparateAndAReplacedOneIsDropped(): void
    {
        $schedule = $this->schedule();
        $schedule->asked(AskSchedule::PING, 'old', 3600, null, self::START);
        self::assertTrue($schedule->isDue(AskSchedule::PING, 'new', 3600, self::START));
        self::assertTrue($schedule->isDue(AskSchedule::REGISTRATION, 'old', 1800, self::START));

        $schedule->asked(AskSchedule::PING, 'new', 3600, null, self::START + 172800);
        self::assertSame(['new'], array_keys($this->flagRows['tackquote_asked_ping']));
    }

    public function testAskNowAndATimeInTheFutureAreDue(): void
    {
        $schedule = $this->schedule();
        $schedule->asked(AskSchedule::PING, 'k', 3600, null, self::START + 86400);
        self::assertTrue($schedule->isDue(AskSchedule::PING, 'k', 3600, self::START), 'the clock went back');

        $schedule->asked(AskSchedule::PING, 'k', 3600, null, self::START);
        self::assertFalse($schedule->isDue(AskSchedule::PING, 'k', 3600, self::START));
        $schedule->askNow(AskSchedule::PING);
        self::assertTrue($schedule->isDue(AskSchedule::PING, 'k', 3600, self::START));
    }

    public function testABrokenFlagTableNeverBreaksAPageAndNeverMeansOneCallAMinute(): void
    {
        $flags = $this->createMock(FlagManager::class);
        foreach (['getFlagData', 'saveFlag', 'deleteFlag'] as $method) {
            $flags->method($method)->willThrowException(new \RuntimeException('gone away'));
        }
        $schedule = new AskSchedule($flags, $this->createMock(LoggerInterface::class));

        self::assertFalse($schedule->isDue(AskSchedule::PING, 'k', 3600, self::START));
        self::assertSame(300, $schedule->asked(AskSchedule::PING, 'k', 3600, 0, self::START));
        $schedule->askNow(AskSchedule::PING);
    }
}
