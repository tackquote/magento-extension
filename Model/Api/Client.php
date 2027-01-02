<?php
/**
 * Thin HTTP client for the TackQuote API, mirroring the WordPress plugin's
 * Tack_Api_Client (includes/class-tack-api-client.php).
 *
 * It talks to TackQuote's own Magento plugin routes — MagentoPluginController in
 * apps/api/src/modules/integrations/magento/magento-plugin.controller.ts — which are
 * authenticated by the store's TackQuote API key rather than a seller JWT. That
 * controller is separate from MagentoController, which is JWT-guarded and drives the
 * opposite direction (Tack reading the store's catalog and creating orders).
 *
 * @package TackQuote_Quotes
 */

declare(strict_types=1);

namespace TackQuote\Quotes\Model\Api;

use Magento\Framework\HTTP\Client\Curl;
use Magento\Framework\Serialize\Serializer\Json;
use Psr\Log\LoggerInterface;
use TackQuote\Quotes\Model\Config;
use TackQuote\Quotes\Model\QuoteCheckout\LandingUrl;

class Client
{
    /**
     * Magento's own inbound routes. These replaced the WooCommerce routes this client
     * borrowed before `/v1/integrations/magento/*` existed. Unlike that stand-in, they
     * register the buyer AND their company through the same path the buyer portal uses
     * (PluginRegistrationService -> BuyersService::registerWithCompany), rather than
     * creating a bare buyer named after the local part of an email address.
     */
    private const PATH_PING = '/integrations/magento/ping';
    private const PATH_REGISTRATION_CONFIG = '/integrations/magento/registration-config';
    private const PATH_QUOTE_REQUESTS = '/integrations/magento/quote-requests';
    private const PATH_PLUGIN_LIFECYCLE = '/integrations/magento/plugin-lifecycle';

    /** The events plugin-lifecycle accepts (lane n10 G2). */
    public const LIFECYCLE_EVENTS = ['installed', 'activated', 'deactivated', 'uninstalled'];

    /** Seconds a lifecycle notice may take: it must never hold up the admin. */
    private const LIFECYCLE_TIMEOUT_SECONDS = 3;

    /**
     * Creating a quote is a WRITE the buyer is waiting on, and it cannot safely be cut
     * short: an aborted POST may already have created the quote server-side. It keeps the
     * generous budget.
     */
    private const WRITE_TIMEOUT_SECONDS = 20;

    /**
     * Reads get a far smaller budget, because a read is always recoverable — the caller
     * either has a cached copy or degrades gracefully. The registration-config read used
     * to share the 20-second write budget, which is how a hung TackQuote could hold a
     * storefront page open for twenty seconds on a cache miss.
     */
    private const READ_TIMEOUT_SECONDS = 3;

    /**
     * @var Config
     */
    private $config;

    /**
     * @var Curl
     */
    private $curl;

    /**
     * @var Json
     */
    private $json;

    /**
     * @var LoggerInterface
     */
    private $logger;

    /**
     * @var LandingUrl
     */
    private $landingUrl;

    /**
     * @var PluginHeaders
     */
    private $pluginHeaders;

    /**
     * @param Config $config
     * @param Curl $curl
     * @param Json $json
     * @param LoggerInterface $logger
     * @param LandingUrl $landingUrl The accepted-quote checkout landing, advertised on every ping.
     * @param PluginHeaders $pluginHeaders
     */
    public function __construct(
        Config $config,
        Curl $curl,
        Json $json,
        LoggerInterface $logger,
        LandingUrl $landingUrl,
        PluginHeaders $pluginHeaders
    ) {
        $this->config = $config;
        $this->curl = $curl;
        $this->json = $json;
        $this->logger = $logger;
        $this->landingUrl = $landingUrl;
        $this->pluginHeaders = $pluginHeaders;
    }

    /**
     * Lightweight connectivity + API-key check.
     *
     * @param int|null $storeId
     * @return array{ok: bool, capabilities?: string[], message?: string}
     */
    public function testConnection(?int $storeId = null): array
    {
        $result = $this->getCapabilities($storeId);
        if ($result['ok']) {
            // Lane n10 G5: TackQuote accepts the key again, so the hidden buttons return.
            $this->config->clearKeyRevoked($this->config->getApiKey($storeId));

            return $result;
        }

        return ['ok' => false, 'message' => $result['message']];
    }

    /**
     * What the server supports beyond the 1.x contract (`ping` answers `capabilities`).
     *
     * An older server answers no list, which is "nothing new". Read through
     * Model\ServerCapabilities, which caches it; nothing else should call this.
     *
     * @param int|null $storeId
     * @return array{ok: bool, capabilities?: string[], status?: int, message?: string}
     */
    public function getCapabilities(?int $storeId = null): array
    {
        $result = $this->request('GET', self::PATH_PING, null, $storeId);
        if (!$result['ok']) {
            // The HTTP status (0: no answer) for Model\ServerCapabilities' failure log.
            return [
                'ok' => false,
                'status' => (int) ($result['status'] ?? 0),
                'message' => $result['message'] ?? 'Could not reach TackQuote.',
            ];
        }
        $caps = $result['data']['capabilities'] ?? [];

        return [
            'ok' => true,
            'capabilities' => is_array($caps) ? array_values(array_filter($caps, 'is_string')) : [],
        ];
    }

    /**
     * Tell TackQuote the module was turned on, off or removed (lane n10 G2):
     * `POST /integrations/magento/plugin-lifecycle` with `{event, pluginVersion?}`, 3 s.
     * Never throws (request() catches transport errors). Callers check the `lifecycle`
     * capability first through Model\ServerCapabilities.
     *
     * @param string $event
     * @param string $pluginVersion
     * @param int|null $storeId
     * @return bool
     */
    public function notifyLifecycle(string $event, string $pluginVersion = '', ?int $storeId = null): bool
    {
        if (!in_array($event, self::LIFECYCLE_EVENTS, true)) {
            return false;
        }
        $body = ['event' => $event];
        if ($pluginVersion !== '') {
            $body['pluginVersion'] = $pluginVersion;
        }

        return (bool) $this->request(
            'POST',
            self::PATH_PLUGIN_LIFECYCLE,
            $body,
            $storeId,
            '',
            self::LIFECYCLE_TIMEOUT_SECONDS
        )['ok'];
    }

    /**
     * The seller's registration policy.
     *
     * Which of companies/individuals are allowed, which company details are required,
     * and the seller's own custom questions.
     *
     * @param int|null $storeId
     * @return array{ok: bool, data?: array, message?: string}
     */
    public function getRegistrationConfig(?int $storeId = null): array
    {
        return $this->request('GET', self::PATH_REGISTRATION_CONFIG, null, $storeId);
    }

    /**
     * Create a quote request from a product page or quote-list submission.
     *
     * Registers the buyer — and their company, where the seller's policy allows — in the
     * process.
     *
     * @param array $payload {buyerEmail, firstName, lastName, phone, companyName,
     *                        company:{...}, customFields:{...}, note, source,
     *                        lineItems:[{sku,name,quantity,unitPrice,externalProductId[,targetPrice]}]
     *                        [, uploadIds:[...], uploadToken]}
     * @param int|null $storeId
     * @param string $idempotencyKey Guards against a double-click or a retry creating
     *                               two identical quotes.
     * @return array{ok: bool, id?: string, quoteNumber?: string, portalUrl?: string,
     *               company?: array|null, awaitingApproval?: bool, attachmentCount?: int|null,
     *               status?: int, message?: string, fields?: string[]}
     */
    public function createQuoteRequest(
        array $payload,
        ?int $storeId = null,
        string $idempotencyKey = ''
    ): array {
        $result = $this->request(
            'POST',
            self::PATH_QUOTE_REQUESTS,
            $payload,
            $storeId,
            $idempotencyKey
        );
        if (!$result['ok']) {
            return [
                'ok' => false,
                'status' => (int) ($result['status'] ?? 0),
                'message' => $result['message'] ?? 'Could not create the quote. Please try again.',
                'fields' => $result['fields'] ?? [],
            ];
        }

        $data = $result['data'] ?? [];

        return [
            'ok' => true,
            'id' => isset($data['id']) ? (string) $data['id'] : null,
            'quoteNumber' => isset($data['quoteNumber']) ? (string) $data['quoteNumber'] : null,
            'portalUrl' => isset($data['portalUrl']) ? (string) $data['portalUrl'] : null,
            'company' => isset($data['company']) && is_array($data['company']) ? $data['company'] : null,
            'awaitingApproval' => !empty($data['awaitingApproval']),
            // Additive on servers with the `attachments` capability: how many files the
            // quote carries. Null from an older server.
            'attachmentCount' => isset($data['attachmentCount']) ? (int) $data['attachmentCount'] : null,
        ];
    }

    /**
     * Perform one authenticated request against the TackQuote API.
     *
     * @param string $method
     * @param string $path Path beginning with '/'.
     * @param array|null $body
     * @param int|null $storeId
     * @param string $idempotencyKey
     * @param int|null $timeoutSeconds Null for the budget the verb gives.
     * @return array{ok: bool, data?: array, status?: int, message?: string, fields?: string[]}
     */
    private function request(
        string $method,
        string $path,
        ?array $body,
        ?int $storeId,
        string $idempotencyKey = '',
        ?int $timeoutSeconds = null
    ): array {
        $apiKey = $this->config->getApiKey($storeId);
        if ($apiKey === '') {
            return ['ok' => false, 'message' => 'No TackQuote API key configured.'];
        }

        $url = $this->config->getApiBaseUrl($storeId) . $path;

        /*
         * GET here is only ever the ping or the registration-config read, and POST is only
         * ever quote creation, so keying the budget off the verb needs no extra parameter
         * and cannot drift out of sync with the call sites.
         */
        $this->curl->setTimeout(
            $timeoutSeconds ?? ($method === 'GET' ? self::READ_TIMEOUT_SECONDS : self::WRITE_TIMEOUT_SECONDS)
        );
        $this->curl->addHeader('Authorization', 'Bearer ' . $apiKey);
        $this->curl->addHeader('X-Api-Key', $apiKey);
        $this->curl->addHeader('Content-Type', 'application/json');
        $this->curl->addHeader('Accept', 'application/json');
        $pluginHeaders = $this->pluginHeaders->get($storeId);
        $version = $pluginHeaders[PluginHeaders::HEADER_VERSION] ?? '';
        $this->curl->addHeader('User-Agent', 'TackQuote-Magento2' . ($version === '' ? '' : '/' . $version));
        if ($path === self::PATH_PING) {
            // Where this store takes an accepted-quote checkout link, or `off`
            // (Model\QuoteCheckout\LandingUrl). An older server ignores the header.
            $this->curl->addHeader(LandingUrl::HEADER, $this->landingUrl->headerValue($storeId));
        }
        // Informational, on every request (Model\Api\PluginHeaders); never a credential.
        foreach ($pluginHeaders as $name => $value) {
            $this->curl->addHeader($name, $value);
        }

        /*
         * Server-side duplicate suppression.
         *
         * This was suppressed for a while: TackQuote's idempotency layer wrote to
         * `api_idempotency_keys` — a FORCE-RLS table — without establishing a tenant
         * context, so any request carrying the header failed with "new row violates
         * row-level security policy" and returned 500. No plugin had ever sent the header,
         * so the defect had never surfaced. It is now fixed upstream and verified here:
         * the same key replays the original quote instead of creating a second one.
         *
         * Model\IdempotencyGuard is deliberately KEPT alongside this rather than replaced.
         * The two catch different things — the guard stops a double-click before it leaves
         * the store at all, while this catches retries the guard cannot see (a second
         * Magento node, or after a cache flush).
         */
        if ($idempotencyKey !== '') {
            $this->curl->addHeader('Idempotency-Key', $idempotencyKey);
        }

        try {
            if ($method === 'GET') {
                $this->curl->get($url);
            } else {
                $this->curl->post($url, $body !== null ? $this->json->serialize($body) : '');
            }
        } catch (\Exception $e) {
            $this->logger->error('TackQuote API request failed: ' . $e->getMessage());
            return ['ok' => false, 'message' => 'Could not reach the TackQuote API.'];
        }

        $status = (int) $this->curl->getStatus();
        $rawBody = (string) $this->curl->getBody();
        $decoded = [];
        if ($rawBody !== '') {
            try {
                $decoded = $this->json->unserialize($rawBody);
            } catch (\Exception $e) {
                $decoded = [];
            }
        }

        if ($status < 200 || $status >= 300) {
            $message = is_array($decoded) && isset($decoded['message'])
                ? (is_array($decoded['message']) ? implode(', ', $decoded['message']) : (string) $decoded['message'])
                : sprintf('TackQuote API returned HTTP %d.', $status);
            /*
             * The PARSED message only — never $rawBody. TackQuote echoes the submitted
             * document back in a validation error, so logging the body wrote the buyer's
             * email address, company name and postal address into var/log/ on every 400.
             * The status plus the API's own message is everything an operator needs to
             * tell "wrong key" from "missing field" from "TackQuote is down".
             */
            $this->logger->warning(sprintf('TackQuote API error %d: %s', $status, $message));
            $code = is_array($decoded) ? ($decoded['code'] ?? '') : '';
            $code = is_string($code) ? $code : '';
            if ($status === 401 && $code === 'api_key_invalid') {
                // Lane n10 G5: TackQuote revoked this key. Hide the storefront buttons until a
                // Test connection succeeds or another key is saved.
                $this->config->markKeyRevoked($apiKey);
            }

            return [
                'ok' => false,
                'status' => $status,
                'code' => $code,
                'message' => $message,
                'fields' => $this->refusedFields($decoded),
            ];
        }

        return ['ok' => true, 'data' => is_array($decoded) ? $decoded : []];
    }

    /**
     * The fields an answer refuses, by their path in the request ("buyerEmail", "lineItems.0.name").
     *
     * Such an answer has a list for a `message`, written for developers. An older TackQuote sends
     * only that list, where each text starts with the path.
     *
     * @param mixed $decoded
     * @return string[] Empty when the message is a sentence written for people.
     */
    private function refusedFields($decoded): array
    {
        $fields = [];
        $named = is_array($decoded) ? ($decoded['fields'] ?? []) : [];
        foreach (is_array($named) ? $named : [] as $field) {
            $fields[] = is_array($field) && is_string($field['field'] ?? null) ? $field['field'] : '';
        }
        $texts = is_array($decoded) ? ($decoded['message'] ?? []) : [];
        if ($fields === [] && is_array($texts)) {
            foreach ($texts as $text) {
                $fields[] = is_string($text) ? explode(' ', $text)[0] : '';
            }
        }

        return $fields;
    }
}
