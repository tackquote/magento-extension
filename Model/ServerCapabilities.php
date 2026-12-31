<?php
/**
 * What the TackQuote server says it supports for this module, cached per API key. The ONLY
 * reader of `GET /v1/integrations/magento/ping`'s capability list.
 *
 * `capabilities` (tack apps/api/src/modules/integrations/magento/magento-plugin.controller.ts,
 * MAGENTO_PLUGIN_CAPABILITIES): `targetPrice`, `attachments`, `customerIdentity`. A server
 * without the list is an OLDER server, and an older server either refuses a newer field with
 * the whole quote request (`uploadIds`, `uploadToken`) or accepts it and drops it
 * (`targetPrice`). So a field travels only when its flag is listed, the same rule the
 * WooCommerce plugin follows (Tack_Api_Client::server_capabilities()).
 *
 * COLD CACHE: FETCHED ON DEMAND. supports(..., true) and get() ping when nothing is cached
 * (after `cache:flush`, before the first cron tick, after a key change), so the storefront does
 * not lose attachments, the policy-driven identity or net terms until the next cron run. The
 * read budget is the API client's 3-second GET timeout, paid once: the answer is cached for two
 * hours and Cron\WarmServerCapabilities rewrites it. getCached() never pings (the admin
 * Overview).
 *
 * PACE: the ping counts toward the seller's monthly API calls, so cron asks every EVERY seconds
 * (one hour) and once per API key: store views with the same key share one entry.
 *
 * FAILURE: a failed ping is remembered as "nothing new" until Model\AskSchedule allows the next
 * one (five minutes at first), so an outage costs one timeout then; a previously cached list is
 * kept rather than switching features off over one failed call. Every failure is logged at WARNING with the
 * HTTP status and reason, and the latest one is recorded (lastFailure()) for the Overview's
 * cron row; a later success with the same key clears it.
 *
 * NOT FLUSHED BY A SETTINGS SAVE: the entry has its own cache tag (not TACKQUOTE_CONFIG, which
 * Observer\FlushRegistrationConfig cleans on every save of the TackQuote section) and is stored
 * under a hash of the two settings its answer depends on, `general/api_base_url` and the API
 * key. A save keeps it and makes the next cron run ask (askNow()); a different URL or key has no
 * entry yet, and the next read asks.
 *
 * @package TackQuote_Quotes
 */

declare(strict_types=1);

namespace TackQuote\Quotes\Model;

use Magento\Framework\App\CacheInterface;
use Magento\Framework\Serialize\Serializer\Json;
use Psr\Log\LoggerInterface;
use TackQuote\Quotes\Model\Api\Client;

class ServerCapabilities
{
    /** `lineItems[].targetPrice` reaches the quote line as the buyer's requested price. */
    public const TARGET_PRICE = 'targetPrice';

    /** Quote-request files: `/storefront/v1/quote-upload` + `uploadIds` on the request. */
    public const ATTACHMENTS = 'attachments';

    /** `POST /storefront-pricing/cart`: one call for the whole cart, a product's options together. */
    public const CART_OPTION_PRICES = 'cart_option_prices';

    /** `POST /storefront-pricing/option-grid`: the size grid's layout, rules and prices. */
    public const OPTION_GRID = 'option_grid';

    /** What state() answers: a list is cached, nothing has been asked yet, the last ask failed. */
    public const STATE_OK = 'ok';
    public const STATE_WAITING = 'waiting';
    public const STATE_FAILED = 'failed';

    private const CACHE_KEY_PREFIX = 'tackquote_server_capabilities_';
    private const CACHE_TAG = 'TACKQUOTE_CAPABILITIES';
    private const CACHE_TTL = 7200;

    /** Seconds between two pings. */
    public const EVERY = 3600;

    private const LAST_FAILURE_KEY = 'tackquote_server_capabilities_last_failure';
    private const LAST_FAILURE_TTL = 86400;
    private const REASON_MAX = 200;

    /**
     * @var Client
     */
    private $client;

    /**
     * @var CacheInterface
     */
    private $cache;

    /**
     * @var Json
     */
    private $json;

    /**
     * @var Config
     */
    private $config;

    /**
     * @var LoggerInterface
     */
    private $logger;

    /**
     * @var AskSchedule
     */
    private $schedule;

    /**
     * @param Client $client
     * @param CacheInterface $cache
     * @param Json $json
     * @param Config $config
     * @param LoggerInterface $logger
     * @param AskSchedule $schedule
     */
    public function __construct(
        Client $client,
        CacheInterface $cache,
        Json $json,
        Config $config,
        LoggerInterface $logger,
        AskSchedule $schedule
    ) {
        $this->client = $client;
        $this->cache = $cache;
        $this->json = $json;
        $this->config = $config;
        $this->logger = $logger;
        $this->schedule = $schedule;
    }

    /**
     * Whether the server lists a capability.
     *
     * @param string $capability One of the constants above, or AccountIdentity::CAPABILITY.
     * @param int|null $storeId
     * @param bool $mayFetch True: ask the server when nothing is cached. False: cache only.
     * @return bool
     */
    public function supports(string $capability, ?int $storeId = null, bool $mayFetch = false): bool
    {
        $list = $mayFetch ? $this->get($storeId) : $this->getCached($storeId);

        return in_array($capability, $list, true);
    }

    /**
     * The cached list, or []. NEVER calls TackQuote.
     *
     * @param int|null $storeId
     * @return string[]
     */
    public function getCached(?int $storeId = null): array
    {
        if (!$this->config->isConfigured($storeId)) {
            return [];
        }

        return $this->load($storeId)['caps'];
    }

    /**
     * The list, fetching on a miss (a cold cache, or one written for another URL or key).
     *
     * @param int|null $storeId
     * @return string[]
     */
    public function get(?int $storeId = null): array
    {
        if (!$this->config->isConfigured($storeId)) {
            return [];
        }
        $entry = $this->load($storeId);

        return $entry['hit'] ? $entry['caps'] : $this->refresh($storeId);
    }

    /**
     * Ask again when it is time to (Cron\WarmServerCapabilities, every minute).
     *
     * @param int|null $storeId
     * @return void
     */
    public function refreshIfDue(?int $storeId = null): void
    {
        $credentials = $this->config->getCredentialsHash($storeId);
        if ($this->schedule->isDue(AskSchedule::PING, $credentials, self::EVERY)) {
            $this->refresh($storeId);
        }
    }

    /**
     * Ping at the next cron run, keeping the list until then: the settings were saved.
     *
     * @return void
     */
    public function askNow(): void
    {
        $this->schedule->askNow(AskSchedule::PING);
    }

    /**
     * Ask the server and store the answer. Blocks on the network.
     *
     * @param int|null $storeId
     * @return string[]
     */
    public function refresh(?int $storeId = null): array
    {
        if (!$this->config->isConfigured($storeId)) {
            return [];
        }

        $answer = $this->client->getCapabilities($storeId);
        if (empty($answer['ok'])) {
            $wait = $this->schedule->asked(
                AskSchedule::PING,
                $this->config->getCredentialsHash($storeId),
                self::EVERY,
                (int) ($answer['status'] ?? 0)
            );
            $existing = $this->load($storeId);
            $keep = $existing['hit'] && $existing['caps'] !== [];
            $reason = $this->reason($answer);
            $this->logger->warning(sprintf(
                'TackQuote: the server capability check for store %d failed (%s); %s',
                (int) $storeId,
                $reason,
                $keep
                    ? 'keeping the capabilities already known.'
                    : sprintf('treating the server as offering nothing new for %d seconds.', $wait)
            ));
            $this->recordFailure($storeId, $reason);
            if (!$keep) {
                $this->save($storeId, ['failed' => true], $wait);
            }

            return $keep ? $existing['caps'] : [];
        }

        return $this->remember((array) ($answer['capabilities'] ?? []), $storeId);
    }

    /**
     * Store the list of a ping that was answered (also the Overview's Test connection).
     *
     * @param array $capabilities
     * @param int|null $storeId
     * @return string[]
     */
    public function remember(array $capabilities, ?int $storeId = null): array
    {
        $caps = array_values(array_filter($capabilities, 'is_string'));
        $this->schedule->asked(AskSchedule::PING, $this->config->getCredentialsHash($storeId), self::EVERY);
        $this->save($storeId, ['caps' => $caps, 'at' => time()], self::CACHE_TTL);
        $this->clearFailure($storeId);

        return $caps;
    }

    /**
     * Forget the list for a store, so the next check pings again.
     *
     * Called when the server refused a field the cache said it takes: the store now talks
     * to an older server, or one was rolled back. A list younger than AskSchedule::RETRY_AFTER
     * is kept: the server has just confirmed it, and a server that lists what it then refuses
     * must not cost one ping for every page or cart.
     *
     * @param int|null $storeId
     * @return void
     */
    public function forget(?int $storeId = null): void
    {
        $entry = $this->load($storeId);
        if (!$entry['failed'] && $entry['at'] <= time() - AskSchedule::RETRY_AFTER) {
            $this->cache->remove($this->key($storeId));
        }
    }

    /**
     * Where a store view's list stands, for the admin Overview. NEVER calls TackQuote.
     *
     * `ok`: a list is cached (it may be empty: an older server). `failed`: the last check with
     * this store view's key failed and nothing is cached. `waiting`: nothing has been asked yet.
     *
     * @param int|null $storeId
     * @return string One of the STATE_* constants.
     */
    public function state(?int $storeId = null): string
    {
        $entry = $this->load($storeId);
        if ($entry['hit'] && !$entry['failed']) {
            return self::STATE_OK;
        }
        if ($entry['failed'] || $this->failedWith($storeId)) {
            return self::STATE_FAILED;
        }

        return self::STATE_WAITING;
    }

    /**
     * The latest failed capability check of any store view in the last day, or null.
     *
     * @return array{at: string, storeId: int, reason: string}|null `at` is UTC, `Y-m-d H:i:s`.
     */
    public function lastFailure(): ?array
    {
        $failure = $this->readFailure();

        return $failure === null ? null : [
            'at' => $failure['at'],
            'storeId' => (int) ($failure['storeId'] ?? 0),
            'reason' => $failure['reason'],
        ];
    }

    /**
     * The recorded failure as stored, or null when there is none or it cannot be read.
     *
     * @return array|null
     */
    private function readFailure(): ?array
    {
        $raw = $this->cache->load(self::LAST_FAILURE_KEY);
        if (!is_string($raw) || $raw === '') {
            return null;
        }
        try {
            $decoded = $this->json->unserialize($raw);
        } catch (\Exception $e) {
            return null;
        }
        if (!is_array($decoded) || !is_string($decoded['at'] ?? null) || !is_string($decoded['reason'] ?? null)) {
            return null;
        }

        return $decoded;
    }

    /**
     * Read the entry of a store view's URL and key.
     *
     * @param int|null $storeId
     * @return array{hit: bool, failed: bool, caps: string[], at: int}
     */
    private function load(?int $storeId): array
    {
        $miss = ['hit' => false, 'failed' => false, 'caps' => [], 'at' => 0];
        $raw = $this->cache->load($this->key($storeId));
        if (!is_string($raw) || $raw === '') {
            return $miss;
        }
        try {
            $decoded = $this->json->unserialize($raw);
        } catch (\Exception $e) {
            return $miss;
        }
        if (!is_array($decoded)) {
            return $miss;
        }
        if (!empty($decoded['failed'])) {
            return ['hit' => true, 'failed' => true, 'caps' => [], 'at' => 0];
        }
        if (!is_array($decoded['caps'] ?? null)) {
            return $miss;
        }

        return [
            'hit' => true,
            'failed' => false,
            'caps' => array_values(array_filter($decoded['caps'], 'is_string')),
            'at' => (int) ($decoded['at'] ?? 0),
        ];
    }

    /**
     * Store the entry of a store view's URL and key.
     *
     * @param int|null $storeId
     * @param array $entry
     * @param int $ttl
     * @return void
     */
    private function save(?int $storeId, array $entry, int $ttl): void
    {
        $this->cache->save($this->json->serialize($entry), $this->key($storeId), [self::CACHE_TAG], $ttl);
    }

    /**
     * Remember the latest failure for the Overview.
     *
     * @param int|null $storeId
     * @param string $reason
     * @return void
     */
    private function recordFailure(?int $storeId, string $reason): void
    {
        $this->cache->save(
            $this->json->serialize([
                'at' => gmdate('Y-m-d H:i:s'),
                'storeId' => (int) $storeId,
                'reason' => $reason,
                'cred' => $this->config->getCredentialsHash($storeId),
            ]),
            self::LAST_FAILURE_KEY,
            [self::CACHE_TAG],
            self::LAST_FAILURE_TTL
        );
    }

    /**
     * Whether the recorded failure was with this store view's URL and key.
     *
     * @param int|null $storeId
     * @return bool
     */
    private function failedWith(?int $storeId): bool
    {
        $failure = $this->readFailure();

        return $failure !== null
            && ($failure['cred'] ?? null) === $this->config->getCredentialsHash($storeId);
    }

    /**
     * Forget the recorded failure when it was with this store view's URL and key.
     *
     * @param int|null $storeId
     * @return void
     */
    private function clearFailure(?int $storeId): void
    {
        if ($this->failedWith($storeId)) {
            $this->cache->remove(self::LAST_FAILURE_KEY);
        }
    }

    /**
     * "HTTP 503: <the API's message>", or the transport message. Never a response body.
     *
     * @param array $answer
     * @return string
     */
    private function reason(array $answer): string
    {
        $status = (int) ($answer['status'] ?? 0);
        $message = trim((string) ($answer['message'] ?? ''));
        if ($message === '') {
            $message = 'no answer';
        }
        $reason = $status > 0 ? sprintf('HTTP %d: %s', $status, $message) : $message;

        return mb_substr($reason, 0, self::REASON_MAX);
    }

    /**
     * Cache key for a store view's URL and key.
     *
     * @param int|null $storeId
     * @return string
     */
    private function key(?int $storeId): string
    {
        return self::CACHE_KEY_PREFIX . $this->config->getCredentialsHash($storeId);
    }
}
