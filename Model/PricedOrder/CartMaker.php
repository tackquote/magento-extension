<?php
/**
 * The cart of an accepted quote, ready to be placed, or a refusal naming the line.
 *
 * THE PRICE is the line's custom price, as Magento's own admin order editor sets it. The store's
 * cart price rules do not touch it: `no_discount` makes Magento\SalesRule\Model\Quote\Discount
 * ::collect() skip the line (2.4.8). Never super mode: the stock check stays on.
 *
 * THE TOTAL. Magento adds the cart up itself and rounds a price to two decimals on the way
 * (Magento\Tax\Model\Calculation\AbstractAggregateCalculator), and the store may add tax or a
 * fee. So every line and the whole cart are compared with the amounts the buyer accepted BEFORE
 * the order is placed, and anything else is refused.
 *
 * The cart is never active: it is nobody's shopping cart, and no reminder is sent for it.
 *
 * @package TackQuote_Quotes
 */

declare(strict_types=1);

namespace TackQuote\Quotes\Model\PricedOrder;

use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Item;
use Magento\Quote\Model\QuoteFactory;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;
use TackQuote\Quotes\Api\Data\PricedOrderInterface;
use TackQuote\Quotes\Api\Data\PricedOrderLineInterface;
use TackQuote\Quotes\Model\Carrier\AgreedShipping;
use TackQuote\Quotes\Model\Config;
use TackQuote\Quotes\Model\Enforce\CustomPriceApplier;

class CartMaker
{
    /** Offline, no money is taken: TackQuote collects the payment or the seller does. */
    private const PAYMENT = 'checkmo';

    /** The only method Magento allows on an order of 0. */
    private const PAYMENT_ZERO = 'free';

    /** Two amounts closer than this are the same (DECIMAL with four decimals). */
    private const EPSILON = 0.00005;

    /**
     * @var ProductRepositoryInterface
     */
    private $productRepository;

    /**
     * @var CartRepositoryInterface
     */
    private $cartRepository;

    /**
     * @var QuoteFactory
     */
    private $cartFactory;

    /**
     * @var StoreManagerInterface
     */
    private $storeManager;

    /**
     * @var Config
     */
    private $config;

    /**
     * @var AddressFiller
     */
    private $addressFiller;

    /**
     * @var LoggerInterface
     */
    private $logger;

    /**
     * @param ProductRepositoryInterface $productRepository
     * @param CartRepositoryInterface $cartRepository
     * @param QuoteFactory $cartFactory
     * @param StoreManagerInterface $storeManager
     * @param Config $config
     * @param AddressFiller $addressFiller
     * @param LoggerInterface $logger
     */
    public function __construct(
        ProductRepositoryInterface $productRepository,
        CartRepositoryInterface $cartRepository,
        QuoteFactory $cartFactory,
        StoreManagerInterface $storeManager,
        Config $config,
        AddressFiller $addressFiller,
        LoggerInterface $logger
    ) {
        $this->productRepository = $productRepository;
        $this->cartRepository = $cartRepository;
        $this->cartFactory = $cartFactory;
        $this->storeManager = $storeManager;
        $this->config = $config;
        $this->addressFiller = $addressFiller;
        $this->logger = $logger;
    }

    /**
     * Why this store cannot place any order at agreed prices, or null when it can.
     *
     * A store that enters prices including tax reads a custom price as including tax too, and a
     * quoted price is before tax.
     *
     * @return string|null
     */
    public function unsupported(): ?string
    {
        $storeId = (int) $this->storeManager->getStore()->getId();

        return $this->config->catalogPricesIncludeTax($storeId) ? 'tax_included' : null;
    }

    /**
     * Build, price, add up and save the cart. A cart that is refused is deleted again.
     *
     * @param PricedOrderInterface $order Checked by OrderCheck.
     * @return Quote
     * @throws Refused
     */
    public function make(PricedOrderInterface $order): Quote
    {
        $reason = $this->unsupported();
        if ($reason !== null) {
            throw new Refused($reason);
        }
        $store = $this->storeManager->getStore();
        $currency = (string) $order->getCurrency();
        if (strtoupper((string) $store->getBaseCurrencyCode()) !== $currency
            || strtoupper((string) $store->getCurrentCurrencyCode()) !== $currency
        ) {
            throw new Refused('currency');
        }

        $storeId = (int) $store->getId();
        $lines = array_values($order->getLines());
        $products = [];
        foreach ($lines as $position => $line) {
            $products[$position] = $this->product($line, $position, $storeId);
        }

        $cart = $this->cartFactory->create();
        $cart->setStoreId($storeId);
        $cart->setIsActive(false);
        $cart->setCustomerIsGuest(true);
        $cart->setCustomerGroupId(0);
        $cart->setCheckoutMethod('guest');
        $cart->setCustomerEmail((string) $order->getEmail());
        $cart->setCustomerFirstname((string) $order->getFirstName());
        $cart->setCustomerLastname((string) $order->getLastName());

        $items = [];
        foreach ($lines as $position => $line) {
            $items[$position] = $this->add($cart, $products[$position], $line, $position);
        }
        $this->addressFiller->fill($cart, $order);
        try {
            $this->finish($cart, $items, $order);
        } catch (\Exception $e) {
            $this->discard($cart);
            throw $e;
        }

        return $cart;
    }

    /**
     * Delete a cart that no order is placed from. Nobody can see it, so a failure is only logged.
     *
     * @param Quote $cart
     * @return void
     */
    public function discard(Quote $cart): void
    {
        if (!$cart->getId()) {
            return;
        }
        try {
            $this->cartRepository->delete($cart);
        } catch (\Exception $e) {
            $this->logger->warning('TackQuote: a refused cart was not deleted: ' . $e->getMessage());
        }
    }

    /**
     * Save, add up, compare with what the buyer accepted and choose the payment method.
     *
     * @param Quote $cart
     * @param Item[] $items By line position.
     * @param PricedOrderInterface $order
     * @return void
     * @throws Refused
     */
    private function finish(Quote $cart, array $items, PricedOrderInterface $order): void
    {
        // Saved once before adding up: the totals tell lines apart by their id.
        $this->cartRepository->save($cart);

        if (!$cart->isVirtual()) {
            $address = $cart->getShippingAddress();
            $address->setLimitCarrier(AgreedShipping::CODE);
            $address->setShippingMethod(AgreedShipping::CODE . '_' . AgreedShipping::METHOD);
            $address->setCollectShippingRates(true);
        }
        $cart->setTotalsCollectedFlag(false);
        $cart->collectTotals();
        $this->compare($cart, $items, $order);
        $this->pay($cart);
        $cart->setTotalsCollectedFlag(false);
        $cart->collectTotals();
        $this->cartRepository->save($cart);
        // Again after the save: this is what becomes the order.
        $this->compare($cart, $items, $order);
    }

    /**
     * The product of a line, or a refusal.
     *
     * @param PricedOrderLineInterface $line
     * @param int $position
     * @param int $storeId
     * @return Product
     * @throws Refused
     */
    private function product(PricedOrderLineInterface $line, int $position, int $storeId): Product
    {
        $product = $this->load(trim((string) $line->getSku()), $storeId);
        if ($product === null) {
            throw new Refused('unknown_product', $position);
        }
        if (!in_array((string) $product->getTypeId(), CustomPriceApplier::PRICED_TYPES, true)) {
            // A product with sizes or colors is ordered by the SKU of the chosen one.
            throw new Refused('choose_option', $position);
        }
        if ($product->getData('required_options')) {
            throw new Refused('custom_options', $position);
        }

        return $product;
    }

    /**
     * Load a product by SKU, or null.
     *
     * @param string $sku
     * @param int $storeId
     * @return Product|null
     */
    private function load(string $sku, int $storeId): ?Product
    {
        try {
            $product = $this->productRepository->get($sku, false, $storeId);
        } catch (NoSuchEntityException $e) {
            return null;
        }

        return $product instanceof Product ? $product : null;
    }

    /**
     * Put one line in the cart at its accepted quantity and price.
     *
     * @param Quote $cart
     * @param Product $product
     * @param PricedOrderLineInterface $line
     * @param int $position
     * @return Item
     * @throws Refused
     */
    private function add(Quote $cart, Product $product, PricedOrderLineInterface $line, int $position): Item
    {
        $quantity = (float) $line->getQuantity();
        $item = $this->tryAdd($cart, $product, $quantity);
        // Magento answers with a sentence when it will not, and may round a quantity.
        if (!$item instanceof Item || $item->getHasError()
            || abs((float) $item->getQty() - $quantity) > self::EPSILON
        ) {
            throw new Refused('not_orderable', $position);
        }
        $price = (float) $line->getUnitPrice();
        $item->setCustomPrice($price);
        $item->setOriginalCustomPrice($price);
        $item->setNoDiscount(1);

        return $item;
    }

    /**
     * Magento's own add to cart, null when it refuses.
     *
     * @param Quote $cart
     * @param Product $product
     * @param float $quantity
     * @return Item|string|null
     */
    private function tryAdd(Quote $cart, Product $product, float $quantity)
    {
        try {
            return $cart->addProduct($product, $quantity);
        } catch (LocalizedException $e) {
            return null;
        }
    }

    /**
     * Refuse a cart that does not come to what the buyer accepted.
     *
     * @param Quote $cart
     * @param Item[] $items By line position.
     * @param PricedOrderInterface $order
     * @return void
     * @throws Refused
     */
    private function compare(Quote $cart, array $items, PricedOrderInterface $order): void
    {
        foreach (array_values($order->getLines()) as $position => $line) {
            if (!$this->same($items[$position]->getRowTotal(), $line->getLineTotal())) {
                throw new Refused('line_total', $position);
            }
        }
        $address = $cart->isVirtual() ? $cart->getBillingAddress() : $cart->getShippingAddress();
        if (!$this->same($address->getTaxAmount(), 0)) {
            throw new Refused('store_tax');
        }
        if (!$cart->isVirtual()
            && !$address->getShippingRateByCode(AgreedShipping::CODE . '_' . AgreedShipping::METHOD)
        ) {
            throw new Refused('shipping');
        }
        if (!$this->same($cart->getGrandTotal(), $order->getTotal())
            || !$this->same($cart->getBaseGrandTotal(), $order->getTotal())
        ) {
            throw new Refused('total');
        }
    }

    /**
     * Whether two amounts are the same.
     *
     * @param mixed $amount
     * @param mixed $agreed
     * @return bool
     */
    private function same($amount, $agreed): bool
    {
        return abs((float) $amount - (float) $agreed) < self::EPSILON;
    }

    /**
     * Choose the payment method, or refuse when the store has it switched off.
     *
     * @param Quote $cart
     * @return void
     * @throws Refused
     */
    private function pay(Quote $cart): void
    {
        $method = $this->same($cart->getGrandTotal(), 0) ? self::PAYMENT_ZERO : self::PAYMENT;
        if (!$this->takes($cart, $method)) {
            throw new Refused('payment');
        }
    }

    /**
     * Set the payment method when Magento accepts it for this cart.
     *
     * @param Quote $cart
     * @param string $method
     * @return bool
     */
    private function takes(Quote $cart, string $method): bool
    {
        try {
            $cart->getPayment()->importData(['method' => $method]);
        } catch (LocalizedException $e) {
            return false;
        }

        return true;
    }
}
