<?php
/**
 * Why an accepted quote was not placed: a code of Api\Data\PricedOrderResultInterface, and the line.
 *
 * @package TackQuote_Quotes
 */

declare(strict_types=1);

namespace TackQuote\Quotes\Model\PricedOrder;

class Refused extends \DomainException
{
    /**
     * @var string
     */
    private $reason;

    /**
     * @var int|null
     */
    private $position;

    /**
     * @var string
     */
    private $field;

    /**
     * @param string $reason
     * @param int|null $position
     * @param string $field What was wrong, for the log.
     */
    public function __construct(string $reason, ?int $position = null, string $field = '')
    {
        parent::__construct($reason);
        $this->reason = $reason;
        $this->position = $position;
        $this->field = $field;
    }

    /**
     * One line for Magento's log: never a value of the quote, which can be a person's email.
     *
     * @return string
     */
    public function forLog(): string
    {
        return $this->reason
            . ($this->field === '' ? '' : ' (' . $this->field . ')')
            . ($this->position === null ? '' : ', line ' . ($this->position + 1));
    }

    /**
     * The part of the order that was wrong: a name of a field, never a value.
     *
     * @return string
     */
    public function getField(): string
    {
        return $this->field;
    }

    /**
     * The code TackQuote turns into a sentence.
     *
     * @return string
     */
    public function getReason(): string
    {
        return $this->reason;
    }

    /**
     * The line it is about, counted from 0.
     *
     * @return int|null
     */
    public function getPosition(): ?int
    {
        return $this->position;
    }
}
