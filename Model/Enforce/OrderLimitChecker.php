<?php
/**
 * Refuses a cart change or an order that breaks a TackQuote order limit.
 *
 * WHICH LIMITS — every `product_qty` / `per_product_qty` rule TackQuote names for a cart
 * (Model\B2bDisplay\ResponseMapper::cartRules()); from an older TackQuote, which names none, the
 * bound the product page's notice states (orderLimit(), the first such rule). At order submit
 * only, also every `order_total` rule in
 * the cart's currency (or with no currency), which is money and is compared with the order's
 * grand total, the figure TackQuote's own evaluation calls the order total
 * (order-limits/company-order-limits.ts:189-196 compares `cart.total`). `order_item_count` and
 * `unique_items` rules are not enforced here: the product page never states them. There is no
 * step (increment) on the wire (Model\Enforce\OrderLimitProvider), so none is enforced.
 *
 * HOW QUANTITIES ARE COUNTED — summed per SKU across the cart's visible lines, because the same
 * product can sit on several lines and checking each alone would refuse 10 + 20 against a
 * minimum of 25 that the buyer has met (WooCommerce Tack_B2B_Notices::order_limit_violations()).
 * A rule on a whole product counts all its sizes and colors together (checks()). Its minimum does
 * not refuse ADDING one size, because the others may follow; a changed quantity and the order
 * submit check it. A cart that is already outside a limit is told so on the cart page and stopped at
 * the checkout (cartProblems()).
 * A SKU whose total is zero (removed) is not checked: a minimum applies to what is ordered.
 *
 * WHEN — adding a product (assertAdd), changing line quantities (assertItemQuantities), and
 * order submit (assertCart). A cart change checks only the SKUs it touches, so an unrelated line
 * below its own minimum never blocks adding something else (its units still count toward a rule
 * on the product both belong to); the order submit checks everything.
 * Lowering a quantity that is over its maximum is accepted even when it stays over.
 *
 * WORDING — "<product>: <the notice's own sentence>" and then what is TRUE of the cart, the
 * sentence coming from Model\B2bDisplay\Presenter::limitSentence(). For a product with options it
 * also says what the limit counts: a rule on one option names it, "Tee (Black, S): Order between 3
 * and 10 units.", and a rule on the whole product says "across all options". The size grid puts the
 * option before the message itself, so there the name is left out (unnamed()).
 * A refused add or quantity change leaves the cart as it
 * was, so it does not claim the refused total is in the cart (devstore Q/A finding #9):
 * "You tried to add 1." (with "You have 4 in your cart and" before it when the cart already
 * holds some), "You asked for 60." for a quantity change, and "You have 60 in your cart." only
 * at order submit, where the cart really holds it.
 *
 * WHO — Model\Enforce\Eligibility (signed-in owner of the cart, inside the B2B customer groups,
 * never an admin or integration caller) and the merchant's switch
 * (`tackquote_quotes/b2b_checkout/enforce_order_limits`, default 0). Any TackQuote failure
 * refuses nothing (Model\Enforce\OrderLimitProvider).
 *
 * @package TackQuote_Quotes
 */

declare(strict_types=1);

namespace TackQuote\Quotes\Model\Enforce;

use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Pricing\PriceCurrencyInterface;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Item;
use TackQuote\Quotes\Model\B2bDisplay\Presenter;
use TackQuote\Quotes\Model\B2bDisplay\ResponseMapper;
use TackQuote\Quotes\Model\Config;

class OrderLimitChecker
{
    /** Different SKUs up to which the cart page and the checkout page ask TackQuote. */
    public const PAGE_SKUS = 30;

    /** The kinds of limit a cart is checked against; any other kind is not applied by this store. */
    public const ENFORCED_TYPES = ['product_qty', 'per_product_qty', 'order_total'];

    /** Money closer than this is equal. */
    private const MONEY_EPSILON = 0.00005;

    /**
     * @var Config
     */
    private $config;

    /**
     * @var Eligibility
     */
    private $eligibility;

    /**
     * @var OrderLimitProvider
     */
    private $provider;

    /**
     * @var ResponseMapper
     */
    private $responseMapper;

    /**
     * @var AnswerMapper
     */
    private $answerMapper;

    /**
     * @var Presenter
     */
    private $presenter;

    /**
     * @var PriceCurrencyInterface
     */
    private $priceCurrency;

    /**
     * @var ChosenOption
     */
    private $chosenOption;

    /**
     * Whether a message starts with the product's name.
     *
     * @var bool
     */
    private $named = true;

    /**
     * @param Config $config
     * @param Eligibility $eligibility
     * @param OrderLimitProvider $provider
     * @param ResponseMapper $responseMapper
     * @param AnswerMapper $answerMapper
     * @param Presenter $presenter
     * @param PriceCurrencyInterface $priceCurrency
     * @param ChosenOption $chosenOption
     */
    public function __construct(
        Config $config,
        Eligibility $eligibility,
        OrderLimitProvider $provider,
        ResponseMapper $responseMapper,
        AnswerMapper $answerMapper,
        Presenter $presenter,
        PriceCurrencyInterface $priceCurrency,
        ChosenOption $chosenOption
    ) {
        $this->config = $config;
        $this->eligibility = $eligibility;
        $this->provider = $provider;
        $this->responseMapper = $responseMapper;
        $this->answerMapper = $answerMapper;
        $this->presenter = $presenter;
        $this->priceCurrency = $priceCurrency;
        $this->chosenOption = $chosenOption;
    }

    /**
     * Add to the cart for a page that names the option beside the message.
     *
     * @param callable $adding
     * @return void
     */
    public function unnamed(callable $adding): void
    {
        $this->named = false;
        try {
            $adding();
        } finally {
            $this->named = true;
        }
    }

    /**
     * Adding $qty of $sku to the cart.
     *
     * @param Quote $quote
     * @param string $sku
     * @param float $qty
     * @param string $name
     * @param int|null $replaces The cart line this one takes the place of (its options were edited).
     * @param callable|null $option The chosen option in words, asked only for a refusal.
     * @return void
     * @throws LocalizedException
     */
    public function assertAdd(
        Quote $quote,
        string $sku,
        float $qty,
        string $name,
        ?int $replaces = null,
        ?callable $option = null
    ): void {
        $buyer = $this->buyer($quote);
        $sku = trim($sku);
        if ($buyer === null || $sku === '') {
            return;
        }

        $totals = $this->totals($quote, $replaces === null ? [] : [(string) $replaces => 0.0]);
        $totals[$sku] = [
            'qty' => ($totals[$sku]['qty'] ?? 0.0) + $qty,
            'name' => $totals[$sku]['name'] ?? $name,
            'option' => $totals[$sku]['option'] ?? $option,
        ];

        // The add is refused, so the cart keeps only what it already held.
        $said = $replaces !== null ? $this->saidOfAChange() : function (float $total) use ($qty): string {
            $inCart = $total - $qty;

            return $inCart > 0
                ? (string) __(
                    'You have %1 in your cart and tried to add %2.',
                    $this->quantity($inCart),
                    $this->quantity($qty)
                )
                : (string) __('You tried to add %1.', $this->quantity($qty));
        };
        $this->refuse($this->quantityViolations($buyer, $totals, [$sku => true], $said, true));
    }

    /**
     * Check order limits for new quantities of existing lines.
     *
     * Setting the quantity of existing lines: [quote item id => new quantity]. A quantity of 0
     * is a removal.
     *
     * @param Quote $quote
     * @param array<int|string,float> $quantities
     * @return void
     * @throws LocalizedException
     */
    public function assertItemQuantities(Quote $quote, array $quantities): void
    {
        $buyer = $this->buyer($quote);
        if ($buyer === null || $quantities === []) {
            return;
        }

        $quantities = $this->stringKeys($quantities);
        $touched = [];
        foreach ((array) $quote->getAllVisibleItems() as $item) {
            if ($item instanceof Item && array_key_exists((string) $item->getId(), $quantities)) {
                $sku = trim((string) $item->getSku());
                if ($sku !== '') {
                    $touched[$sku] = true;
                }
            }
        }

        $totals = $this->totals($quote, $quantities);
        $this->refuse($this->quantityViolations(
            $buyer,
            $totals,
            $touched,
            $this->saidOfAChange(),
            false,
            $this->totals($quote, [])
        ));
    }

    /**
     * What a refused quantity change would have made of the cart.
     *
     * @return callable
     */
    private function saidOfAChange(): callable
    {
        return function (float $total, bool $several): string {
            return $several
                ? (string) __('With this change you would have %1 in your cart.', $this->quantity($total))
                : (string) __('You asked for %1.', $this->quantity($total));
        };
    }

    /**
     * What the cart page says and the checkout stops for: every quantity bound the cart breaks.
     *
     * A cart can be over a limit without a refusal: lines a visitor added before signing in, or a
     * rule made after they were added. Order totals wait for the order, when shipping is known.
     * One request to TackQuote per SKU could keep a page waiting, so a cart of more than PAGE_SKUS
     * different SKUs is checked when the order is placed, and the first lookup that fails ends
     * the asking: what TackQuote answered until then is still checked.
     *
     * @param Quote $quote
     * @return string[]
     */
    public function cartProblems(Quote $quote): array
    {
        $buyer = $this->buyer($quote);
        $totals = $buyer === null ? [] : $this->totals($quote, []);
        if ($buyer === null || count($totals) > self::PAGE_SKUS) {
            return [];
        }

        $asked = [];
        foreach (array_filter($totals, static function (array $line): bool {
            return $line['qty'] > 0;
        }) as $sku => $line) {
            $asked[$sku] = $line;
            if ($this->provider->forSku($buyer, (string) $sku) === null) {
                break;
            }
        }

        return $this->quantityViolations($buyer, $asked, null, $this->saidOfTheCart());
    }

    /**
     * What is in the cart now.
     *
     * @return callable
     */
    private function saidOfTheCart(): callable
    {
        return function (float $total): string {
            return (string) __('You have %1 in your cart.', $this->quantity($total));
        };
    }

    /**
     * The whole cart, at order submit: every quantity bound and every order-total bound.
     *
     * @param Quote $quote
     * @return void
     * @throws LocalizedException
     */
    public function assertCart(Quote $quote): void
    {
        $buyer = $this->buyer($quote);
        if ($buyer === null) {
            return;
        }

        $totals = $this->totals($quote, []);
        $messages = $this->quantityViolations($buyer, $totals, null, $this->saidOfTheCart());

        $bounds = [];
        foreach (array_keys($totals) as $sku) {
            $answer = $this->provider->forSku($buyer, (string) $sku);
            foreach ($this->answerMapper->orderTotalLimits($answer, $buyer['currency']) as $bound) {
                $bounds[$bound['min'] . '|' . $bound['max']] = $bound;
            }
        }

        $total = (float) $quote->getGrandTotal();
        foreach ($bounds as $bound) {
            if ($bound['min'] !== null && $total < $bound['min'] - self::MONEY_EPSILON) {
                $messages[] = (string) __(
                    'The order total must be at least %1.',
                    $this->money($bound['min'], $buyer['currency'])
                );
            }
            if ($bound['max'] !== null && $total > $bound['max'] + self::MONEY_EPSILON) {
                $messages[] = (string) __(
                    'The order total must be at most %1.',
                    $this->money($bound['max'], $buyer['currency'])
                );
            }
        }

        $this->refuse(array_values(array_unique($messages)));
    }

    /**
     * The eligible buyer when the merchant switched enforcement on, else null.
     *
     * @param Quote $quote
     * @return array{storeId: int, customerId: int, email: string, currency: string}|null
     */
    private function buyer(Quote $quote): ?array
    {
        if (!$this->config->isEnforceOrderLimitsEnabled((int) $quote->getStoreId())) {
            return null;
        }

        return $this->eligibility->buyer($quote);
    }

    /**
     * Quantity per SKU across the visible lines, with some lines' quantities replaced.
     *
     * @param Quote $quote
     * @param array<string,float> $overrides [item id => quantity]
     * @return array<string, array{qty: float, name: string, option: callable}>
     */
    private function totals(Quote $quote, array $overrides): array
    {
        $totals = [];
        foreach ((array) $quote->getAllVisibleItems() as $item) {
            if (!$item instanceof Item || $item->isDeleted()) {
                continue;
            }
            $sku = trim((string) $item->getSku());
            if ($sku === '') {
                continue;
            }
            $id = (string) $item->getId();
            $qty = array_key_exists($id, $overrides) && $id !== '' ? (float) $overrides[$id] : (float) $item->getQty();
            $totals[$sku] = [
                'qty' => ($totals[$sku]['qty'] ?? 0.0) + max(0.0, $qty),
                'name' => $totals[$sku]['name'] ?? (string) $item->getName(),
                'option' => $totals[$sku]['option'] ?? function () use ($item): string {
                    return $this->chosenOption->ofItem($item);
                },
            ];
        }

        return $totals;
    }

    /**
     * One sentence per rule the quantities break.
     *
     * @param array{storeId:int,customerId:int,email:string,currency:string} $buyer
     * @param array<string,array{qty:float,name:string,option:callable|null}> $totals The whole cart, as it would be.
     * @param array<string,true>|null $touched The SKUs that change; null checks the whole cart.
     * @param callable $said What is true of the cart: (float total, bool several SKUs) => sentence.
     * @param bool $adding An option is being added: the others can still meet a product's minimum.
     * @param array<string,array{qty:float,name:string}>|null $now The cart before the change: bringing a
     *        quantity down toward its maximum is not refused, the cart page still states the limit.
     * @return string[]
     */
    private function quantityViolations(
        array $buyer,
        array $totals,
        ?array $touched,
        callable $said,
        bool $adding = false,
        ?array $now = null
    ): array {
        $messages = [];
        foreach ($this->checks($buyer, $totals, $touched) as $check) {
            $min = $check['complete'] && !($adding && $check['whole']) ? $check['min'] : null;
            $below = $min !== null && $check['qty'] < $min;
            $above = $check['max'] !== null && $check['qty'] > $check['max'];
            if ($above && $now !== null) {
                $above = $check['qty'] >= array_sum(
                    array_column(array_intersect_key($now, array_flip($check['skus'])), 'qty')
                );
            }
            if (!$below && !$above) {
                continue;
            }
            $messages[] = $this->message($check, $totals, $said);
        }

        return array_values(array_unique($messages));
    }

    /**
     * What one broken rule says.
     *
     * @param array $check
     * @param array<string,array{qty:float,name:string,option:callable|null}> $totals
     * @param callable $said
     * @return string
     */
    private function message(array $check, array $totals, callable $said): string
    {
        $sku = (string) $check['skus'][0];
        $name = $totals[$sku]['name'] !== '' ? $totals[$sku]['name'] : $sku;
        $option = $totals[$sku]['option'] !== null ? $totals[$sku]['option']() : '';
        $several = count($check['skus']) > 1;
        if ($option !== '') {
            $check['counts'] = $check['whole'] || $several ? Presenter::ALL_OPTIONS : Presenter::ONE_OPTION;
            $name .= $check['counts'] === Presenter::ONE_OPTION ? ' (' . $option . ')' : '';
        }
        $sentence = $this->presenter->limitSentence($check);
        $cart = $said($check['qty'], $several);

        return $this->named ? (string) __('%1: %2 %3', $name, $sentence, $cart) : $sentence . ' ' . $cart;
    }

    /**
     * What to compare: each rule once, with the quantity it counts.
     *
     * A rule on a whole product is answered for each of its sizes and colors with the same
     * `group`; their quantities are added up, as on a quote. A rule without a group holds one
     * SKU. An older TackQuote sends no `cartRules`: then the page's first quantity rule holds
     * each SKU, as before.
     *
     * The rest of the cart is asked about only when it can decide a group. `complete` is false
     * when a SKU got no answer: it might be another size, so an unmet minimum refuses nothing.
     *
     * @param array{storeId:int,customerId:int,email:string,currency:string} $buyer
     * @param array<string,array{qty:float,name:string}> $totals
     * @param array<string,true>|null $touched
     * @return array<string, array>
     */
    private function checks(array $buyer, array $totals, ?array $touched): array
    {
        $totals = array_filter($totals, static function (array $line): bool {
            return $line['qty'] > 0;
        });
        $checks = [];
        $complete = true;
        foreach ($touched === null ? $totals : array_intersect_key($totals, $touched) as $sku => $line) {
            $answer = $this->provider->forSku($buyer, (string) $sku);
            $complete = $complete && $answer !== null;
            foreach ($this->rules($answer) as $index => $rule) {
                $key = $rule['group'] !== '' ? 'group ' . $rule['group'] : 'sku ' . $sku . ' ' . $index;
                $checks[$key] = ($checks[$key] ?? []) + $rule + ['qty' => 0.0, 'skus' => []];
                $checks[$key]['qty'] += $line['qty'];
                $checks[$key]['skus'][] = (string) $sku;
            }
        }

        $others = $touched === null ? [] : array_diff_key($totals, $touched);
        if ($others !== [] && $this->othersDecide($checks, array_sum(array_column($totals, 'qty')))) {
            foreach ($others as $sku => $line) {
                $answer = $this->provider->forSku($buyer, (string) $sku);
                $complete = $complete && $answer !== null;
                foreach ($this->rules($answer) as $rule) {
                    $key = 'group ' . $rule['group'];
                    if ($rule['group'] !== '' && isset($checks[$key])) {
                        $checks[$key]['qty'] += $line['qty'];
                        $checks[$key]['skus'][] = (string) $sku;
                    }
                }
            }
        }
        foreach ($checks as $key => $check) {
            $checks[$key]['complete'] = $complete || $check['group'] === '';
        }

        return $checks;
    }

    /**
     * Whether the cart's other lines can change the verdict on a group.
     *
     * They cannot when the group's minimum is met without them and the whole cart is within
     * its maximum. Saves a request per line on an ordinary add.
     *
     * @param array[] $checks
     * @param float $wholeCart
     * @return bool
     */
    private function othersDecide(array $checks, float $wholeCart): bool
    {
        foreach ($checks as $check) {
            if ($check['group'] !== ''
                && (($check['min'] !== null && $check['qty'] < $check['min'])
                    || ($check['max'] !== null && $wholeCart > $check['max']))
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * The quantity rules in one SKU's answer.
     *
     * @param array|null $answer
     * @return array<int, array{min: int|null, max: int|null, group: string, whole: bool}>
     */
    private function rules(?array $answer): array
    {
        $rules = $this->responseMapper->cartRules($answer);
        if ($rules !== null) {
            return $rules;
        }
        $limit = $this->responseMapper->orderLimit($answer);

        return $limit === null
            ? []
            : [['min' => $limit['min'], 'max' => $limit['max'], 'group' => '', 'whole' => false]];
    }

    /**
     * Refuse the cart change with the given messages.
     *
     * @param string[] $messages
     * @return void
     * @throws LocalizedException
     */
    private function refuse(array $messages): void
    {
        if ($messages !== []) {
            throw new LocalizedException(__('%1', implode(' ', $messages)));
        }
    }

    /**
     * Item ids as string keys (a posted cart form keys them by string, a quote by int).
     *
     * @param array<int|string,mixed> $quantities
     * @return array<string, float>
     */
    private function stringKeys(array $quantities): array
    {
        $out = [];
        foreach ($quantities as $id => $qty) {
            $out[(string) $id] = (float) $qty;
        }

        return $out;
    }

    /**
     * A quantity as the shopper typed it: 25, not 25.0000.
     *
     * @param float $qty
     * @return string
     */
    private function quantity(float $qty): string
    {
        return floor($qty) === $qty ? (string) (int) $qty : rtrim(rtrim(number_format($qty, 4, '.', ''), '0'), '.');
    }

    /**
     * Money in the cart's currency, without conversion.
     *
     * @param float $amount
     * @param string $currency
     * @return string
     */
    private function money(float $amount, string $currency): string
    {
        return (string) $this->priceCurrency->format(
            $amount,
            false,
            PriceCurrencyInterface::DEFAULT_PRECISION,
            null,
            $currency
        );
    }
}
