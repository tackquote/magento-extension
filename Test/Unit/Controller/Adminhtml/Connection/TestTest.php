<?php
/**
 * "Test connection" asks TackQuote at once and the storefront uses the answer at once, although
 * Magento cron asks only once an hour (Model\AskSchedule).
 *
 * @package TackQuote_Quotes
 */

declare(strict_types=1);

namespace TackQuote\Quotes\Test\Unit\Controller\Adminhtml\Connection;

use Magento\Backend\App\Action\Context;
use Magento\Framework\Controller\Result\Json as JsonResult;
use Magento\Framework\Controller\ResultFactory;
use PHPUnit\Framework\TestCase;
use TackQuote\Quotes\Controller\Adminhtml\Connection\Test;
use TackQuote\Quotes\Model\Api\Client;
use TackQuote\Quotes\Model\Config;
use TackQuote\Quotes\Model\RegistrationConfigProvider;
use TackQuote\Quotes\Model\ServerCapabilities;

/**
 * @covers \TackQuote\Quotes\Controller\Adminhtml\Connection\Test
 */
class TestTest extends TestCase
{
    /**
     * @param array $answer What Client::testConnection() answers.
     * @param int $used How often the answer and a fresh policy are stored.
     * @return array The JSON the button gets.
     */
    private function press(array $answer, int $used): array
    {
        $data = [];
        $json = $this->createMock(JsonResult::class);
        $json->method('setData')->willReturnCallback(function ($value) use (&$data, $json) {
            $data = $value;

            return $json;
        });
        $factory = $this->createMock(ResultFactory::class);
        $factory->method('create')->willReturn($json);
        $context = $this->createMock(Context::class);
        $context->method('getResultFactory')->willReturn($factory);
        $config = $this->createMock(Config::class);
        $config->method('isEnabled')->willReturn(true);
        $config->method('getApiKey')->willReturn('key');
        $client = $this->createMock(Client::class);
        $client->expects(self::once())->method('testConnection')->willReturn($answer);
        $capabilities = $this->createMock(ServerCapabilities::class);
        $capabilities->expects(self::exactly($used))->method('remember')->with(['attachments']);
        $policy = $this->createMock(RegistrationConfigProvider::class);
        $policy->expects(self::exactly($used))->method('refresh');

        (new Test($context, $config, $client, $capabilities, $policy))->execute();

        return $data;
    }

    public function testAnAnswerIsUsedAtOnce(): void
    {
        self::assertTrue($this->press(['ok' => true, 'capabilities' => ['attachments']], 1)['success']);
    }

    public function testAFailureChangesNothingTheStoreKnows(): void
    {
        self::assertFalse($this->press(['ok' => false, 'message' => 'no'], 0)['success']);
    }
}
