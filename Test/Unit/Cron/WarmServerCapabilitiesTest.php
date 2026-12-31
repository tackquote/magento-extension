<?php
/**
 * The cron job keeps the server's capability list warm for every active, configured store view
 * (attachments, target prices and the `customerIdentity` the wholesale and net-terms requests
 * need), so the storefront rarely has to ask on its own.
 *
 * Mutations (applied, red, restored):
 *   W1  drop the configured check -> testOnlyActiveConfiguredStoresAreWarmed
 *   W2  drop the try/catch -> testOneFailingStoreDoesNotStopTheOthersAndIsLogged
 *
 * @package TackQuote_Quotes
 */

declare(strict_types=1);

namespace TackQuote\Quotes\Test\Unit\Cron;

use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use TackQuote\Quotes\Cron\WarmServerCapabilities;
use TackQuote\Quotes\Model\Config;
use TackQuote\Quotes\Model\ServerCapabilities;

/**
 * @covers \TackQuote\Quotes\Cron\WarmServerCapabilities
 */
class WarmServerCapabilitiesTest extends TestCase
{
    /** @var StoreManagerInterface&MockObject */
    private $storeManager;

    /** @var Config&MockObject */
    private $config;

    /** @var ServerCapabilities&MockObject */
    private $capabilities;

    /** @var LoggerInterface&MockObject */
    private $logger;

    /** @var array<int, string> Store views that share a key. */
    private $keyOf = [];

    protected function setUp(): void
    {
        $this->storeManager = $this->createMock(StoreManagerInterface::class);
        $this->config = $this->createMock(Config::class);
        $this->config->method('getCredentialsHash')
            ->willReturnCallback(fn ($id) => $this->keyOf[$id] ?? 'key ' . $id);
        $this->capabilities = $this->createMock(ServerCapabilities::class);
        $this->logger = $this->createMock(LoggerInterface::class);
    }

    /**
     * @param array<int, bool> $activeById
     */
    private function stores(array $activeById): void
    {
        $stores = [];
        foreach ($activeById as $id => $isActive) {
            $store = $this->createMock(StoreInterface::class);
            $store->method('getId')->willReturn($id);
            $store->method('getIsActive')->willReturn($isActive);
            $stores[] = $store;
        }
        $this->storeManager->method('getStores')->willReturn($stores);
    }

    private function job(): WarmServerCapabilities
    {
        return new WarmServerCapabilities($this->storeManager, $this->config, $this->capabilities, $this->logger);
    }

    public function testOnlyActiveConfiguredStoresAreWarmed(): void
    {
        $this->stores([1 => true, 2 => false, 3 => true]);
        $this->config->method('isConfigured')->willReturnCallback(static function ($storeId) {
            return $storeId !== 3;
        });
        $warmed = [];
        $this->capabilities->method('refreshIfDue')->willReturnCallback(static function ($storeId) use (&$warmed) {
            $warmed[] = $storeId;
        });

        $this->job()->execute();

        self::assertSame([1], $warmed);
    }

    public function testOneFailingStoreDoesNotStopTheOthersAndIsLogged(): void
    {
        $this->stores([1 => true, 2 => true]);
        $this->config->method('isConfigured')->willReturn(true);
        $warmed = [];
        $this->capabilities->method('refreshIfDue')->willReturnCallback(static function ($storeId) use (&$warmed) {
            if ($storeId === 1) {
                throw new \RuntimeException('store config unreadable');
            }
            $warmed[] = $storeId;
        });
        $this->logger->expects(self::once())->method('warning')
            ->with(self::stringContains('store 1'));

        $this->job()->execute();

        self::assertSame([2], $warmed);
    }

    public function testStoreViewsWithOneKeyAreAskedOnce(): void
    {
        $this->stores([1 => true, 2 => true, 3 => true]);
        $this->config->method('isConfigured')->willReturn(true);
        $this->keyOf = [1 => 'shared', 3 => 'shared'];
        $seen = [];
        $this->capabilities->method('refreshIfDue')->willReturnCallback(static function ($storeId) use (&$seen) {
            $seen[] = $storeId;
        });

        $this->job()->execute();

        self::assertSame([1, 2], $seen);
    }
}
