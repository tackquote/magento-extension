<?php
/**
 * The "My Quotes" tab: the signed-in customer's own TackQuote quotes, 20 a page, newest
 * first. Account pages only; not cacheable (layout).
 *
 * The customer is named to TackQuote by Model\Forms\IdentityResolver from the session's own
 * customer record (email, and the customer id with this install's id where the server reads
 * them), never from the request. The only request value used is the paging cursor, which
 * Model\Account\MyQuotesView shape-checks first. Nothing is cached: the answer is read once
 * per render and kept in this block instance only.
 *
 * @package TackQuote_Quotes
 */

declare(strict_types=1);

namespace TackQuote\Quotes\Block\Account;

use Magento\Customer\Model\Session;
use Magento\Framework\View\Element\Template;
use Magento\Framework\View\Element\Template\Context;
use TackQuote\Quotes\Model\Account\MyQuotesView;
use TackQuote\Quotes\Model\Forms\AccountApiClient;
use TackQuote\Quotes\Model\Forms\IdentityResolver;

class MyQuotes extends Template
{
    /** The page's query argument carrying TackQuote's `nextCursor`. */
    public const CURSOR_PARAM = 'cursor';

    /**
     * @var AccountApiClient
     */
    private $client;

    /**
     * @var IdentityResolver
     */
    private $identities;

    /**
     * @var MyQuotesView
     */
    private $view;

    /**
     * @var Session
     */
    private $customerSession;

    /**
     * The answer for this render; null until read.
     *
     * @var array{status: string, rows: array<int, array<string, string>>, nextCursor: string}|null
     */
    private $page;

    /**
     * @param Context $context
     * @param AccountApiClient $client
     * @param IdentityResolver $identities
     * @param MyQuotesView $view
     * @param Session $customerSession
     * @param array $data
     */
    public function __construct(
        Context $context,
        AccountApiClient $client,
        IdentityResolver $identities,
        MyQuotesView $view,
        Session $customerSession,
        array $data = []
    ) {
        parent::__construct($context, $data);
        $this->client = $client;
        $this->identities = $identities;
        $this->view = $view;
        $this->customerSession = $customerSession;
    }

    /**
     * The tab's content: `listed` (rows, maybe none), `unlinked` or `unavailable`.
     *
     * @return array{status: string, rows: array<int, array<string, string>>, nextCursor: string}
     */
    public function getQuotesPage(): array
    {
        if ($this->page !== null) {
            return $this->page;
        }
        if (!$this->customerSession->isLoggedIn()) {
            return $this->page = $this->view->fromResult([]);
        }
        $customer = $this->customerSession->getCustomerData();
        $storeId = $this->storeId();
        $who = $this->identities->forCustomer(
            (int) $this->customerSession->getCustomerId(),
            $customer ? (string) $customer->getEmail() : '',
            $storeId
        );
        $result = $this->client->getMyQuotes(
            $who,
            $this->getCursor(),
            MyQuotesView::PAGE_SIZE,
            $this->locale(),
            $storeId
        );

        return $this->page = $this->view->fromResult($result);
    }

    /**
     * The cursor this page was opened with, shape-checked; '' on the first page.
     *
     * @return string
     */
    public function getCursor(): string
    {
        return $this->view->cleanCursor($this->getRequest()->getParam(self::CURSOR_PARAM));
    }

    /**
     * Buyer-facing label of a state key from MyQuotesView::STATES; '' for anything else.
     *
     * @param string $state
     * @return string
     */
    public function stateLabel(string $state): string
    {
        switch ($state) {
            case 'awaiting_response':
                return (string) __('Awaiting your response');
            case 'in_discussion':
                return (string) __('In discussion');
            case 'accepted':
                return (string) __('Accepted');
            case 'ordered':
                return (string) __('Ordered');
            case 'declined':
                return (string) __('Declined');
            case 'expired':
                return (string) __('Expired');
            case 'withdrawn':
                return (string) __('Withdrawn');
            default:
                return '';
        }
    }

    /**
     * When the quote was created, in the store's time zone and locale; '' when unknown.
     *
     * @param string $iso ISO 8601 instant from MyQuotesView.
     * @return string
     */
    public function formatCreated(string $iso): string
    {
        if ($iso === '') {
            return '';
        }
        try {
            $date = new \DateTime($iso);
        } catch (\Exception $e) {
            return '';
        }

        return (string) $this->_localeDate->formatDateTime($date, \IntlDateFormatter::MEDIUM, \IntlDateFormatter::NONE);
    }

    /**
     * The valid-until day as written, in the store's locale; '' when there is none.
     *
     * A calendar day with no time: formatted in UTC, so no time zone can move it a day.
     *
     * @param string $day YYYY-MM-DD from MyQuotesView.
     * @return string
     */
    public function formatDay(string $day): string
    {
        if ($day === '') {
            return '';
        }
        try {
            $date = new \DateTime($day . ' 00:00:00', new \DateTimeZone('UTC'));
        } catch (\Exception $e) {
            return '';
        }

        return (string) $this->_localeDate->formatDateTime(
            $date,
            \IntlDateFormatter::MEDIUM,
            \IntlDateFormatter::NONE,
            null,
            'UTC'
        );
    }

    /**
     * URL of the next (older) page.
     *
     * @param string $cursor
     * @return string
     */
    public function getOlderUrl(string $cursor): string
    {
        return $this->getUrl('tackquote/account/quotes', ['_query' => [self::CURSOR_PARAM => $cursor]]);
    }

    /**
     * URL of the first (newest) page.
     *
     * @return string
     */
    public function getNewestUrl(): string
    {
        return $this->getUrl('tackquote/account/quotes');
    }

    /**
     * The store's locale as a BCP 47 tag (de_DE -> de-DE) for TackQuote's formatted totals.
     *
     * @return string
     */
    private function locale(): string
    {
        try {
            $code = (string) $this->_scopeConfig->getValue(
                'general/locale/code',
                \Magento\Store\Model\ScopeInterface::SCOPE_STORE,
                $this->storeId()
            );
        } catch (\Exception $e) {
            return '';
        }

        return preg_match('/^[A-Za-z]{2,3}(_[A-Za-z0-9]{2,8})*$/', $code) === 1 ? str_replace('_', '-', $code) : '';
    }

    /**
     * Id of the current store, or null when it cannot be read.
     *
     * @return int|null
     */
    private function storeId(): ?int
    {
        try {
            return (int) $this->_storeManager->getStore()->getId();
        } catch (\Exception $e) {
            return null;
        }
    }
}
