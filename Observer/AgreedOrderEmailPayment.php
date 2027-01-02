<?php
/**
 * Says in Magento's order emails that an order placed for an accepted quote is paid as agreed.
 *
 * Such an order has the payment method Check / Money Order, because Magento needs one and this
 * one takes no money (Model\PricedOrder\CartMaker). The emails would then tell the buyer to send
 * a check. Only the payment block is reworded: the emails go out as before, and every other order
 * keeps its own.
 *
 * The senders of Magento\Sales\Model\Order\Email\Sender dispatch
 * `email_(order|invoice|shipment|creditmemo)_set_template_vars_before` with `transportObject`,
 * whose `payment_html` is printed raw by the templates (2.4: OrderSender::prepareTemplate()).
 * Global, because an email can leave from the Web API, the admin and the cron.
 *
 * @package TackQuote_Quotes
 */

declare(strict_types=1);

namespace TackQuote\Quotes\Observer;

use Magento\Framework\DataObject;
use Magento\Framework\Escaper;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Sales\Model\Order;
use TackQuote\Quotes\Model\Carrier\AgreedShipping;
use TackQuote\Quotes\Model\PricedOrder\CartMaker;
use TackQuote\Quotes\Model\PricedOrder\Ledger;

class AgreedOrderEmailPayment implements ObserverInterface
{
    /**
     * @var Ledger
     */
    private $ledger;

    /**
     * @var Escaper
     */
    private $escaper;

    /**
     * @param Ledger $ledger
     * @param Escaper $escaper
     */
    public function __construct(Ledger $ledger, Escaper $escaper)
    {
        $this->ledger = $ledger;
        $this->escaper = $escaper;
    }

    /**
     * Put our words where the email names the payment method.
     *
     * @param Observer $observer
     * @return void
     */
    public function execute(Observer $observer): void
    {
        $vars = $observer->getEvent()->getData('transportObject');
        $order = $vars instanceof DataObject ? $vars->getData('order') : null;
        if (!$order instanceof Order || !$this->isAgreed($order)) {
            return;
        }

        $vars->setData(
            'payment_html',
            '<dl class="payment-method"><dt class="title">'
            . $this->escaper->escapeHtml((string) __('As agreed on the quote'))
            . '</dt></dl>'
        );
    }

    /**
     * Whether TackQuote placed this order for an accepted quote, and nobody chose how to pay.
     *
     * @param Order $order
     * @return bool
     */
    private function isAgreed(Order $order): bool
    {
        $payment = $order->getPayment();
        if (!$payment || $payment->getMethod() !== CartMaker::PAYMENT) {
            return false;
        }

        // Nothing is delivered with a virtual order, so it has no delivery line to know it by.
        return $order->getIsVirtual()
            ? $this->ledger->hasCart((int) $order->getQuoteId())
            : $order->getShippingMethod() === AgreedShipping::CODE . '_' . AgreedShipping::METHOD;
    }
}
