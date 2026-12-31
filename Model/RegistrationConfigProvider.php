<?php
/**
 * Fetches the seller's registration policy from TackQuote and caches it.
 *
 * The storefront form has to know what to render BEFORE anyone submits: whether
 * companies or individuals are allowed, which company details the seller requires, and
 * the seller's own custom questions. Hardcoding one shape in the template would make
 * every policy setting in TackQuote unenforceable in the Magento UI.
 *
 * CACHING — this response is visitor-independent: it depends only on the tenant's
 * settings, not on who is browsing. That makes it safe to render into full-page-cached
 * HTML, unlike the form key, which is per-session and must never be baked into a cached
 * page (see the FPC defect fixed in button.phtml).
 *
 * READ PATH — Block\QuoteList renders the form on every storefront page and reads get():
 * Cron\WarmRegistrationConfig keeps the policy cached, and when the cache is cold (a cache
 * flush, a settings save, before the first cron run) the block asks TackQuote once instead of
 * rendering contact fields only until the next cron run (devstore Q/A findings #2, #12). The
 * cost is bounded: the API client's 3-second read timeout, and a failure remembered until
 * Model\AskSchedule allows the next question. getCached() is still here for callers that must
 * never ask.
 *
 * PACE: this read counts toward the seller's monthly API calls, so cron asks every EVERY
 * seconds (30 minutes) and once per API key: store views with the same key share one entry.
 *
 * FAILURE MODE — a TackQuote outage must not take the quote button down with it. With no
 * policy the form degrades to contact fields only, which still produces a usable quote
 * request, and TackQuote re-checks the policy server-side on submit. A failed refresh
 * therefore never discards a policy that is already cached: better to render last-known
 * -good for up to CACHE_TTL than to strip the company step off a working storefront
 * because one cron run could not reach the API.
 *
 * @package TackQuote_Quotes
 */

declare(strict_types=1);

namespace TackQuote\Quotes\Model;

use Magento\Framework\App\CacheInterface;
use Magento\Framework\Serialize\Serializer\Json;
use Psr\Log\LoggerInterface;
use TackQuote\Quotes\Model\Api\Client;

class RegistrationConfigProvider
{
    private const CACHE_KEY_PREFIX = 'tackquote_registration_config_';
    private const CACHE_TAG = 'TACKQUOTE_CONFIG';

    /**
     * Seconds between two questions, and so how old the policy can be.
     */
    public const EVERY = 1800;

    /**
     * Deliberately LONGER than EVERY, so a running store never has an expiry gap: the entry
     * only lapses when cron has stopped, or TackQuote has not answered, for two hours.
     */
    private const CACHE_TTL = 7200;

    /**
     * Marker stored when a fetch fails AND nothing is cached yet, so a broken or
     * unreachable TackQuote is not re-requested on every single product-page render by the
     * on-demand get() path.
     */
    private const FAILURE_MARKER = '__tackquote_unavailable__';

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
     * The seller's registration policy, from cache where possible, fetching on a miss.
     *
     * Fetches only on a miss; a failed fetch is remembered until the next question is due (see
     * the class comment for why the storefront form uses this).
     *
     * @param int|null $storeId
     * @return array<string, mixed>|null Null when TackQuote is unconfigured or unreachable.
     */
    public function get(?int $storeId = null): ?array
    {
        if (!$this->config->isConfigured($storeId)) {
            return null;
        }

        $entry = $this->loadEntry($storeId);
        if ($entry['hit']) {
            return $entry['policy'];
        }

        return $this->refresh($storeId);
    }

    /**
     * The cached policy, or null. NEVER calls TackQuote.
     *
     * For callers that must never wait on TackQuote.
     *
     * @param int|null $storeId
     * @return array<string, mixed>|null
     */
    public function getCached(?int $storeId = null): ?array
    {
        if (!$this->config->isConfigured($storeId)) {
            return null;
        }

        return $this->loadEntry($storeId)['policy'];
    }

    /**
     * Ask again when it is time to (Cron\WarmRegistrationConfig, every minute).
     *
     * @param int|null $storeId
     * @return void
     */
    public function refreshIfDue(?int $storeId = null): void
    {
        $credentials = $this->config->getCredentialsHash($storeId);
        if ($this->schedule->isDue(AskSchedule::REGISTRATION, $credentials, self::EVERY)) {
            $this->refresh($storeId);
        }
    }

    /**
     * Fetch the policy from TackQuote and store it. Blocks on the network.
     *
     * @param int|null $storeId
     * @return array<string, mixed>|null The policy now in effect for this store.
     */
    public function refresh(?int $storeId = null): ?array
    {
        if (!$this->config->isConfigured($storeId)) {
            return null;
        }

        $key = $this->cacheKey($storeId);
        $response = $this->client->getRegistrationConfig($storeId);

        $answered = !empty($response['ok']) && is_array($response['data'] ?? null);
        $wait = $this->schedule->asked(
            AskSchedule::REGISTRATION,
            $this->config->getCredentialsHash($storeId),
            self::EVERY,
            $answered ? null : (int) ($response['status'] ?? 0)
        );

        if (!$answered) {
            $existing = $this->loadEntry($storeId)['policy'];

            $this->logger->warning(
                'TackQuote: registration config unavailable — '
                . ($existing !== null
                    ? 'keeping the previously cached policy. '
                    : 'the quote form will show contact fields only. ')
                . ($response['message'] ?? '')
            );

            if ($existing === null) {
                $this->cache->save(self::FAILURE_MARKER, $key, [self::CACHE_TAG], $wait);
            }

            return $existing;
        }

        $this->cache->save(
            $this->json->serialize($response['data']),
            $key,
            [self::CACHE_TAG],
            self::CACHE_TTL
        );

        return $response['data'];
    }

    /**
     * Drop the cached policy, e.g. after an admin changes the API credentials.
     *
     * The next page or cron run then asks at once.
     *
     * @return void
     */
    public function flush(): void
    {
        $this->cache->clean([self::CACHE_TAG]);
        $this->schedule->askNow(AskSchedule::REGISTRATION);
    }

    /**
     * Read the cache entry a store view uses.
     *
     * `hit` distinguishes "we know the policy is unavailable" (the failure marker, a hit
     * with a null policy) from "we have not looked yet" (a miss). Without that distinction
     * get() cannot tell whether it is allowed to re-request.
     *
     * @param int|null $storeId
     * @return array{hit: bool, policy: array<string, mixed>|null}
     */
    private function loadEntry(?int $storeId): array
    {
        $cached = $this->cache->load($this->cacheKey($storeId));

        if ($cached === self::FAILURE_MARKER) {
            return ['hit' => true, 'policy' => null];
        }

        if (is_string($cached) && $cached !== '') {
            try {
                $decoded = $this->json->unserialize($cached);
                if (is_array($decoded)) {
                    return ['hit' => true, 'policy' => $decoded];
                }
            } catch (\Exception $e) {
                // Fall through and treat as a miss rather than trusting a corrupt entry.
                $this->logger->debug('TackQuote: discarding unreadable cached registration config.');
            }
        }

        return ['hit' => false, 'policy' => null];
    }

    /**
     * Cache identifier of the policy for a store view's API key.
     *
     * @param int|null $storeId
     * @return string
     */
    private function cacheKey(?int $storeId): string
    {
        return self::CACHE_KEY_PREFIX . $this->config->getCredentialsHash($storeId);
    }
}
