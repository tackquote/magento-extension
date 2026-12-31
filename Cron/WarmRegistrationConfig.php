<?php
/**
 * Keeps the seller's registration policy in cache so no shopper ever waits for it.
 *
 * This job keeps one outbound HTTP call out of the storefront render path in a running
 * store. Block\QuoteList renders on every page and needs the policy to decide which company
 * and custom fields to draw; it reads RegistrationConfigProvider::get(), which answers from
 * the cache this job keeps warm and asks TackQuote itself only when that cache is cold.
 *
 * SCHEDULING: Magento starts this job every minute (etc/crontab.xml), but the read counts
 * toward the seller's monthly API calls, so TackQuote is asked only when Model\AskSchedule says
 * so: every 30 minutes, once per API key, at a minute that differs between stores. The cache
 * TTL (2 hours) is longer, so the storefront never sees a gap. After a cache flush the
 * storefront asks on its own (RegistrationConfigProvider::get()), so the form no longer waits
 * for this job.
 *
 * Unconfigured and inactive store views are skipped, so the real request volume is one
 * small GET per API key that is actually switched on.
 *
 * @package TackQuote_Quotes
 */

declare(strict_types=1);

namespace TackQuote\Quotes\Cron;

use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;
use TackQuote\Quotes\Model\Config;
use TackQuote\Quotes\Model\RegistrationConfigProvider;

class WarmRegistrationConfig
{
    /**
     * @var StoreManagerInterface
     */
    private $storeManager;

    /**
     * @var Config
     */
    private $config;

    /**
     * @var RegistrationConfigProvider
     */
    private $registrationConfig;

    /**
     * @var LoggerInterface
     */
    private $logger;

    /**
     * @param StoreManagerInterface $storeManager
     * @param Config $config
     * @param RegistrationConfigProvider $registrationConfig
     * @param LoggerInterface $logger
     */
    public function __construct(
        StoreManagerInterface $storeManager,
        Config $config,
        RegistrationConfigProvider $registrationConfig,
        LoggerInterface $logger
    ) {
        $this->storeManager = $storeManager;
        $this->config = $config;
        $this->registrationConfig = $registrationConfig;
        $this->logger = $logger;
    }

    /**
     * Refresh the cached policy for every API key in use, when it is time to.
     *
     * @return void
     */
    public function execute(): void
    {
        $done = [];
        foreach ($this->storeManager->getStores() as $store) {
            $storeId = (int) $store->getId();

            if (!$store->getIsActive() || !$this->config->isConfigured($storeId)) {
                continue;
            }

            /*
             * One unreachable store view must not stop the others being warmed — a cron
             * job that dies partway through leaves some storefronts silently degraded.
             * RegistrationConfigProvider already handles an API-level failure
             * (it keeps the previous policy); this catches anything below that, such as a
             * store whose configuration cannot be read at all.
             */
            try {
                $credentials = $this->config->getCredentialsHash($storeId);
                if (isset($done[$credentials])) {
                    continue; // Another store view with the same key.
                }
                $done[$credentials] = true;
                $this->registrationConfig->refreshIfDue($storeId);
            } catch (\Exception $e) {
                $this->logger->warning(
                    sprintf(
                        'TackQuote: could not warm the registration config for store %d: %s',
                        $storeId,
                        $e->getMessage()
                    )
                );
            }
        }
    }
}
