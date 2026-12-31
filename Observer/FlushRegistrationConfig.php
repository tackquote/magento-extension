<?php
/**
 * Drops the cached registration policy when an admin changes TackQuote's settings.
 *
 * Without this, pasting a new API key — or pointing the module at a different TackQuote
 * deployment — left the policy fetched with the OLD credentials in cache for up to an
 * hour, so the storefront form kept rendering the previous tenant's company and custom
 * fields. RegistrationConfigProvider::flush() had existed since the module's first version
 * with no caller at all.
 *
 * Flush only, deliberately: re-fetching here would put up to one 3-second API call per
 * store view inside the admin's Save request, which on a multi-store install is how a
 * settings save turns into a gateway timeout. The next storefront page asks for the policy
 * itself, and the next cron run (every minute) asks for both the policy and what the server
 * supports. The list of what it supports is kept until that ping is answered.
 *
 * @package TackQuote_Quotes
 */

declare(strict_types=1);

namespace TackQuote\Quotes\Observer;

use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use TackQuote\Quotes\Model\RegistrationConfigProvider;
use TackQuote\Quotes\Model\ServerCapabilities;

class FlushRegistrationConfig implements ObserverInterface
{
    /**
     * @var RegistrationConfigProvider
     */
    private $registrationConfig;

    /**
     * @var ServerCapabilities
     */
    private $capabilities;

    /**
     * @param RegistrationConfigProvider $registrationConfig
     * @param ServerCapabilities $capabilities
     */
    public function __construct(RegistrationConfigProvider $registrationConfig, ServerCapabilities $capabilities)
    {
        $this->registrationConfig = $registrationConfig;
        $this->capabilities = $capabilities;
    }

    /**
     * Discard every cached registration policy and make the next cron run ask at once.
     *
     * @param Observer $observer
     * @return void
     */
    public function execute(Observer $observer): void
    {
        $this->registrationConfig->flush();
        $this->capabilities->askNow();
    }
}
