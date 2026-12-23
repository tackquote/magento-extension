<?php
/**
 * Turns TackQuote's `GET /storefront/v1/my-quotes` answer into what the "My Quotes" tab
 * shows. Plain PHP with no Magento dependency, so every rule here is unit-tested directly.
 *
 * WIRE CONTRACT (tack apps/api/src/modules/storefront-api/storefront-v1-account.controller.ts
 * and storefront-core/storefront-my-quotes.core.ts; scope `storefront:read`,
 * `Cache-Control: private, no-store`):
 *
 *   ?limit=1..50&cursor=<base64url, at most 200 chars>&locale=<BCP 47>
 *   -> {status: 'listed', quotes: StorefrontMyQuote[], nextCursor: string|null}
 *    | {status: 'anonymous'}
 *    | {status: 'unlinked', reason: 'customer_not_linked'}
 *
 *   StorefrontMyQuote: number, state (awaiting_response | in_discussion | accepted | ordered |
 *   declined | expired | withdrawn), total (decimal string), currency, totalFormatted,
 *   createdAt (ISO 8601 or null), expiresAt (YYYY-MM-DD or null),
 *   link {kind: 'quote' | 'sign_in', url}
 *
 * FAIL CLOSED: anything that is not one of those shapes is `unavailable`, and the tab then
 * shows one friendly sentence and nothing from the answer. A row without a quote number is
 * dropped; a link that is not https is dropped; an unknown state shows no status rather
 * than the raw machine value.
 *
 * @package TackQuote_Quotes
 */

declare(strict_types=1);

namespace TackQuote\Quotes\Model\Account;

class MyQuotesView
{
    public const LISTED = 'listed';
    public const UNLINKED = 'unlinked';
    public const UNAVAILABLE = 'unavailable';

    /** Quotes per page: the server's default. Its maximum is 50. */
    public const PAGE_SIZE = 20;

    /** The server refuses a longer cursor; it is never sent. */
    public const CURSOR_MAX_LENGTH = 200;

    /** The buyer-facing states the server answers; anything else shows no status. */
    public const STATES = [
        'awaiting_response',
        'in_discussion',
        'accepted',
        'ordered',
        'declined',
        'expired',
        'withdrawn',
    ];

    /**
     * A cursor as TackQuote issues it (base64url), or '' for anything else.
     *
     * The value comes from the page's query string, so it is checked before it can reach
     * the outbound request.
     *
     * @param mixed $raw
     * @return string
     */
    public function cleanCursor($raw): string
    {
        if (!is_string($raw)) {
            return '';
        }
        $raw = trim($raw);
        if ($raw === '' || strlen($raw) > self::CURSOR_MAX_LENGTH) {
            return '';
        }

        return preg_match('/^[A-Za-z0-9_-]+$/', $raw) === 1 ? $raw : '';
    }

    /**
     * The tab's view of one client answer.
     *
     * @param array $result The answer of AccountApiClient::getMyQuotes().
     * @return array{status: string, rows: array<int, array<string, string>>, nextCursor: string}
     */
    public function fromResult(array $result): array
    {
        $none = ['status' => self::UNAVAILABLE, 'rows' => [], 'nextCursor' => ''];
        if (empty($result['ok']) || !isset($result['data']) || !is_array($result['data'])) {
            return $none;
        }
        $data = $result['data'];
        $status = $data['status'] ?? null;

        if ($status === 'unlinked') {
            return ['status' => self::UNLINKED, 'rows' => [], 'nextCursor' => ''];
        }
        if ($status !== 'listed' || !isset($data['quotes']) || !is_array($data['quotes'])) {
            return $none;
        }

        $rows = [];
        foreach ($data['quotes'] as $quote) {
            if (is_array($quote)) {
                $row = $this->row($quote);
                if ($row !== null) {
                    $rows[] = $row;
                }
            }
        }

        return [
            'status' => self::LISTED,
            'rows' => $rows,
            'nextCursor' => $this->cleanCursor($data['nextCursor'] ?? null),
        ];
    }

    /**
     * One quote, every value a plain string (the template escapes each one).
     *
     * @param array $quote
     * @return array<string, string>|null
     */
    private function row(array $quote): ?array
    {
        $number = $this->text($quote['number'] ?? null);
        if ($number === '') {
            return null;
        }
        $state = $this->text($quote['state'] ?? null);
        $link = isset($quote['link']) && is_array($quote['link']) ? $quote['link'] : [];
        $url = $this->text($link['url'] ?? null);
        if (stripos($url, 'https://') !== 0) {
            $url = '';
        }

        return [
            'number' => $number,
            'state' => in_array($state, self::STATES, true) ? $state : '',
            'total' => $this->total($quote),
            'createdAt' => $this->instant($quote['createdAt'] ?? null),
            'expiresAt' => $this->day($quote['expiresAt'] ?? null),
            'url' => $url,
            'linkKind' => ($link['kind'] ?? null) === 'sign_in' ? 'sign_in' : 'quote',
        ];
    }

    /**
     * TackQuote's own formatted total, or the amount and currency when it sent none.
     *
     * @param array $quote
     * @return string
     */
    private function total(array $quote): string
    {
        $formatted = $this->text($quote['totalFormatted'] ?? null);
        if ($formatted !== '') {
            return $formatted;
        }
        $amount = $this->text($quote['total'] ?? null);
        if (!is_numeric($amount)) {
            return '';
        }
        $currency = $this->text($quote['currency'] ?? null);

        return trim($currency . ' ' . number_format((float) $amount, 2));
    }

    /**
     * An ISO 8601 instant, or '' when it does not parse.
     *
     * @param mixed $value
     * @return string
     */
    private function instant($value): string
    {
        $value = $this->text($value);

        return $value !== '' && strtotime($value) !== false ? $value : '';
    }

    /**
     * A calendar day `YYYY-MM-DD` that exists, or ''.
     *
     * @param mixed $value
     * @return string
     */
    private function day($value): string
    {
        $value = $this->text($value);
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m) !== 1) {
            return '';
        }

        return checkdate((int) $m[2], (int) $m[3], (int) $m[1]) ? $value : '';
    }

    /**
     * A scalar as a trimmed string, at most 255 characters; '' for anything else.
     *
     * @param mixed $value
     * @return string
     */
    private function text($value): string
    {
        if (!is_string($value) && !is_int($value) && !is_float($value)) {
            return '';
        }

        return mb_substr(trim((string) $value), 0, 255);
    }
}
