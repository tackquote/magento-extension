<?php
/**
 * When Magento cron may ask TackQuote for its two housekeeping answers again.
 *
 * `ping` and `registration-config` count toward the seller's monthly API calls, so each is
 * asked at a fixed pace per API key (not per store view), whatever the cron schedule is:
 *
 *   - normal pace: once in every `$every` seconds, at a moment inside that period taken from a
 *     hash of the API key and the question. It never changes for a store, and different stores
 *     get different minutes, so they do not all call at once;
 *   - no answer (no connection, 429 or 5xx): again after RETRY_AFTER, at most RETRIES times, then the
 *     normal pace;
 *   - refused (401, 403 and so on): the normal pace, because asking again soon changes nothing.
 *
 * Kept in Magento's flag table and not in the cache, so a `cache:flush` or a cache that does
 * not store cannot turn the one-minute cron schedule into one call a minute.
 *
 * @package TackQuote_Quotes
 */

declare(strict_types=1);

namespace TackQuote\Quotes\Model;

use Magento\Framework\FlagManager;
use Psr\Log\LoggerInterface;

class AskSchedule
{
    public const PING = 'ping';
    public const REGISTRATION = 'registration';

    public const RETRY_AFTER = 300;
    public const RETRIES = 3;

    /** The flag rows: one per question, holding a time and a count for each API key's hash. */
    private const FLAG_PREFIX = 'tackquote_asked_';

    /** A key not asked about for this long (replaced or removed) is dropped from the row. */
    private const FORGET_AFTER = 172800;

    /**
     * @var FlagManager
     */
    private $flags;

    /**
     * @var LoggerInterface
     */
    private $logger;

    /**
     * @param FlagManager $flags
     * @param LoggerInterface $logger
     */
    public function __construct(FlagManager $flags, LoggerInterface $logger)
    {
        $this->flags = $flags;
        $this->logger = $logger;
    }

    /**
     * Whether it is time to ask again. True when never asked.
     *
     * @param string $question One of the constants above.
     * @param string $credentials Config::getCredentialsHash().
     * @param int $every Seconds between two questions at the normal pace.
     * @param int|null $now
     * @return bool
     */
    public function isDue(string $question, string $credentials, int $every, ?int $now = null): bool
    {
        $now = $now ?? time();
        try {
            $last = $this->read($question)[$credentials] ?? null;
        } catch (\Throwable $e) {
            // Unknown is "not now": the other answer would be a call every minute.
            $this->logger->debug('TackQuote: the time of the last check could not be read: ' . $e->getMessage());

            return false;
        }

        return $last === null
            || $last['at'] > $now
            || $now >= $this->next($question, $credentials, $every, $last);
    }

    /**
     * Record that TackQuote was asked just now.
     *
     * @param string $question
     * @param string $credentials
     * @param int $every
     * @param int|null $status Null when it answered; else the HTTP status, 0 for no answer.
     * @param int|null $now
     * @return int Seconds until the next question.
     */
    public function asked(
        string $question,
        string $credentials,
        int $every,
        ?int $status = null,
        ?int $now = null
    ): int {
        $now = $now ?? time();
        $silent = $status !== null && ($status === 0 || $status === 429 || $status >= 500);
        $entry = ['at' => $now, 'silent' => $silent ? 1 : 0];
        try {
            $all = $this->read($question);
            if ($silent) {
                $entry['silent'] += $all[$credentials]['silent'] ?? 0;
            }
            $all = array_filter($all, static fn ($row) => $row['at'] > $now - self::FORGET_AFTER);
            $all[$credentials] = $entry;
            $this->flags->saveFlag(self::FLAG_PREFIX . $question, $all);
        } catch (\Throwable $e) {
            // Runs while a page renders when the cache is cold: it must never break the page.
            $this->logger->debug('TackQuote: the time of this check could not be saved: ' . $e->getMessage());
        }

        return max(1, $this->next($question, $credentials, $every, $entry) - $now);
    }

    /**
     * Ask again at the next cron run, for every API key: the settings were saved.
     *
     * @param string $question
     * @return void
     */
    public function askNow(string $question): void
    {
        try {
            $this->flags->deleteFlag(self::FLAG_PREFIX . $question);
        } catch (\Throwable $e) {
            $this->logger->debug('TackQuote: the time of the last check could not be reset: ' . $e->getMessage());
        }
    }

    /**
     * The moment of the next question.
     *
     * @param string $question
     * @param string $credentials
     * @param int $every
     * @param array $last `at` and `silent`, as read() gives them.
     * @return int
     */
    private function next(string $question, string $credentials, int $every, array $last): int
    {
        if ($last['silent'] > 0 && $last['silent'] <= self::RETRIES) {
            return $last['at'] + self::RETRY_AFTER;
        }
        $offset = (int) hexdec(substr(hash('sha256', $question . "\n" . $credentials), 0, 8)) % $every;

        return $last['at'] - (($last['at'] - $offset) % $every) + $every;
    }

    /**
     * The saved times, by credentials hash.
     *
     * @param string $question
     * @return array<string, array{at: int, silent: int}>
     */
    private function read(string $question): array
    {
        $rows = [];
        foreach ((array) $this->flags->getFlagData(self::FLAG_PREFIX . $question) as $credentials => $row) {
            if (is_array($row) && isset($row['at'])) {
                $rows[(string) $credentials] = ['at' => (int) $row['at'], 'silent' => (int) ($row['silent'] ?? 0)];
            }
        }

        return $rows;
    }
}
