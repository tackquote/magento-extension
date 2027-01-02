<?php
/**
 * Places an accepted quote as one Magento order. See Api\PricedOrderManagementInterface.
 *
 * ONCE. The reference is claimed in Model\PricedOrder\Ledger before anything is built. A repeat
 * answers the first order. A request that died half way left its cart's id, and the order is
 * looked for by that before anything else is tried. A claim that named no cart is given up after
 * CLAIM_SECONDS; the request that held it can then no longer place, because it has to name its
 * cart under its own claim first. A claim that did name its cart is never given up: how long a
 * request may run is the server's setting, so its order may still be coming. After CLAIM_SECONDS
 * the answer is `unfinished`, and a person looks in Magento.
 *
 * NEVER READ AS PLACED: a repeat tells the order's state now, and that an order is gone.
 *
 * No database transaction is put around the order: Magento opens its own, and observers that run
 * after it may not run inside another one (an index that is rebuilt refuses DDL there).
 *
 * `checkout_submit_all_after` is dispatched after QuoteManagement::submit(), as Magento's own
 * admin order editor does (Magento\Sales\Model\AdminOrder\Create::createOrder()).
 *
 * @package TackQuote_Quotes
 */

declare(strict_types=1);

namespace TackQuote\Quotes\Model\PricedOrder;

use Magento\Framework\Event\ManagerInterface;
use Magento\Framework\Math\Random;
use Magento\Framework\Stdlib\DateTime\DateTime;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\QuoteManagement;
use Psr\Log\LoggerInterface;
use TackQuote\Quotes\Api\Data\PricedOrderInterface;
use TackQuote\Quotes\Api\Data\PricedOrderResultInterface;
use TackQuote\Quotes\Api\Data\PricedOrderResultInterfaceFactory;
use TackQuote\Quotes\Api\PricedOrderManagementInterface;
use TackQuote\Quotes\Model\QuoteCheckout\QuotedCart;

class Management implements PricedOrderManagementInterface
{
    /** How long a claim keeps others out, and when one with a cart counts as unfinished. */
    public const CLAIM_SECONDS = 900;

    /**
     * @var OrderCheck
     */
    private $orderCheck;

    /**
     * @var CartMaker
     */
    private $cartMaker;

    /**
     * @var Ledger
     */
    private $ledger;

    /**
     * @var Placing
     */
    private $placing;

    /**
     * @var QuotedCart
     */
    private $quotedCart;

    /**
     * @var QuoteManagement
     */
    private $quoteManagement;

    /**
     * @var PricedOrderResultInterfaceFactory
     */
    private $resultFactory;

    /**
     * @var Random
     */
    private $random;

    /**
     * @var DateTime
     */
    private $clock;

    /**
     * @var ManagerInterface
     */
    private $eventManager;

    /**
     * @var LoggerInterface
     */
    private $logger;

    /**
     * @param OrderCheck $orderCheck
     * @param CartMaker $cartMaker
     * @param Ledger $ledger
     * @param Placing $placing
     * @param QuotedCart $quotedCart
     * @param QuoteManagement $quoteManagement
     * @param PricedOrderResultInterfaceFactory $resultFactory
     * @param Random $random
     * @param DateTime $clock
     * @param ManagerInterface $eventManager
     * @param LoggerInterface $logger
     * @SuppressWarnings(PHPMD.ExcessiveParameterList)
     */
    public function __construct(
        OrderCheck $orderCheck,
        CartMaker $cartMaker,
        Ledger $ledger,
        Placing $placing,
        QuotedCart $quotedCart,
        QuoteManagement $quoteManagement,
        PricedOrderResultInterfaceFactory $resultFactory,
        Random $random,
        DateTime $clock,
        ManagerInterface $eventManager,
        LoggerInterface $logger
    ) {
        $this->orderCheck = $orderCheck;
        $this->cartMaker = $cartMaker;
        $this->ledger = $ledger;
        $this->placing = $placing;
        $this->quotedCart = $quotedCart;
        $this->quoteManagement = $quoteManagement;
        $this->resultFactory = $resultFactory;
        $this->random = $random;
        $this->clock = $clock;
        $this->eventManager = $eventManager;
        $this->logger = $logger;
    }

    /**
     * @inheritdoc
     */
    public function check()
    {
        $reason = $this->cartMaker->unsupported();
        $result = $this->resultFactory->create();
        $result->setStatus($reason === null ? 'ready' : 'unsupported');

        return $reason === null ? $result : $result->setReason($reason);
    }

    /**
     * @inheritdoc
     */
    public function place(PricedOrderInterface $order)
    {
        try {
            $this->orderCheck->check($order);
        } catch (Refused $e) {
            return $this->refused($e);
        }

        $reference = (string) $order->getReference();
        $row = $this->ledger->find($reference);
        $earlier = $row === null ? null : $this->earlier($reference, $row);
        if ($earlier !== null) {
            return $earlier;
        }
        $claim = $this->claim($reference, $row);

        return $claim === null ? $this->refusal('busy') : $this->placeClaimed($order, $reference, $claim);
    }

    /**
     * What an earlier request for this reference came to, or null when it never got to an order.
     *
     * @param string $reference
     * @param array $row
     * @return PricedOrderResultInterface|null
     */
    private function earlier(string $reference, array $row): ?PricedOrderResultInterface
    {
        if (!empty($row['order_id'])) {
            $order = $this->ledger->order((int) $row['order_id']);

            return $order !== null
                ? $this->answer('replayed', $order)
                : $this->refusal('order_deleted')->setIncrementId((string) $row['increment_id']);
        }
        if (empty($row['quote_id'])) {
            return null;
        }
        $order = $this->ledger->orderOfCart((int) $row['quote_id']);
        if ($order === null) {
            return $this->refusal($this->isOld($row) ? 'unfinished' : 'busy');
        }
        $this->ledger->complete($reference, (string) $row['claim'], $order);

        return $this->answer('replayed', $order);
    }

    /**
     * Whether a claim is older than CLAIM_SECONDS.
     *
     * @param array $row
     * @return bool
     */
    private function isOld(array $row): bool
    {
        return (int) $this->clock->gmtTimestamp() - (int) $row['claimed_at'] >= self::CLAIM_SECONDS;
    }

    /**
     * Claim the reference for this request, or null when another request has it.
     *
     * @param string $reference
     * @param array|null $row
     * @return string|null
     */
    private function claim(string $reference, ?array $row): ?string
    {
        $claim = $this->random->getUniqueHash();
        $now = (int) $this->clock->gmtTimestamp();
        if ($row === null) {
            return $this->ledger->claim($reference, $claim, $now) ? $claim : null;
        }
        if (!$this->isOld($row)) {
            return null;
        }

        return $this->ledger->takeOver($reference, $claim, (string) $row['claim'], $now) ? $claim : null;
    }

    /**
     * Build the cart and place it, or give the claim back.
     *
     * @param PricedOrderInterface $order
     * @param string $reference
     * @param string $claim
     * @return PricedOrderResultInterface
     */
    private function placeClaimed(
        PricedOrderInterface $order,
        string $reference,
        string $claim
    ): PricedOrderResultInterface {
        $cart = null;
        $this->placing->start();
        // The store's quote-only and order limit guards let an accepted quote's lines in.
        $this->quotedCart->startBuilding();
        try {
            $cart = $this->cartMaker->make($order);
            if (!$this->ledger->nameCart($reference, $claim, (int) $cart->getId())) {
                $this->cartMaker->discard($cart);

                return $this->refusal('busy');
            }
            $this->submit($cart);
        } catch (Refused $e) {
            $this->ledger->release($reference, $claim);

            return $this->refused($e);
        } catch (\Exception $e) {
            // Also thrown by an observer after the order was saved: the order decides, below.
            $this->logger->error('TackQuote: placing an accepted quote failed: ' . $e->getMessage());
        } finally {
            $this->quotedCart->stopBuilding();
            $this->placing->stop();
        }

        $placed = $cart === null ? null : $this->ledger->orderOfCart((int) $cart->getId());
        if ($placed === null) {
            $this->ledger->release($reference, $claim);
            if ($cart !== null) {
                $this->cartMaker->discard($cart);
            }

            return $this->refusal('not_accepted');
        }
        $this->ledger->complete($reference, $claim, $placed);

        return $this->answer('placed', $placed);
    }

    /**
     * Place the cart and tell the rest of Magento.
     *
     * @param Quote $cart
     * @return void
     */
    private function submit(Quote $cart): void
    {
        $order = $this->quoteManagement->submit($cart);
        if ($order !== null) {
            $this->eventManager->dispatch('checkout_submit_all_after', ['order' => $order, 'quote' => $cart]);
        }
    }

    /**
     * The answer naming an order.
     *
     * @param string $status
     * @param array $order
     * @return PricedOrderResultInterface
     */
    private function answer(string $status, array $order): PricedOrderResultInterface
    {
        $result = $this->resultFactory->create();
        $result->setStatus($status);
        $result->setOrderId((int) $order['order_id']);
        $result->setIncrementId((string) $order['increment_id']);
        $result->setTotal((string) $order['total']);
        $result->setCurrency((string) $order['currency']);
        $result->setOrderState((string) $order['state']);

        return $result;
    }

    /**
     * The answer to a refusal, with a line in Magento's log for whoever looks there.
     *
     * @param Refused $refused
     * @return PricedOrderResultInterface
     */
    private function refused(Refused $refused): PricedOrderResultInterface
    {
        $this->logger->warning('TackQuote: an accepted quote was not placed: ' . $refused->forLog());

        $result = $this->refusal($refused->getReason(), $refused->getPosition());
        if ($refused->getReason() === 'address' && $refused->getField() !== '') {
            $result->setField($refused->getField());
        }

        return $result;
    }

    /**
     * The answer saying why there is no order.
     *
     * @param string $reason
     * @param int|null $position
     * @return PricedOrderResultInterface
     */
    private function refusal(string $reason, ?int $position = null): PricedOrderResultInterface
    {
        $result = $this->resultFactory->create();
        $result->setStatus('refused');
        $result->setReason($reason);
        if ($position !== null) {
            $result->setLine($position);
        }

        return $result;
    }
}
