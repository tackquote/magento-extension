<?php
/**
 * Switching "Enable TackQuote" off must still tell TackQuote `deactivated` (lane n10 G2).
 *
 * ServerCapabilities answers [] while the module is off (Config::isConfigured() needs
 * isEnabled()), so a gate through it alone never sent `deactivated`. The observer reads the
 * ping directly while the module is off.
 *
 * Mutation: make LifecycleOnEnabledChange::serverTakesLifecycle() always use
 * ServerCapabilities::supports(); testSwitchingOffSendsDeactivated goes red.
 *
 * @package TackQuote_Quotes
 */

declare(strict_types=1);

namespace TackQuote\Quotes\Test\Unit\Observer;

use Magento\Framework\Event\Observer;
use Magento\Framework\FlagManager;
use PHPUnit\Framework\TestCase;
use TackQuote\Quotes\Model\Api\Client;
use TackQuote\Quotes\Model\Config;
use TackQuote\Quotes\Model\ServerCapabilities;
use TackQuote\Quotes\Observer\LifecycleOnEnabledChange;

class LifecycleOnEnabledChangeTest extends TestCase
{
    public function testSwitchingOffSendsDeactivated(): void
    {
        $config = $this->createMock(Config::class);
        $config->method('isEnabled')->willReturn(false);
        $config->method('getApiKey')->willReturn('tq_live_key');

        // What the real ServerCapabilities answers for a switched-off store.
        $capabilities = $this->createMock(ServerCapabilities::class);
        $capabilities->method('supports')->willReturn(false);

        $client = $this->createMock(Client::class);
        $client->method('getCapabilities')->willReturn(['ok' => true, 'capabilities' => ['lifecycle']]);
        $client->expects(self::once())->method('notifyLifecycle')->with('deactivated')->willReturn(true);

        $flags = $this->createMock(FlagManager::class);
        $flags->method('getFlagData')->willReturn('activated');
        $flags->expects(self::once())->method('saveFlag')->with(LifecycleOnEnabledChange::FLAG_CODE, 'deactivated');

        (new LifecycleOnEnabledChange($config, $client, $capabilities, $flags))->execute(new Observer());
    }

    public function testAnOlderServerWithoutTheCapabilityGetsNothing(): void
    {
        $config = $this->createMock(Config::class);
        $config->method('isEnabled')->willReturn(false);
        $config->method('getApiKey')->willReturn('tq_live_key');

        $capabilities = $this->createMock(ServerCapabilities::class);

        $client = $this->createMock(Client::class);
        $client->method('getCapabilities')->willReturn(['ok' => true, 'capabilities' => []]);
        $client->expects(self::never())->method('notifyLifecycle');

        $flags = $this->createMock(FlagManager::class);
        $flags->method('getFlagData')->willReturn('activated');
        $flags->expects(self::never())->method('saveFlag');

        (new LifecycleOnEnabledChange($config, $client, $capabilities, $flags))->execute(new Observer());
    }

    public function testSwitchingOnUsesTheCachedCapabilities(): void
    {
        $config = $this->createMock(Config::class);
        $config->method('isEnabled')->willReturn(true);
        $config->method('getApiKey')->willReturn('tq_live_key');

        $capabilities = $this->createMock(ServerCapabilities::class);
        $capabilities->expects(self::once())->method('supports')
            ->with(LifecycleOnEnabledChange::CAPABILITY, null, true)->willReturn(true);

        $client = $this->createMock(Client::class);
        $client->expects(self::never())->method('getCapabilities');
        $client->expects(self::once())->method('notifyLifecycle')->with('activated')->willReturn(true);

        $flags = $this->createMock(FlagManager::class);
        $flags->method('getFlagData')->willReturn('deactivated');

        (new LifecycleOnEnabledChange($config, $client, $capabilities, $flags))->execute(new Observer());
    }
}
