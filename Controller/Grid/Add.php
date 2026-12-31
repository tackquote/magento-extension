<?php
/**
 * `POST /tackquote/grid/add`: puts the typed quantities in the cart.
 *
 * @package TackQuote_Quotes
 */

declare(strict_types=1);

namespace TackQuote\Quotes\Controller\Grid;

use Magento\Framework\App\Action\HttpPostActionInterface;
use TackQuote\Quotes\Model\OptionGrid\CartAdder;
use TackQuote\Quotes\Model\OptionGrid\GridService;

class Add implements HttpPostActionInterface
{
    /** Requests per client in five minutes. */
    private const MAX_REQUESTS = 30;

    /**
     * @var Context
     */
    private $context;

    /**
     * @var CartAdder
     */
    private $adder;

    /**
     * @param Context $context
     * @param CartAdder $adder
     */
    public function __construct(Context $context, CartAdder $adder)
    {
        $this->context = $context;
        $this->adder = $adder;
    }

    /**
     * @inheritDoc
     */
    public function execute()
    {
        if ($this->context->isLimited('gridadd', self::MAX_REQUESTS)) {
            return $this->context->answer(['code' => 'rate_limited'], 429);
        }
        $store = $this->context->store();
        $product = $store !== null ? $this->context->product($store) : null;
        $lines = $this->context->lines();
        $answer = $product !== null && $lines !== [] && count($lines) <= GridService::MAX_LINES
            ? $this->adder->add($product, $lines)
            : null;

        return $answer !== null
            ? $this->context->answer($answer)
            : $this->context->answer(['code' => 'grid_unavailable'], 503);
    }
}
