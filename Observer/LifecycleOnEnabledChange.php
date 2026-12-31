<?php
/**
 * Tells TackQuote when the merchant turns the module's "Enable TackQuote" setting on or off
 * (lane n10 G2).
 *
 * Magento has no hook for `bin/magento module:enable|disable`, so the merchant-facing switch
 * is this setting. The section-saved event does not say what the value was before, so the
 * last state TackQuote was told is kept in a flag; a store that never sent one counts as
 * `activated`, which is what an installed, working module is. Only a change is sent.
 *
 * Sent only when TackQuote's ping lists `lifecycle` (an older server has no such route),
 * 3 s, and never throws: saving settings must not wait on or fail because of TackQuote.
 *
 * @package TackQuote_Quotes
 */

declare(strict_types=1);

namespace TackQuote\Quotes\Observer;

use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Framework\FlagManager;
use TackQuote\Quotes\Model\Api\Client;
use TackQuote\Quotes\Model\Config;
use TackQuote\Quotes\Model\ServerCapabilities;

class LifecycleOnEnabledChange implements ObserverInterface
{
    /** FlagManager code holding the last lifecycle state TackQuote was told. */
    public const FLAG_CODE = 'tackquote_lifecycle_state';

    /** The capability TackQuote's ping lists when it takes plugin-lifecycle. */
    public const CAPABILITY = 'lifecycle';

    /** @var Config */
    private $config;

    /** @var Client */
    private $client;

    /** @var ServerCapabilities */
    private $capabilities;

    /** @var FlagManager */
    private $flags;

    /**
     * @param Config $config
     * @param Client $client
     * @param ServerCapabilities $capabilities
     * @param FlagManager $flags
     */
    public function __construct(Config $config, Client $client, ServerCapabilities $capabilities, FlagManager $flags)
    {
        $this->config = $config;
        $this->client = $client;
        $this->capabilities = $capabilities;
        $this->flags = $flags;
    }

    /**
     * Send `activated` or `deactivated` when the module's switch has changed.
     *
     * @param Observer $observer
     * @return void
     */
    public function execute(Observer $observer): void
    {
        try {
            $now = $this->config->isEnabled() ? 'activated' : 'deactivated';
            $last = (string) ($this->flags->getFlagData(self::FLAG_CODE) ?: 'activated');
            if ($now === $last || $this->config->getApiKey() === '') {
                return;
            }
            if (!self::serverTakesLifecycle($this->config, $this->client, $this->capabilities)) {
                return;
            }
            if ($this->client->notifyLifecycle($now)) {
                $this->flags->saveFlag(self::FLAG_CODE, $now);
            }
        } catch (\Throwable $e) {
            // A lifecycle notice must never fail a settings save.
            return;
        }
    }

    /**
     * Whether TackQuote's ping lists `lifecycle`.
     *
     * ServerCapabilities answers [] for a store whose module is switched off
     * (Config::isConfigured() needs isEnabled()), and switching it off is exactly when
     * `deactivated` must go out. So while the module is off, the ping is read here
     * directly (3 s GET, Client::getCapabilities() needs only the API key); while it is
     * on, the cached list is used.
     *
     * @param Config $config
     * @param Client $client
     * @param ServerCapabilities $capabilities
     * @return bool
     */
    // phpcs:ignore Magento2.Functions.StaticFunction -- also asked by Setup/Uninstall.php
    public static function serverTakesLifecycle(Config $config, Client $client, ServerCapabilities $capabilities): bool
    {
        if ($config->isEnabled()) {
            return $capabilities->supports(self::CAPABILITY, null, true);
        }
        $answer = $client->getCapabilities();

        return !empty($answer['ok'])
            && in_array(self::CAPABILITY, (array) ($answer['capabilities'] ?? []), true);
    }
}
