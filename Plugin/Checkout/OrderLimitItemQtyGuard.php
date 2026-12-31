<?php
/**
 * Answers the cart page's check of its form with the TackQuote order limits.
 *
 * "Update Shopping Cart" first posts the form to `checkout/cart/updateItemQty`, which only checks
 * the quantities and saves nothing (Magento\Checkout\Controller\Cart\UpdateItemQty::execute(), read
 * in 2.4.8), and then submits it to `updatePost`, where Plugin\Checkout\OrderLimitUpdateItemsGuard
 * refuses it. Without this plugin the check answered `{"success":true}` for a refused quantity.
 *
 * The answer has the controller's own shape, a JSON list of `{error, itemId}`:
 * action/update-shopping-cart.js puts each named line back to its quantity and shows the message.
 * Every changed line is named, because the whole form is refused. Magento's own checks (form key,
 * stock) come first; only their "success" is replaced.
 *
 * @package TackQuote_Quotes
 */

declare(strict_types=1);

namespace TackQuote\Quotes\Plugin\Checkout;

use Magento\Checkout\Controller\Cart\UpdateItemQty;
use Magento\Checkout\Model\Cart\RequestQuantityProcessor;
use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Framework\App\Response\Http as HttpResponse;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Serialize\Serializer\Json;
use TackQuote\Quotes\Model\Enforce\CartFormQuantities;
use TackQuote\Quotes\Model\Enforce\OrderLimitChecker;

class OrderLimitItemQtyGuard
{
    /**
     * @var OrderLimitChecker
     */
    private $checker;

    /**
     * @var CartFormQuantities
     */
    private $form;

    /**
     * @var RequestQuantityProcessor
     */
    private $quantityProcessor;

    /**
     * @var CheckoutSession
     */
    private $checkoutSession;

    /**
     * @var Json
     */
    private $json;

    /**
     * @param OrderLimitChecker $checker
     * @param CartFormQuantities $form
     * @param RequestQuantityProcessor $quantityProcessor
     * @param CheckoutSession $checkoutSession Injected as a Proxy (etc/frontend/di.xml).
     * @param Json $json
     */
    public function __construct(
        OrderLimitChecker $checker,
        CartFormQuantities $form,
        RequestQuantityProcessor $quantityProcessor,
        CheckoutSession $checkoutSession,
        Json $json
    ) {
        $this->checker = $checker;
        $this->form = $form;
        $this->quantityProcessor = $quantityProcessor;
        $this->checkoutSession = $checkoutSession;
        $this->json = $json;
    }

    /**
     * Replace the controller's "success" when a limit refuses the quantities.
     *
     * `around`: the controller sets the new quantities on the cart in memory, so the limits are
     * compared with the cart as it is before that.
     *
     * @param UpdateItemQty $subject
     * @param callable $proceed
     * @return mixed
     */
    public function aroundExecute(UpdateItemQty $subject, callable $proceed)
    {
        $errors = $this->errors($subject->getRequest()->getParam('cart'));
        $result = $proceed();

        $response = $subject->getResponse();
        if ($errors !== [] && $response instanceof HttpResponse && $this->saysSuccess($response)) {
            $response->representJson($this->json->serialize([
                'success' => false,
                'error_message' => $this->json->serialize($errors),
            ]));
        }

        return $result;
    }

    /**
     * The refusal, once per changed line.
     *
     * @param mixed $data The posted `cart` parameter.
     * @return array<int, array{error: string, itemId: int|string}>
     */
    private function errors($data): array
    {
        if (!is_array($data)) {
            return [];
        }
        try {
            $quote = $this->checkoutSession->getQuote();
            $quantities = $this->form->read($quote, $this->quantityProcessor->process($data));
        } catch (\Exception $e) {
            return []; // The controller meets the same trouble and answers it.
        }

        $errors = [];
        try {
            $this->checker->assertItemQuantities($quote, $quantities);
        } catch (LocalizedException $e) {
            foreach (array_keys($quantities) as $itemId) {
                $errors[] = ['error' => $e->getMessage(), 'itemId' => $itemId];
            }
        }

        return $errors;
    }

    /**
     * Whether the controller accepted the quantities.
     *
     * @param HttpResponse $response
     * @return bool
     */
    private function saysSuccess(HttpResponse $response): bool
    {
        try {
            $answer = $this->json->unserialize((string) $response->getContent());
        } catch (\InvalidArgumentException $e) {
            return false;
        }

        return is_array($answer) && ($answer['success'] ?? null) === true;
    }
}
