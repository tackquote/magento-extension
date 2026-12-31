<?php
/**
 * `POST /tackquote/grid/show`: the size and color grid of one product, for this shopper.
 *
 * @package TackQuote_Quotes
 */

declare(strict_types=1);

namespace TackQuote\Quotes\Controller\Grid;

use Magento\Framework\App\Action\HttpPostActionInterface;
use TackQuote\Quotes\Model\OptionGrid\GridService;

class Show implements HttpPostActionInterface
{
    /** Requests per client in five minutes. */
    private const MAX_REQUESTS = 60;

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
        if ($this->context->isLimited('gridshow', self::MAX_REQUESTS)) {
            return $this->context->answer(['code' => 'rate_limited'], 429);
        }
        $store = $this->context->store();
        $product = $store !== null ? $this->context->product($store) : null;
        $answer = $product !== null ? $this->service->describe($product, $store) : null;

        return $this->context->answer($answer ?? ['status' => 'none']);
    }
}
