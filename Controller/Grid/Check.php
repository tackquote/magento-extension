<?php
/**
 * `POST /tackquote/grid/check`: prices and checks what is typed. It adds nothing anywhere.
 *
 * @package TackQuote_Quotes
 */

declare(strict_types=1);

namespace TackQuote\Quotes\Controller\Grid;

use Magento\Framework\App\Action\HttpPostActionInterface;
use TackQuote\Quotes\Model\OptionGrid\GridService;

class Check implements HttpPostActionInterface
{
    /** Requests per client in five minutes. */
    private const MAX_REQUESTS = 300;

    /** Those that ask TackQuote, for a signed-in buyer's own prices. */
    private const MAX_PRICED = 120;

    /**
     * @var Context
     */
    private $context;

    /**
     * @var GridService
     */
    private $service;

    /**
     * @param Context $context
     * @param GridService $service
     */
    public function __construct(Context $context, GridService $service)
    {
        $this->context = $context;
        $this->service = $service;
    }

    /**
     * @inheritDoc
     */
    public function execute()
    {
        if ($this->context->isLimited('gridcheck', self::MAX_REQUESTS)) {
            return $this->context->answer(['code' => 'rate_limited'], 429);
        }
        $store = $this->context->store();
        $product = $store !== null ? $this->context->product($store) : null;
        $lines = $this->context->lines();
        if ($product !== null && $lines !== [] && $this->service->asksOnCheck($product, $store)
            && $this->context->isLimited('gridpriced', self::MAX_PRICED)
        ) {
            return $this->context->answer(['code' => 'rate_limited'], 429);
        }
        $answer = $product !== null ? $this->service->evaluate($product, $lines, $store) : null;

        return $answer !== null
            ? $this->context->answer($answer)
            : $this->context->answer(['code' => 'grid_unavailable'], 503);
    }
}
