<?php
/**
 * The size and color grid on the product page: a quantity for each option, then everything
 * into the cart, or onto the quote list, at once.
 *
 * WHO ANSWERS WHAT. The store says what only it knows: the options in the merchant's order, the
 * SKUs, its own prices, stock, limits and taxes, and what is in the cart. TackQuote
 * (`POST /storefront-pricing/option-grid`) says how the options lie in a grid, the seller's own
 * smallest quantity, step and largest, and what a signed-in buyer pays: the same price
 * `POST /storefront-pricing/cart` gives Model\Enforce for the cart.
 *
 * A VISITOR'S TYPING never reaches TackQuote: it is judged from the kept layout (SellerRules).
 *
 * WHEN TACKQUOTE CANNOT BE ASKED. No grid is drawn. One already on the page keeps working on the
 * store's prices and rules, which is what the cart charges then (Model\Enforce\PriceResolver
 * falls back to the store's price as well).
 *
 * @package TackQuote_Quotes
 */

declare(strict_types=1);

namespace TackQuote\Quotes\Model\OptionGrid;

use Magento\Catalog\Helper\Image as ImageHelper;
use Magento\Catalog\Model\Product;
use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Framework\App\CacheInterface;
use Magento\Framework\Locale\FormatInterface;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Store\Model\Store;
use TackQuote\Quotes\Model\Api\StorefrontClient;
use TackQuote\Quotes\Model\B2bDisplay\DataProvider;
use TackQuote\Quotes\Model\Enforce\PriceResolver;
use TackQuote\Quotes\Model\QuoteOnlyMode;
use TackQuote\Quotes\Model\ServerCapabilities;

class GridService
{
    /** Most boxes one request may fill (the server's bound). */
    public const MAX_LINES = 100;

    /** Largest quantity in one box. */
    public const MAX_QUANTITY = 100000;

    /** Seconds the opening grid is reused: a layout alone, and one holding a buyer's prices. */
    private const LAYOUT_TTL = 1800;
    private const PRICED_TTL = 60;

    /** Seconds before a layout that got no answer is asked for again. */
    private const LAYOUT_RETRY = 60;

    private const MAX_JSON = 65536;

    /**
     * @var StorefrontClient
     */
    private $client;

    /**
     * @var ServerCapabilities
     */
    private $capabilities;

    /**
     * @var VariantReader
     */
    private $reader;

    /**
     * @var CartUnits
     */
    private $cartUnits;

    /**
     * @var StoreRules
     */
    private $storeRules;

    /**
     * @var Pricing
     */
    private $pricing;

    /**
     * @var SellerRules
     */
    private $sellerRules;

    /**
     * @var PriceResolver
     */
    private $resolver;

    /**
     * @var Text
     */
    private $text;

    /**
     * @var QuoteOnlyMode
     */
    private $quoteOnlyMode;

    /**
     * @var CheckoutSession
     */
    private $checkoutSession;

    /**
     * @var ImageHelper
     */
    private $imageHelper;

    /**
     * @var FormatInterface
     */
    private $format;

    /**
     * @var CacheInterface
     */
    private $cache;

    /**
     * @var Json
     */
    private $json;

    /**
     * @var OrderNotes
     */
    private $orderNotes;

    /**
     * @param StorefrontClient $client
     * @param ServerCapabilities $capabilities
     * @param VariantReader $reader
     * @param CartUnits $cartUnits
     * @param StoreRules $storeRules
     * @param Pricing $pricing
     * @param SellerRules $sellerRules
     * @param PriceResolver $resolver
     * @param Text $text
     * @param QuoteOnlyMode $quoteOnlyMode
     * @param CheckoutSession $checkoutSession
     * @param ImageHelper $imageHelper
     * @param FormatInterface $format
     * @param CacheInterface $cache
     * @param Json $json
     * @param OrderNotes $orderNotes
     */
    public function __construct(
        StorefrontClient $client,
        ServerCapabilities $capabilities,
        VariantReader $reader,
        CartUnits $cartUnits,
        StoreRules $storeRules,
        Pricing $pricing,
        SellerRules $sellerRules,
        PriceResolver $resolver,
        Text $text,
        QuoteOnlyMode $quoteOnlyMode,
        CheckoutSession $checkoutSession,
        ImageHelper $imageHelper,
        FormatInterface $format,
        CacheInterface $cache,
        Json $json,
        OrderNotes $orderNotes
    ) {
        $this->client = $client;
        $this->capabilities = $capabilities;
        $this->reader = $reader;
        $this->cartUnits = $cartUnits;
        $this->storeRules = $storeRules;
        $this->pricing = $pricing;
        $this->sellerRules = $sellerRules;
        $this->resolver = $resolver;
        $this->text = $text;
        $this->quoteOnlyMode = $quoteOnlyMode;
        $this->checkoutSession = $checkoutSession;
        $this->imageHelper = $imageHelper;
        $this->format = $format;
        $this->cache = $cache;
        $this->json = $json;
        $this->orderNotes = $orderNotes;
    }

    /**
     * Everything the script needs to draw the grid, or null for no grid.
     *
     * @param Product $product A product GridConfig::possible() accepts.
     * @param Store $store
     * @return array|null
     */
    public function describe(Product $product, Store $store): ?array
    {
        $storeId = (int) $store->getId();
        if (!$this->capabilities->supports(ServerCapabilities::OPTION_GRID, $storeId, true)) {
            return null;
        }
        $options = $this->reader->read($product);
        if ($options === null) {
            return null;
        }
        $shown = $this->pricing->isShown($product, $storeId);
        $email = $this->pricing->chargedBuyer($product, $this->checkoutSession->getQuote(), $storeId);
        $grid = $this->grid($this->layout($this->body($options, $email, $store), $email, $storeId));
        if ($grid === null) {
            return null;
        }

        $account = false;
        $websiteId = (int) $store->getWebsiteId();
        $labels = array_column($options['variants'], 'name', 'id');
        foreach ($grid['cells'] as $index => $cell) {
            $child = $options['products'][(int) ($cell['id'] ?? 0)] ?? null;
            if ($child === null) {
                return null;
            }
            $net = $this->accountPrice($cell);
            $account = $account || $net !== null;
            unset($cell['unitPrice'], $cell['accountPrice']);
            $cell['sku'] = (string) $child->getSku();
            $cell['name'] = $product->getName() . ' (' . $labels[$cell['id']] . ')';
            $unit = $shown ? $this->pricing->unit($child, $net, 1, $store) : null;
            if ($unit !== null) {
                $cell['unitPrice'] = $unit;
            }
            $grid['cells'][$index] = $cell + $this->storeRules->stockShown($child, $websiteId);
        }
        if (!$account) {
            unset($grid['breaks']);
        }
        $grid['currency'] = (string) $store->getCurrentCurrencyCode();
        $grid['name'] = (string) $product->getName();
        $images = $this->images($grid['cells'], $options['products']);
        if ($images !== []) {
            $grid['images'] = $images;
        }

        return [
            'status' => 'ok',
            'grid' => $grid,
            'prices' => $shown ? ($account ? 'account' : 'store') : null,
            'noPrice' => $this->pricing->isSignedIn() ? 'quote' : 'sign_in',
            'cart' => $this->canCart($product, $storeId),
            'priceFormat' => $this->format->getPriceFormat(null, $grid['currency']),
            'text' => $this->text->all(),
        ];
    }

    /**
     * May this shopper put the product in the cart at all?
     *
     * @param Product $product
     * @param int $storeId
     * @return bool
     */
    public function canCart(Product $product, int $storeId): bool
    {
        return !$this->quoteOnlyMode->appliesToProduct($product, $storeId) && $product->isSalable();
    }

    /**
     * The typed boxes priced and checked, or null when the product has no grid now.
     *
     * @param Product $product
     * @param array<int,int> $lines Child id => units.
     * @param Store $store
     * @return array|null
     */
    public function evaluate(Product $product, array $lines, Store $store): ?array
    {
        $options = $this->reader->read($product);
        if ($options === null) {
            return null;
        }
        $quote = $this->checkoutSession->getQuote();
        $inCart = $this->cartUnits->of($quote, $product, array_keys($options['products']));
        $out = ['lines' => [], 'problems' => [], 'notes' => [], 'cart' => $this->cartAnswer($inCart['priced'])];
        if ($lines === []) {
            return $out;
        }
        if (count($lines) > self::MAX_LINES) {
            foreach ($lines as $id => $quantity) {
                $out['lines'][] = ['id' => (string) $id, 'quantity' => $quantity];
            }
            $out['problems'][] = [
                'id' => null,
                'code' => 'TOO_MANY_LINES',
                'message' => (string) __('Fill in at most %1 options at a time.', self::MAX_LINES),
                'blocks' => 'all',
            ];

            return $out;
        }

        $storeId = (int) $store->getId();
        $shown = $this->pricing->isShown($product, $storeId);
        $email = $this->pricing->chargedBuyer($product, $quote, $storeId);
        $answer = $email === ''
            ? $this->judgedHere($options, $lines, $store)
            : $this->ask($this->body($options, $email, $store, $lines, $inCart), $storeId);
        if (($answer['status'] ?? '') === 'none') {
            return null;
        }

        $answered = is_array($answer['answer'] ?? null) ? $answer['answer'] : [];
        if ($email !== '' && $answered !== []) {
            $this->resolver->rememberTogether($storeId);
        }
        $net = [];
        foreach (is_array($answered['lines'] ?? null) ? $answered['lines'] : [] as $line) {
            $net[(int) ($line['id'] ?? 0)] = is_array($line) ? $this->accountPrice($line) : null;
        }
        $problems = is_array($answered['problems'] ?? null) ? $answered['problems'] : [];
        $judged = array_filter(array_column($problems, 'id'));
        $canCart = $this->canCart($product, $storeId);
        $total = 0.0;
        $unpriced = 0;
        foreach ($lines as $id => $quantity) {
            $line = ['id' => (string) $id, 'quantity' => $quantity];
            $child = $options['products'][$id] ?? null;
            $inLine = $inCart['line'][$id] ?? 0;
            $unit = $shown && $child !== null
                ? $this->pricing->unit($child, $net[$id] ?? null, $quantity + $inLine, $store)
                : null;
            if ($unit !== null) {
                $line['unitPrice'] = $unit;
                $line['lineTotal'] = round($unit * $quantity, 2);
                $total += $line['lineTotal'];
            } else {
                $unpriced++;
            }
            $out['lines'][] = $line;
            // One sentence for a box: the seller's rule first.
            if (in_array((string) $id, $judged, true)) {
                continue;
            }
            $problem = $child === null
                ? $this->storeRules->say($id, 'NOT_AVAILABLE', null, 0, 'all')
                : ($canCart ? $this->storeRules->problem(
                    $child,
                    $quantity,
                    $inLine,
                    $inCart['all'][$id] ?? 0,
                    (int) $store->getWebsiteId()
                ) : null);
            if ($problem !== null) {
                $problems[] = $problem;
            }
        }
        $out['problems'] = array_values($problems);
        $out['notes'] = $this->orderNotes->of($answered, $storeId);
        if ($shown) {
            $out['unpriced'] = $unpriced;
            if ($unpriced === 0) {
                $out['total'] = round($total, 2);
            }
        }

        return $out;
    }

    /**
     * The posted `[{id, quantity}]` JSON as child id => units.
     *
     * One line more than allowed is kept, so the shopper can be told instead of some of what was
     * typed being left out without a word.
     *
     * @param mixed $json
     * @return array<int, int>
     */
    public function parseLines($json): array
    {
        if (!is_string($json) || $json === '' || strlen($json) > self::MAX_JSON) {
            return [];
        }
        try {
            $rows = $this->json->unserialize($json);
        } catch (\InvalidArgumentException $e) {
            return [];
        }
        $lines = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            $id = is_array($row) && is_scalar($row['id'] ?? null) ? (int) $row['id'] : 0;
            $quantity = is_array($row) && is_numeric($row['quantity'] ?? null) ? (int) $row['quantity'] : 0;
            if ($id < 1 || $quantity < 1) {
                continue;
            }
            $lines[$id] = min(self::MAX_QUANTITY, ($lines[$id] ?? 0) + $quantity);
            if (count($lines) > self::MAX_LINES) {
                break;
            }
        }

        return $lines;
    }

    /**
     * The cart as the grid reads it.
     *
     * @param array<int,int> $units
     * @return array{units: object, count: int}
     */
    public function cartAnswer(array $units): array
    {
        return ['units' => (object) $units, 'count' => array_sum($units)];
    }

    /**
     * The request TackQuote gets. With `$lines` it prices and checks them.
     *
     * @param array $options VariantReader::read().
     * @param string $email The buyer to price for, or ''.
     * @param Store $store
     * @param array<int,int> $lines
     * @param array $inCart CartUnits::of().
     * @return array
     */
    private function body(array $options, string $email, Store $store, array $lines = [], array $inCart = []): array
    {
        $body = [
            'options' => $options['options'],
            'variants' => $options['variants'],
            'currency' => strtoupper((string) $store->getCurrentCurrencyCode()),
        ];
        if ($lines !== []) {
            // An option the page no longer shows counts toward the price while it is in the cart.
            $room = max(0, VariantReader::MAX_VARIANTS - count($body['variants']));
            $beside = $this->reader->beside($options, $inCart['chosen'] ?? []);
            array_push($body['variants'], ...array_slice($beside, 0, $room));
        }
        foreach ($body['variants'] as $index => $variant) {
            $units = $inCart['priced'][(int) $variant['id']] ?? 0;
            if ($units > 0) {
                $body['variants'][$index]['inCart'] = $units;
            }
        }
        if ($email !== '') {
            $body['buyerEmail'] = $email;
        }
        foreach ($lines as $id => $quantity) {
            $body['lines'][] = ['id' => (string) $id, 'quantity' => $quantity];
        }

        return $body;
    }

    /**
     * Whether checking what this shopper typed is a request to TackQuote.
     *
     * @param Product $product
     * @param Store $store
     * @return bool
     */
    public function asksOnCheck(Product $product, Store $store): bool
    {
        return $this->pricing->chargedBuyer(
            $product,
            $this->checkoutSession->getQuote(),
            (int) $store->getId()
        ) !== '';
    }

    /**
     * A visitor's typed boxes, judged from the kept layout.
     *
     * @param array $options VariantReader::read().
     * @param array<int,int> $lines
     * @param Store $store
     * @return array As TackQuote answers a check; without prices. [] when no layout can be had.
     */
    private function judgedHere(array $options, array $lines, Store $store): array
    {
        $layout = $this->layout($this->body($options, '', $store), '', (int) $store->getId());
        $grid = $this->grid($layout);

        return $grid === null ? $layout : ['answer' => ['problems' => $this->sellerRules->problems($grid, $lines)]];
    }

    /**
     * The opening grid, kept for a short time. Only what a page shows: a buyer's check asks afresh.
     *
     * @param array $body
     * @param string $email
     * @param int $storeId
     * @return array TackQuote's answer, [] without one.
     */
    private function layout(array $body, string $email, int $storeId): array
    {
        // Hashed because it includes an email address.
        $key = 'tackquote_option_grid_' . hash('sha256', $storeId . "\n" . $this->json->serialize($body));
        $cached = $this->cache->load($key);
        if (is_string($cached) && $cached !== '') {
            try {
                return (array) $this->json->unserialize($cached);
            } catch (\InvalidArgumentException $e) {
                $this->cache->remove($key);
            }
        }
        $answer = $this->ask($body, $storeId);
        // Nothing to draw is kept as well, for a minute: a page of visitors asks once.
        $ttl = $email === '' ? self::LAYOUT_TTL : self::PRICED_TTL;
        $this->cache->save(
            (string) $this->json->serialize($answer),
            $key,
            [DataProvider::CACHE_TAG],
            $this->grid($answer) !== null ? $ttl : self::LAYOUT_RETRY
        );

        return $answer;
    }

    /**
     * The grid in an answer, or null.
     *
     * @param mixed $answer
     * @return array|null
     */
    private function grid($answer): ?array
    {
        $grid = is_array($answer) ? ($answer['grid'] ?? null) : null;

        return is_array($grid) && is_array($grid['cells'] ?? null) && $grid['cells'] !== [] ? $grid : null;
    }

    /**
     * Ask TackQuote; [] when it cannot be asked.
     *
     * No grid when it no longer offers one: the cart may charge line by line then, which this
     * price would not match.
     *
     * @param array $body
     * @param int $storeId
     * @return array
     */
    private function ask(array $body, int $storeId): array
    {
        $answer = $this->client->optionGrid($body, $storeId);
        if ($answer['ok']) {
            return is_array($answer['data'] ?? null) ? $answer['data'] : [];
        }
        if (in_array((int) $answer['status'], [403, 404], true)) {
            // No longer offered to this account: the next page asks the ping again.
            $this->capabilities->forget($storeId);

            return ['status' => 'none'];
        }

        return [];
    }

    /**
     * The buyer's own net price on a cell or line, or null.
     *
     * @param array $row
     * @return float|null
     */
    private function accountPrice(array $row): ?float
    {
        $price = $row['unitPrice'] ?? null;

        return ($row['accountPrice'] ?? false) === true && (is_int($price) || is_float($price)) && $price >= 0
            ? (float) $price
            : null;
    }

    /**
     * One small picture for each row, when the rows have different ones.
     *
     * @param array $cells
     * @param array<int,Product> $products
     * @return array Row => URL or null; empty without pictures.
     */
    private function images(array $cells, array $products): array
    {
        $files = [];
        foreach (array_values($cells) as $index => $cell) {
            $child = $products[(int) $cell['id']];
            $file = (string) $child->getData('thumbnail');
            $file = $file === 'no_selection' ? '' : $file;
            $row = (int) ($cell['row'] ?? $index);
            if (!isset($files[$row])) {
                $files[$row] = ['file' => $file, 'child' => $child];
            } elseif ($files[$row]['file'] !== $file) {
                return []; // The picture belongs to the other option.
            }
        }
        if (count(array_unique(array_filter(array_column($files, 'file')))) < 2) {
            return [];
        }
        ksort($files);

        return array_map(function (array $row): ?string {
            return $row['file'] === ''
                ? null
                : (string) $this->imageHelper->init($row['child'], 'product_page_image_small')->getUrl();
        }, array_values($files));
    }
}
