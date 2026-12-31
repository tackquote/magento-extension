<?php
/**
 * The seller's order limits a cart would break, told while the shopper types in the grid.
 *
 * Only what this store really applies: the switch and the kinds of limit are the ones
 * Model\Enforce\OrderLimitChecker refuses with. The script writes them as text, never as markup.
 *
 * @package TackQuote_Quotes
 */

declare(strict_types=1);

namespace TackQuote\Quotes\Model\OptionGrid;

use TackQuote\Quotes\Model\Config;
use TackQuote\Quotes\Model\Enforce\OrderLimitChecker;

class OrderNotes
{
    /** Most sentences under the grid, and the longest (characters). */
    private const MOST = 5;
    private const LONGEST = 500;

    /**
     * @var Config
     */
    private $config;

    /**
     * @param Config $config
     */
    public function __construct(Config $config)
    {
        $this->config = $config;
    }

    /**
     * The sentences to show, none when the store does not apply order limits.
     *
     * @param array $answer TackQuote's `answer`; an older server sends no notes.
     * @param int $storeId
     * @return string[]
     */
    public function of(array $answer, int $storeId): array
    {
        if (!$this->config->isEnforceOrderLimitsEnabled($storeId)) {
            return [];
        }
        $types = is_array($answer['noteTypes'] ?? null) ? $answer['noteTypes'] : [];
        $notes = [];
        foreach (is_array($answer['notes'] ?? null) ? $answer['notes'] : [] as $index => $note) {
            if (!is_string($note) || !in_array($types[$index] ?? null, OrderLimitChecker::ENFORCED_TYPES, true)) {
                continue;
            }
            $note = mb_substr(trim($note), 0, self::LONGEST);
            if ($note !== '') {
                $notes[] = $note;
            }
        }

        return array_slice($notes, 0, self::MOST);
    }
}
