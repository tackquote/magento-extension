<?php
/**
 * What the grid's three endpoints share: who may ask, how often, about which product, and how
 * they answer.
 *
 * POST only, with the session's `form_key`: Magento checks it for every non-GET action
 * (developer.adobe.com/commerce/php/development/security/cross-site-request-forgery). No answer
 * may be stored: it holds this shopper's prices and cart.
 *
 * @package TackQuote_Quotes
 */

declare(strict_types=1);

namespace TackQuote\Quotes\Controller\Grid;

use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\Json as JsonResult;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use TackQuote\Quotes\Model\OptionGrid\GridConfig;
use TackQuote\Quotes\Model\OptionGrid\GridService;
use TackQuote\Quotes\Model\SubmissionThrottle;

class Context
{
    /** Seconds one client's requests are counted over. */
    private const WINDOW = 300;

    /**
     * @var RequestInterface
     */
    private $request;

    /**
     * @var JsonFactory
     */
    private $jsonFactory;

    /**
     * @var StoreManagerInterface
     */
    private $storeManager;

    /**
     * @var ProductRepositoryInterface
     */
    private $productRepository;

    /**
     * @var GridConfig
     */
    private $gridConfig;

    /**
     * @var GridService
     */
    private $service;

    /**
     * @var SubmissionThrottle
     */
    private $throttle;

    /**
     * @param RequestInterface $request
     * @param JsonFactory $jsonFactory
     * @param StoreManagerInterface $storeManager
     * @param ProductRepositoryInterface $productRepository
     * @param GridConfig $gridConfig
     * @param GridService $service
     * @param SubmissionThrottle $throttle
     */
    public function __construct(
        RequestInterface $request,
        JsonFactory $jsonFactory,
        StoreManagerInterface $storeManager,
        ProductRepositoryInterface $productRepository,
        GridConfig $gridConfig,
        GridService $service,
        SubmissionThrottle $throttle
    ) {
        $this->request = $request;
        $this->jsonFactory = $jsonFactory;
        $this->storeManager = $storeManager;
        $this->productRepository = $productRepository;
        $this->gridConfig = $gridConfig;
        $this->service = $service;
        $this->throttle = $throttle;
    }

    /**
     * Has this client asked too often?
     *
     * @param string $bucket Lower-case letters only.
     * @param int $max Requests per window.
     * @return bool
     */
    public function isLimited(string $bucket, int $max): bool
    {
        return $this->throttle->isExceededFor($bucket, $max, self::WINDOW);
    }

    /**
     * The store view asked on, or null.
     *
     * @return Store|null
     */
    public function store(): ?Store
    {
        $store = $this->storeManager->getStore();

        return $store instanceof Store ? $store : null;
    }

    /**
     * The product asked about, when this store shows it and it may have a grid.
     *
     * @param Store $store
     * @return Product|null
     */
    public function product(Store $store): ?Product
    {
        $storeId = (int) $store->getId();
        $id = (int) $this->request->getParam('product_id', 0);
        if ($id < 1 || !$this->gridConfig->isEnabled($storeId)) {
            return null;
        }
        try {
            $product = $this->productRepository->getById($id, false, $storeId);
        } catch (NoSuchEntityException $e) {
            return null;
        }

        return $product instanceof Product
            && $this->gridConfig->possible($product)
            && $product->isVisibleInSiteVisibility()
            && in_array((int) $store->getWebsiteId(), array_map('intval', (array) $product->getWebsiteIds()), true)
            ? $product
            : null;
    }

    /**
     * The typed boxes: child id => units.
     *
     * @return array<int, int>
     */
    public function lines(): array
    {
        return $this->service->parseLines($this->request->getParam('lines', ''));
    }

    /**
     * An answer no cache may keep.
     *
     * @param array $data
     * @param int $status
     * @return JsonResult
     */
    public function answer(array $data, int $status = 200): JsonResult
    {
        $result = $this->jsonFactory->create();
        $result->setHeader('Cache-Control', 'no-store, private', true);
        $result->setHttpResponseCode($status);

        return $result->setData($data);
    }
}
