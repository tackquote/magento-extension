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
     * @param string $reason
     * @param int|null $position
     */
    public function __construct(string $reason, ?int $position = null)
    {
        parent::__construct($reason);
        $this->reason = $reason;
        $this->position = $position;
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
