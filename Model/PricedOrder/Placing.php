<?php
/**
 * True only while this request is placing an accepted quote. One shared instance per request.
 *
 * Model\Carrier\AgreedShipping offers its free delivery method only then, so no shopper can
 * ever see or choose it.
 *
 * @package TackQuote_Quotes
 */

declare(strict_types=1);

namespace TackQuote\Quotes\Model\PricedOrder;

class Placing
{
    /**
     * @var bool
     */
    private $on = false;

    /**
     * An accepted quote is being placed from here on.
     *
     * @return void
     */
    public function start(): void
    {
        $this->on = true;
    }

    /**
     * No accepted quote is being placed any more.
     *
     * @return void
     */
    public function stop(): void
    {
        $this->on = false;
    }

    /**
     * Whether an accepted quote is being placed.
     *
     * @return bool
     */
    public function isOn(): bool
    {
        return $this->on;
    }
}
