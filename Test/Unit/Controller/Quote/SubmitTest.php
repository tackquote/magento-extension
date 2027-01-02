<?php
/**
 * Input-validation coverage for the storefront submit controller.
 *
 * Scope note: only the pure input-validation branches are exercised here. The happy path
 * runs through Client -> Curl and the ResultFactory, which is integration territory; what
 * is asserted below is everything the controller decides on its own before any network or
 * catalog access.
 *
 * @package TackQuote_Quotes
 */

declare(strict_types=1);

namespace TackQuote\Quotes\Test\Unit\Controller\Quote;

use Magento\Customer\Model\Session as CustomerSession;
use Magento\Framework\App\Action\Context;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\Json as JsonResult;
use Magento\Framework\Controller\ResultFactory;
use Magento\Framework\Data\Form\FormKey;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use TackQuote\Quotes\Controller\Quote\Submit;
use TackQuote\Quotes\Model\Api\Client;
use TackQuote\Quotes\Model\Config;
use TackQuote\Quotes\Model\IdempotencyGuard;
use TackQuote\Quotes\Model\ProductQuoteResolver;
use TackQuote\Quotes\Model\QuotePayloadBuilder;
use TackQuote\Quotes\Model\QuoteRequestConfig;
use TackQuote\Quotes\Model\RefusalText;
use TackQuote\Quotes\Model\ServerCapabilities;
use TackQuote\Quotes\Model\SubmissionThrottle;

/**
 * @covers \TackQuote\Quotes\Controller\Quote\Submit
 */
class SubmitTest extends TestCase
{
    /**
     * @var Config&MockObject
     */
    private $config;

    /**
     * @var Client&MockObject
     */
    private $client;

    /**
     * @var ProductQuoteResolver&MockObject
     */
    private $productResolver;

    /**
     * @var SubmissionThrottle&MockObject
     */
    private $throttle;

    /**
     * @var IdempotencyGuard&MockObject
     */
    private $idempotency;

    /**
     * @var CustomerSession&MockObject
     */
    private $customerSession;

    /**
     * @var StoreManagerInterface&MockObject
     */
    private $storeManager;

    /**
     * @var FormKey&MockObject
     */
    private $formKey;

    /**
     * @var RequestInterface&MockObject
     */
    private $request;

    /**
     * @var QuoteRequestConfig&MockObject
     */
    private $quoteRequestConfig;

    /**
     * Capabilities the mocked server lists.
     *
     * @var string[]
     */
    private $serverCaps = [];

    /**
     * Whether the target-price and attachment switches are on.
     *
     * @var bool
     */
    private $targetsOn = false;

    /**
     * @var bool
     */
    private $attachmentsOn = false;

    /**
     * @var bool
     */
    private $loggedIn = false;

    /**
     * Warnings in the log.
     *
     * @var string[]
     */
    private $logged = [];

    /**
     * Params the request mock will answer with.
     *
     * @var array<string, mixed>
     */
    private $params = [];

    /**
     * Data handed to the JSON result, and the HTTP code set on it.
     *
     * @var array<string, mixed>|null
     */
    private $responseData;

    /**
     * @var int|null
     */
    private $responseCode;

    protected function setUp(): void
    {
        $this->params = [];
        $this->responseData = null;
        $this->responseCode = null;

        $this->config = $this->getMockBuilder(Config::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['isConfigured'])
            ->getMock();
        $this->config->method('isConfigured')->willReturn(true);

        $this->client = $this->getMockBuilder(Client::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['createQuoteRequest'])
            ->getMock();

        $this->productResolver = $this->getMockBuilder(ProductQuoteResolver::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['resolve'])
            ->getMock();

        $this->throttle = $this->getMockBuilder(SubmissionThrottle::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['isExceeded', 'getRetryAfter'])
            ->getMock();
        $this->throttle->method('isExceeded')->willReturn(false);

        $this->idempotency = $this->getMockBuilder(IdempotencyGuard::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['get', 'remember'])
            ->getMock();
        $this->idempotency->method('get')->willReturn(null);

        $this->customerSession = $this->getMockBuilder(CustomerSession::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['isLoggedIn', 'getCustomer'])
            ->getMock();
        $this->customerSession->method('isLoggedIn')->willReturnCallback(function () {
            return $this->loggedIn;
        });
        $this->serverCaps = [];
        $this->targetsOn = false;
        $this->attachmentsOn = false;
        $this->loggedIn = false;

        $this->quoteRequestConfig = $this->getMockBuilder(QuoteRequestConfig::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['isTargetPriceEnabled', 'isAttachmentsSwitchOn'])
            ->getMock();
        $this->quoteRequestConfig->method('isTargetPriceEnabled')->willReturnCallback(function () {
            return $this->targetsOn;
        });
        $this->quoteRequestConfig->method('isAttachmentsSwitchOn')->willReturnCallback(function () {
            return $this->attachmentsOn;
        });

        $this->storeManager = $this->createMock(StoreManagerInterface::class);

        $this->formKey = $this->getMockBuilder(FormKey::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getFormKey'])
            ->getMock();

        $this->request = $this->createMock(RequestInterface::class);
        $this->request->method('getParam')
            ->willReturnCallback(function ($key, $default = null) {
                return array_key_exists($key, $this->params) ? $this->params[$key] : $default;
            });
    }

    /**
     * @return Submit
     */
    private function controller(): Submit
    {
        $result = $this->createMock(JsonResult::class);
        $result->method('setHttpResponseCode')
            ->willReturnCallback(function ($code) use (&$result) {
                $this->responseCode = (int) $code;

                return $result;
            });
        $result->method('setData')
            ->willReturnCallback(function ($data) use (&$result) {
                $this->responseData = $data;

                return $result;
            });

        $resultFactory = $this->getMockBuilder(ResultFactory::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['create'])
            ->getMock();
        $resultFactory->method('create')->willReturn($result);

        $context = $this->getMockBuilder(Context::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getRequest', 'getResultFactory'])
            ->getMock();
        $context->method('getRequest')->willReturn($this->request);
        $context->method('getResultFactory')->willReturn($resultFactory);

        return new Submit(
            $context,
            $this->config,
            $this->client,
            $this->productResolver,
            $this->throttle,
            $this->idempotency,
            $this->customerSession,
            $this->storeManager,
            $this->logger(),
            $this->formKey,
            $this->quoteRequestConfig,
            $this->capabilities(),
            new QuotePayloadBuilder(),
            new RefusalText()
        );
    }

    /**
     * A log that keeps its warnings in $this->logged.
     *
     * @return LoggerInterface&MockObject
     */
    private function logger(): LoggerInterface
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->method('warning')->willReturnCallback(function ($line): void {
            $this->logged[] = (string) $line;
        });

        return $logger;
    }

    /**
     * Capabilities answered from $this->serverCaps.
     *
     * @return ServerCapabilities&MockObject
     */
    private function capabilities(): ServerCapabilities
    {
        $caps = $this->getMockBuilder(ServerCapabilities::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['supports', 'forget'])
            ->getMock();
        $caps->method('supports')->willReturnCallback(function (string $capability) {
            return in_array($capability, $this->serverCaps, true);
        });

        return $caps;
    }

    /**
     * Call a private method without changing its visibility in the source.
     *
     * @param Submit $subject
     * @param string $method
     * @param array<int, mixed> $args
     * @return mixed
     */
    private function invokePrivate(Submit $subject, string $method, array $args)
    {
        $reflection = new \ReflectionMethod(Submit::class, $method);

        return $reflection->invokeArgs($subject, $args);
    }

    public function testAnInvalidEmailIsRejectedWithAFieldLevelError(): void
    {
        $this->params = [
            'email' => 'not-an-email',
            'firstName' => 'Ada',
            'sku' => 'SKU-1',
            'qty' => 1,
        ];

        $this->client->expects($this->never())->method('createQuoteRequest');

        $this->controller()->execute();

        $this->assertSame(400, $this->responseCode);
        $this->assertFalse($this->responseData['success']);
        $this->assertSame('email', $this->responseData['field']);
        $this->assertSame('A valid email address is required.', $this->responseData['message']);
    }

    public function testAMissingEmailIsRejected(): void
    {
        $this->params = ['firstName' => 'Ada', 'sku' => 'SKU-1', 'qty' => 1];

        $this->controller()->execute();

        $this->assertSame(400, $this->responseCode);
        $this->assertSame('email', $this->responseData['field']);
    }

    public function testAMissingFirstNameIsRejectedWithAFieldLevelError(): void
    {
        $this->params = [
            'email' => 'ada@example.test',
            'firstName' => '   ',
            'sku' => 'SKU-1',
            'qty' => 1,
        ];

        $this->client->expects($this->never())->method('createQuoteRequest');

        $this->controller()->execute();

        $this->assertSame(400, $this->responseCode);
        $this->assertSame('firstName', $this->responseData['field']);
        $this->assertSame('Your first name is required.', $this->responseData['message']);
    }

    public function testAQuantityBelowOneIsRejected(): void
    {
        $this->params = [
            'email' => 'ada@example.test',
            'firstName' => 'Ada',
            'sku' => 'SKU-1',
            'qty' => 0,
        ];

        $this->productResolver->expects($this->never())->method('resolve');
        $this->client->expects($this->never())->method('createQuoteRequest');

        $this->controller()->execute();

        $this->assertSame(400, $this->responseCode);
        $this->assertSame('qty', $this->responseData['field']);
        $this->assertSame('Enter a quantity of at least 1.', $this->responseData['message']);
    }

    public function testANegativeQuantityIsRejected(): void
    {
        $this->params = [
            'email' => 'ada@example.test',
            'firstName' => 'Ada',
            'sku' => 'SKU-1',
            'qty' => -5,
        ];

        $this->controller()->execute();

        $this->assertSame(400, $this->responseCode);
        $this->assertSame('qty', $this->responseData['field']);
    }

    public function testAnAbsurdQuantityIsRejected(): void
    {
        $this->params = [
            'email' => 'ada@example.test',
            'firstName' => 'Ada',
            'sku' => 'SKU-1',
            'qty' => 1000001,
        ];

        $this->controller()->execute();

        $this->assertSame(400, $this->responseCode);
        $this->assertSame('qty', $this->responseData['field']);
    }

    public function testAnUnconfiguredStoreIsRejectedBeforeAnythingElseHappens(): void
    {
        $config = $this->getMockBuilder(Config::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['isConfigured'])
            ->getMock();
        $config->method('isConfigured')->willReturn(false);
        $this->config = $config;

        $this->throttle->expects($this->never())->method('isExceeded');

        $this->controller()->execute();

        $this->assertSame(400, $this->responseCode);
        $this->assertSame('TackQuote is not configured for this store.', $this->responseData['message']);
    }

    /**
     * The endpoint is unauthenticated from the internet's point of view, so the rate limit
     * must be applied before any catalog or API work.
     */
    public function testAThrottledClientIsRejectedWith429BeforeAnyValidation(): void
    {
        $throttle = $this->getMockBuilder(SubmissionThrottle::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['isExceeded', 'getRetryAfter'])
            ->getMock();
        $throttle->method('isExceeded')->willReturn(true);
        $this->throttle = $throttle;

        $this->productResolver->expects($this->never())->method('resolve');
        $this->client->expects($this->never())->method('createQuoteRequest');

        $this->controller()->execute();

        $this->assertSame(429, $this->responseCode);
        $this->assertFalse($this->responseData['success']);
    }

    /**
     * A crafted form must not be able to smuggle arbitrary keys into the company record.
     */
    public function testCollectCompanyDetailsKeepsOnlyTheWhitelistedFields(): void
    {
        $this->params = [
            'company' => [
                'phone' => '+1 555 0100',
                'website' => 'https://acme.test',
                'taxRegistrationNumber' => 'GB123456789',
                'addressLine1' => '1 Test Way',
                'addressLine2' => 'Unit 4',
                'city' => 'Springfield',
                'state' => 'IL',
                'postalCode' => '62704',
                'country' => 'US',
                'contactTitle' => 'Head of Procurement',
                // Everything below must be dropped.
                'id' => 'c-hijacked',
                'tenantId' => 't-hijacked',
                'creditLimit' => '999999',
                'isApproved' => '1',
                'name' => 'Not Acme',
            ],
        ];

        $company = $this->invokePrivate($this->controller(), 'collectCompanyDetails', [$this->request]);

        $this->assertSame(
            [
                'phone',
                'website',
                'taxRegistrationNumber',
                'addressLine1',
                'addressLine2',
                'city',
                'state',
                'postalCode',
                'country',
                'contactTitle',
            ],
            array_keys($company)
        );
        $this->assertArrayNotHasKey('id', $company);
        $this->assertArrayNotHasKey('tenantId', $company);
        $this->assertArrayNotHasKey('creditLimit', $company);
        $this->assertArrayNotHasKey('isApproved', $company);
    }

    public function testCollectCompanyDetailsTrimsValuesAndDropsEmptyOnes(): void
    {
        $this->params = [
            'company' => [
                'phone' => '  +1 555 0100  ',
                'city' => '   ',
                'country' => 'US',
            ],
        ];

        $company = $this->invokePrivate($this->controller(), 'collectCompanyDetails', [$this->request]);

        $this->assertSame(['phone' => '+1 555 0100', 'country' => 'US'], $company);
    }

    public function testCollectCompanyDetailsReturnsEmptyWhenCompanyIsNotAnArray(): void
    {
        $this->params = ['company' => 'Acme Ltd'];

        $this->assertSame(
            [],
            $this->invokePrivate($this->controller(), 'collectCompanyDetails', [$this->request])
        );
    }

    public function testCollectCompanyDetailsReturnsEmptyWhenNothingIsPosted(): void
    {
        $this->assertSame(
            [],
            $this->invokePrivate($this->controller(), 'collectCompanyDetails', [$this->request])
        );
    }

    /**
     * The list lives in localStorage where the shopper can edit it freely, so the payload is
     * bounded before any per-row work. 50 matches MAX_ITEMS on the Tack side, so a list that
     * submits here is never silently truncated there.
     */
    public function testParseItemsBoundsTheListToFiftyRows(): void
    {
        $rows = [];
        for ($i = 0; $i < 500; $i++) {
            $rows[] = ['sku' => 'SKU-' . $i, 'qty' => 1];
        }

        $parsed = $this->invokePrivate($this->controller(), 'parseItems', [json_encode($rows)]);

        $this->assertCount(50, $parsed);
        $this->assertSame('SKU-0', $parsed[0]['sku']);
        $this->assertSame('SKU-49', $parsed[49]['sku']);
    }

    public function testParseItemsIgnoresNonArrayRows(): void
    {
        $raw = json_encode([
            ['sku' => 'SKU-A', 'qty' => 2],
            'garbage',
            42,
            null,
            true,
            ['sku' => 'SKU-B', 'qty' => 3],
        ]);

        $parsed = $this->invokePrivate($this->controller(), 'parseItems', [$raw]);

        $this->assertCount(2, $parsed);
        $this->assertSame('SKU-A', $parsed[0]['sku']);
        $this->assertSame('SKU-B', $parsed[1]['sku'], 'surviving rows must be re-indexed contiguously');
    }

    public function testParseItemsBoundsToFiftyAfterDiscardingNonArrayRows(): void
    {
        $rows = [];
        for ($i = 0; $i < 80; $i++) {
            $rows[] = 'junk-' . $i;
            $rows[] = ['sku' => 'SKU-' . $i, 'qty' => 1];
        }

        $parsed = $this->invokePrivate($this->controller(), 'parseItems', [json_encode($rows)]);

        $this->assertCount(50, $parsed);
        $this->assertSame('SKU-0', $parsed[0]['sku']);
        $this->assertSame('SKU-49', $parsed[49]['sku']);
    }

    /**
     * @dataProvider unusableItemsPayloadProvider
     * @param mixed $raw
     * @return void
     */
    public function testParseItemsReturnsEmptyForAnythingUnusable($raw): void
    {
        $this->assertSame([], $this->invokePrivate($this->controller(), 'parseItems', [$raw]));
    }

    /**
     * @return array<string, array{0: mixed}>
     */
    public static function unusableItemsPayloadProvider(): array
    {
        return [
            'null' => [null],
            'empty string' => [''],
            'whitespace' => ['   '],
            'already an array' => [[['sku' => 'SKU-A']]],
            'invalid json' => ['[{"sku": '],
            'json scalar' => ['"SKU-A"'],
            'json null' => ['null'],
            'integer' => [7],
        ];
    }

    /**
     * A resolved list line, as ProductQuoteResolver answers it.
     *
     * @param string $sku
     * @param int $qty
     * @return array<string, mixed>
     */
    private static function line(string $sku, int $qty): array
    {
        return [
            'sku' => $sku,
            'name' => 'Product ' . $sku,
            'quantity' => $qty,
            'unitPrice' => 10.0,
            'externalProductId' => '7',
            'options' => '',
        ];
    }

    /**
     * A valid list submission of two rows; the first carries a target price.
     *
     * @param string $target
     * @return array<string, mixed>
     */
    private function listParams(string $target = '8.25'): array
    {
        $this->productResolver->method('resolve')->willReturnCallback(function ($sku, $qty) {
            return self::line((string) $sku, (int) $qty);
        });
        $store = $this->getMockBuilder(\Magento\Store\Model\Store::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getId', 'getCurrentCurrencyCode'])
            ->getMock();
        $store->method('getId')->willReturn(1);
        $store->method('getCurrentCurrencyCode')->willReturn('EUR');
        $this->storeManager->method('getStore')->willReturn($store);

        return [
            'email' => 'ada@example.test',
            'firstName' => 'Ada',
            'items' => json_encode([
                ['sku' => 'A-1', 'qty' => 2, 'targetPrice' => $target],
                ['sku' => 'B-2', 'qty' => 1],
            ]),
        ];
    }

    /**
     * The payload handed to the client, captured.
     *
     * @return array<string, mixed>
     */
    private function captureSentPayload(): array
    {
        $sent = [];
        $this->client->method('createQuoteRequest')->willReturnCallback(
            function (array $payload) use (&$sent) {
                $sent = $payload;

                return ['ok' => true, 'id' => 'q-1', 'quoteNumber' => 'TK-2026-000001'];
            }
        );
        $this->controller()->execute();

        return $sent;
    }

    public function testTheOptionsOfEachVariantAreInItsNameAndNotInTheNoteToo(): void
    {
        $words = '';
        $this->params = ['note' => 'Please call first.'];
        $this->productResolver->method('resolve')->willReturnCallback(function ($sku, $qty) use (&$words) {
            return ['options' => $sku === 'B-2' ? $words : 'Size: M, Color: Blue'] + self::line($sku, $qty);
        });
        $this->params += $this->listParams();

        $sent = $this->captureSentPayload();

        $this->assertSame('Please call first.', $sent['note']);
        $this->assertSame('Product A-1 (Size: M, Color: Blue)', $sent['lineItems'][0]['name']);
        $this->assertSame('Product B-2', $sent['lineItems'][1]['name'], 'no options, no brackets');
        $this->assertArrayNotHasKey('options', $sent['lineItems'][0]);

        // The API refuses a name over 500 characters, and the whole request with it.
        $words = str_repeat('é', 600);
        $sent = $this->captureSentPayload();
        $this->assertSame(500, mb_strlen($sent['lineItems'][1]['name']));
    }

    /**
     * @return array<string, array{0: array, 1: int, 2: string}>
     */
    public static function refusals(): array
    {
        $general = 'We could not send your quote request right now. Please try again later or contact the store.';
        $raw = 'lineItems.0.name must be shorter than or equal to 500 characters';

        return [
            'a field of the form' => [
                ['status' => 400, 'message' => 'phone must be a string, ' . $raw, 'fields' => ['phone', $raw]],
                422,
                'Please check these details. They may be missing, too long or not valid: Phone.',
            ],
            'nothing for the shopper' => [
                ['status' => 422, 'message' => $raw, 'fields' => ['lineItems.0.name']], 422, $general,
            ],
            'a key problem' => [['status' => 401, 'message' => 'Invalid API key'], 502, $general],
            'no answer' => [['message' => 'Could not reach the TackQuote API.'], 502, $general],
        ];
    }

    /**
     * @dataProvider refusals
     */
    public function testTheShopperReadsOurWordsAndTheLogHasTheOriginal(array $answer, int $code, string $text): void
    {
        $this->params = $this->listParams('');
        $this->client->method('createQuoteRequest')->willReturn(['ok' => false] + $answer);

        $this->controller()->execute();

        $this->assertSame($code, $this->responseCode);
        $this->assertSame($text, $this->responseData['message']);
        $this->assertSame(['TackQuote quote-request failed: ' . $answer['message']], $this->logged);
    }

    public function testANegativeTargetPriceIsRejectedBeforeAnyQuoteIsCreated(): void
    {
        $this->targetsOn = true;
        $this->params = $this->listParams('-1');
        $this->client->expects($this->never())->method('createQuoteRequest');

        $this->controller()->execute();

        $this->assertSame(400, $this->responseCode);
        $this->assertSame('targetPrice', $this->responseData['field']);
    }

    public function testTargetPricesTravelPerLineWhenTheServerTakesThem(): void
    {
        $this->targetsOn = true;
        $this->serverCaps = [ServerCapabilities::TARGET_PRICE];
        $this->params = $this->listParams('8.25');

        $sent = $this->captureSentPayload();

        $this->assertSame(8.25, $sent['lineItems'][0]['targetPrice']);
        $this->assertArrayNotHasKey('targetPrice', $sent['lineItems'][1]);
        // Never the line price: that is still the server-side resolver's.
        $this->assertSame(10.0, $sent['lineItems'][0]['unitPrice']);
        $this->assertStringNotContainsString('Target prices', (string) $sent['note']);
    }

    public function testTargetPricesGoIntoTheNoteForAnOlderServer(): void
    {
        $this->targetsOn = true;
        $this->params = $this->listParams('8.25');

        $sent = $this->captureSentPayload();

        $this->assertArrayNotHasKey('targetPrice', $sent['lineItems'][0]);
        $this->assertStringContainsString('Target prices:', (string) $sent['note']);
        $this->assertStringContainsString('A-1', (string) $sent['note']);
        $this->assertStringContainsString('8.25', (string) $sent['note']);
    }

    public function testATargetPriceIsIgnoredWhenTheMerchantNeverOfferedIt(): void
    {
        $this->serverCaps = [ServerCapabilities::TARGET_PRICE];
        $this->params = $this->listParams('-5');

        $sent = $this->captureSentPayload();

        $this->assertArrayNotHasKey('targetPrice', $sent['lineItems'][0]);
    }

    public function testAGuestsUploadIdsAndTokenAreForwarded(): void
    {
        $this->attachmentsOn = true;
        $this->serverCaps = [ServerCapabilities::ATTACHMENTS];
        $this->params = $this->listParams('') + [
            'uploadIds' => '3F2B8C1E-9D4A-4B7E-8C21-5A6D7E8F9A0B,3f2b8c1e-9d4a-4b7e-8c21-5a6d7e8f9a0b',
            'uploadToken' => str_repeat('Ab1_-', 8) . 'xyz',
        ];

        $sent = $this->captureSentPayload();

        $this->assertSame(['3f2b8c1e-9d4a-4b7e-8c21-5a6d7e8f9a0b'], $sent['uploadIds']);
        $this->assertSame(str_repeat('Ab1_-', 8) . 'xyz', $sent['uploadToken']);
    }

    public function testFilesAreNeverSilentlyDroppedWhenTheServerCannotTakeThem(): void
    {
        $this->attachmentsOn = true;
        $this->params = $this->listParams('') + [
            'uploadIds' => '3f2b8c1e-9d4a-4b7e-8c21-5a6d7e8f9a0b',
            'uploadToken' => str_repeat('Ab1_-', 8) . 'xyz',
        ];
        $this->client->expects($this->never())->method('createQuoteRequest');

        $this->controller()->execute();

        $this->assertSame(400, $this->responseCode);
        $this->assertFalse($this->responseData['success']);
    }

    public function testAGuestsFilesWithoutTheirTokenAreRefused(): void
    {
        $this->attachmentsOn = true;
        $this->serverCaps = [ServerCapabilities::ATTACHMENTS];
        $this->params = $this->listParams('') + ['uploadIds' => '3f2b8c1e-9d4a-4b7e-8c21-5a6d7e8f9a0b'];
        $this->client->expects($this->never())->method('createQuoteRequest');

        $this->controller()->execute();

        $this->assertSame(400, $this->responseCode);
    }

    public function testAMalformedUploadIdIsRefused(): void
    {
        $this->attachmentsOn = true;
        $this->serverCaps = [ServerCapabilities::ATTACHMENTS];
        $this->params = $this->listParams('') + [
            'uploadIds' => '../../etc/passwd',
            'uploadToken' => str_repeat('Ab1_-', 8) . 'xyz',
        ];
        $this->client->expects($this->never())->method('createQuoteRequest');

        $this->controller()->execute();

        $this->assertSame(400, $this->responseCode);
    }

    public function testValidateForCsrfAcceptsAMatchingFormKey(): void
    {
        $this->params = ['form_key' => 'abc123'];
        $this->formKey->method('getFormKey')->willReturn('abc123');

        $this->assertTrue($this->controller()->validateForCsrf($this->request));
    }

    public function testValidateForCsrfRejectsAMissingOrMismatchedFormKey(): void
    {
        $this->formKey->method('getFormKey')->willReturn('abc123');

        $controller = $this->controller();

        $this->assertFalse($controller->validateForCsrf($this->request));

        $this->params = ['form_key' => 'wrong'];
        $this->assertFalse($controller->validateForCsrf($this->request));
    }
}
