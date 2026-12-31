<?php
/**
 * The product page's size and color grid: an empty element and the script that fills it.
 *
 * Nothing about the shopper, no price and no stock is in the HTML, so the page stays in the
 * full-page cache. Whether TackQuote offers the grid is asked when it is about to be seen, not
 * here: a page cached while the server could not be reached would keep the wrong answer.
 *
 * @package TackQuote_Quotes
 */

declare(strict_types=1);

namespace TackQuote\Quotes\Block;

use Magento\Catalog\Helper\Data as CatalogHelper;
use Magento\Framework\View\Element\Template;
use Magento\Framework\View\Element\Template\Context;
use TackQuote\Quotes\Model\OptionGrid\GridConfig;

class OptionGrid extends Template
{
    /**
     * @var CatalogHelper
     */
    private $catalogHelper;

    /**
     * @var GridConfig
     */
    private $gridConfig;

    /**
     * @param Context $context
     * @param CatalogHelper $catalogHelper
     * @param GridConfig $gridConfig
     * @param array $data
     */
    public function __construct(
        Context $context,
        CatalogHelper $catalogHelper,
        GridConfig $gridConfig,
        array $data = []
    ) {
        parent::__construct($context, $data);
        $this->catalogHelper = $catalogHelper;
        $this->gridConfig = $gridConfig;
    }

    /**
     * The id of the product a grid may be drawn for, or 0.
     *
     * @return int
     */
    public function getGridProductId(): int
    {
        if (!$this->gridConfig->isEnabled((int) $this->_storeManager->getStore()->getId())) {
            return 0;
        }
        $product = $this->catalogHelper->getProduct();

        return $product !== null && $this->gridConfig->possible($product) ? (int) $product->getId() : 0;
    }

    /**
     * The addresses the script uses.
     *
     * @return array<string, string>
     */
    public function getUrls(): array
    {
        return [
            'gridUrl' => $this->getUrl('tackquote/grid/show'),
            'checkUrl' => $this->getUrl('tackquote/grid/check'),
            'addUrl' => $this->getUrl('tackquote/grid/add'),
            'cartUrl' => $this->getUrl('checkout/cart'),
        ];
    }
}
