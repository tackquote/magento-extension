<?php
/**
 * Lane n10 (GAPS 2026-12-24): the revoked-key flag (G5), the lifecycle notice (G2) and the
 * shopper error line (G4, Controller\Quote\Submit; the status it reads is pinned here).
 *
 * Mutations, each turns a test here red:
 *   M1 Client::request(): stop marking the key on 401 api_key_invalid.
 *   M2 Client::request(): mark the key on any 401.
 *   M3 Client::testConnection(): stop clearing the flag on success.
 *   M4 Client::notifyLifecycle(): send with the write budget (20 s) instead of 3 s.
 *   M5 Config::isButtonEnabled(): drop the isKeyRevoked() check.
 *
 * @package TackQuote_Quotes
 */

declare(strict_types=1);

namespace TackQuote\Quotes\Test\Unit\Model\Api;

use Magento\Framework\App\CacheInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\HTTP\Client\Curl;
use Magento\Framework\Serialize\Serializer\Json;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use TackQuote\Quotes\Model\Api\Client;
use TackQuote\Quotes\Model\Api\PluginHeaders;
use TackQuote\Quotes\Model\Config;
use TackQuote\Quotes\Model\QuoteCheckout\LandingUrl;

class LifecycleAndRevokedKeyTest extends TestCase
{
    /** @var Config&MockObject */
    private $config;

    /** @var Curl&MockObject */
    private $curl;

    /** @var int[] */
    private $timeouts = [];

    /** @var array<int, array{0: string, 1: string}> */
    private $posts = [];

    protected function setUp(): void
    {
        $this->config = $this->createMock(Config::class);
        $this->config->method('getApiKey')->willReturn('tq_live_key');
        $this->config->method('getApiBaseUrl')->willReturn('https://api.tackquote.test/v1');
        $this->curl = $this->createMock(Curl::class);
        $this->timeouts = [];
        $this->posts = [];
        $this->curl->method('setTimeout')->willReturnCallback(function ($s): void {
            $this->timeouts[] = (int) $s;
        });
        $this->curl->method('post')->willReturnCallback(function ($url, $body): void {
            $this->posts[] = [(string) $url, (string) $body];
        });
    }

    private function client(): Client
    {
        return new Client(
            $this->config,
            $this->curl,
            new Json(),
            $this->createMock(LoggerInterface::class),
            $this->createConfiguredMock(LandingUrl::class, ['headerValue' => 'off']),
            $this->createConfiguredMock(PluginHeaders::class, ['get' => []])
        );
    }

    private function respondWith(int $status, string $body): void
    {
        $this->curl->method('getStatus')->willReturn($status);
        $this->curl->method('getBody')->willReturn($body);
    }

    public function testA401ApiKeyInvalidMarksTheKeyRevoked(): void
    {
        $this->respondWith(401, '{"statusCode":401,"code":"api_key_invalid","message":"Invalid API key"}');
        $this->config->expects(self::once())->method('markKeyRevoked')->with('tq_live_key');
        $result = $this->client()->createQuoteRequest(['buyerEmail' => 'b@example.com']);
        self::assertSame(401, $result['status']);
    }

    public function testAnother401DoesNotMarkIt(): void
    {
        $this->respondWith(401, '{"statusCode":401,"message":"Missing API key"}');
        $this->config->expects(self::never())->method('markKeyRevoked');
        $this->client()->createQuoteRequest(['buyerEmail' => 'b@example.com']);
    }

    public function testASuccessfulTestConnectionClearsTheFlag(): void
    {
        $this->respondWith(200, '{"ok":true,"tenantId":"t"}');
        $this->config->expects(self::once())->method('clearKeyRevoked')->with('tq_live_key');
        self::assertTrue($this->client()->testConnection()['ok']);
    }

    public function testTheLifecycleNoticeIsAShortPostWithTheEvent(): void
    {
        $this->respondWith(201, '{"ok":true}');
        self::assertTrue($this->client()->notifyLifecycle('deactivated'));
        self::assertSame([3], $this->timeouts);
        self::assertCount(1, $this->posts);
        self::assertStringEndsWith('/integrations/magento/plugin-lifecycle', $this->posts[0][0]);
        self::assertSame('{"event":"deactivated"}', $this->posts[0][1]);
    }

    public function testAnUnknownEventIsNotSent(): void
    {
        self::assertFalse($this->client()->notifyLifecycle('exploded'));
        self::assertSame([], $this->posts);
    }

    public function testARevokedKeyHidesTheButtonAndANewKeyStartsClean(): void
    {
        $key = 'tq_live_key';
        $scope = $this->createMock(ScopeConfigInterface::class);
        $scope->method('getValue')->willReturnCallback(function ($path) use (&$key) {
            return str_ends_with((string) $path, 'api_key') ? $key : '1';
        });
        $scope->method('isSetFlag')->willReturn(true);
        $encryptor = $this->createMock(EncryptorInterface::class);
        $encryptor->method('decrypt')->willReturnArgument(0);
        $store = [];
        $cache = $this->createMock(CacheInterface::class);
        $cache->method('load')->willReturnCallback(static function ($id) use (&$store) {
            return $store[$id] ?? false;
        });
        $cache->method('save')->willReturnCallback(static function ($data, $id) use (&$store) {
            $store[$id] = $data;

            return true;
        });
        $config = new Config($scope, $encryptor, $cache);

        self::assertTrue($config->isButtonEnabled());
        $config->markKeyRevoked('tq_live_key');
        self::assertFalse($config->isButtonEnabled());
        $key = 'tq_new_key';
        self::assertTrue($config->isButtonEnabled());
    }
}
