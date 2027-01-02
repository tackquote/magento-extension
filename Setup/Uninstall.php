<?php
/**
 * `bin/magento module:uninstall TackQuote_Quotes` (lane n10 G2): tells TackQuote the module
 * is being removed, while its API key is still saved.
 *
 * Magento runs a module's Setup\Uninstall only through module:uninstall, which works for a
 * module installed with Composer; a module copied into app/code and deleted by hand never
 * runs it. README tells merchants to press Disconnect first in that case.
 *
 * Sent only when TackQuote's ping lists `lifecycle`, 3 s, and never throws: removing the
 * module must not wait on or fail because of TackQuote. Nothing is deleted here: the table
 * `tackquote_priced_order` stays too, because a module installed again must still know which
 * accepted quotes it has placed (Model\PricedOrder\Ledger). README says how to delete it.
 *
 * @package TackQuote_Quotes
 */

declare(strict_types=1);

namespace TackQuote\Quotes\Setup;

use Magento\Framework\Setup\ModuleContextInterface;
use Magento\Framework\Setup\SchemaSetupInterface;
use Magento\Framework\Setup\UninstallInterface;
use TackQuote\Quotes\Model\Api\Client;
use TackQuote\Quotes\Model\Config;
use TackQuote\Quotes\Model\ServerCapabilities;
use TackQuote\Quotes\Observer\LifecycleOnEnabledChange;

class Uninstall implements UninstallInterface
{
    /** @var Config */
    private $config;

    /** @var Client */
    private $client;

    /** @var ServerCapabilities */
    private $capabilities;

    /**
     * @param Config $config
     * @param Client $client
     * @param ServerCapabilities $capabilities
     */
    public function __construct(Config $config, Client $client, ServerCapabilities $capabilities)
    {
        $this->config = $config;
        $this->client = $client;
        $this->capabilities = $capabilities;
    }

    /**
     * Tell TackQuote the module is being removed, when its server takes that message.
     *
     * @param SchemaSetupInterface $setup
     * @param ModuleContextInterface $context
     * @return void
     */
    public function uninstall(SchemaSetupInterface $setup, ModuleContextInterface $context)
    {
        try {
            if ($this->config->getApiKey() !== ''
                && LifecycleOnEnabledChange::serverTakesLifecycle($this->config, $this->client, $this->capabilities)) {
                $this->client->notifyLifecycle('uninstalled');
            }
        } catch (\Throwable $e) {
            // Removing the module must never fail because TackQuote did not answer.
            return;
        }
    }
}
