<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Unit\Webhook;

use Monolog\Level;
use Monolog\LogRecord;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Shopware\Core\Framework\Adapter\Storage\AbstractKeyValueStorage;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Struct\ArrayStruct;
use Shopware\Core\Framework\Util\Hasher;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SystemConfig\SystemConfigCollection;
use Shopware\Core\System\SystemConfig\SystemConfigDefinition;
use Shopware\Core\System\SystemConfig\SystemConfigEntity;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;
use Shopware\Core\Test\TestDefaults;
use Swag\PayPal\Diagnostics\Webhook\Recording\LastWebhook;
use Swag\PayPal\Diagnostics\Webhook\Recording\WebhookOutcome;
use Swag\PayPal\Diagnostics\Webhook\Recording\WebhookStorage;
use Swag\PayPal\Diagnostics\Webhook\TestWebhook;
use Swag\PayPal\RestApi\Exception\PayPalApiException;
use Swag\PayPal\Setting\Settings;
use Swag\PayPal\Test\Integration\Webhook\_fixtures\WebhookDataFixture;
use Swag\PayPal\Test\Integration\Webhook\_fixtures\WebhookSignatureFixture;
use Swag\PayPal\Test\Unit\Mock\KeyValueStorageMock;
use Swag\PayPal\Test\Unit\Mock\Setting\Service\SystemConfigServiceMock;
use Swag\PayPal\Test\Unit\Mock\Webhook\WebhookControllerSubclass;
use Swag\PayPal\Test\Unit\Mock\Webhook\WebhookServiceMock;
use Swag\PayPal\Test\Unit\Util\Log\PayPalLogTrait;
use Swag\PayPal\Util\Log\Log;
use Swag\PayPal\Util\Log\LogCode;
use Swag\PayPal\Webhook\Exception\WebhookException;
use Swag\PayPal\Webhook\Exception\WebhookOrderTransactionNotFoundException;
use Swag\PayPal\Webhook\Exception\WebhookRejectedException;
use Swag\PayPal\Webhook\Handler\AbstractWebhookHandler;
use Swag\PayPal\Webhook\Registration\WebhookSystemConfigHelper;
use Swag\PayPal\Webhook\Registration\WebhookUrlBuilder;
use Swag\PayPal\Webhook\Validation\CertificateRetriever;
use Swag\PayPal\Webhook\Validation\WebhookSignatureValidator;
use Swag\PayPal\Webhook\WebhookController;
use Swag\PayPal\Webhook\WebhookService;
use Swag\PayPal\Webhook\WebhookServiceInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Routing\Loader\ClosureLoader;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;
use Symfony\Component\Routing\Router;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(WebhookController::class)]
class WebhookControllerTest extends TestCase
{
    use PayPalLogTrait;

    public const THROW_PAYPAL_API_EXCEPTION = 'executeWebhookThrowsPayPalApiException';
    public const THROW_WEBHOOK_EXCEPTION = 'executeWebhookThrowsWebhookException';
    public const THROW_GENERAL_EXCEPTION = 'executeWebhookThrowsGeneralException';
    public const THROW_NOT_FOUND_EXCEPTION = 'executeWebhookThrowsNotFoundException';
    public const THROW_TRANSACTION_UNKNOWN_EXCEPTION = 'executeWebhookThrowsTransactionUnknownException';
    public const EMPTY_TOKEN = 'emptyExecuteToken';

    private WebhookController $controller;

    private SystemConfigServiceMock $systemConfigService;

    private AbstractKeyValueStorage $keyValueStorage;

    private WebhookStorage $webhookStorage;

    private string $tokenKey = Settings::WEBHOOK_EXECUTE_TOKEN;

    private ?string $tokenSalesChannelId = null;

    protected function setUp(): void
    {
        $this->systemConfigService = SystemConfigServiceMock::createWithoutCredentials();
        $this->systemConfigService->set(Settings::WEBHOOK_ID, WebhookServiceTest::ALREADY_EXISTING_WEBHOOK_ID);

        $this->keyValueStorage = new KeyValueStorageMock();
        $this->webhookStorage = new WebhookStorage($this->keyValueStorage, new MockClock('2026-11-12 10:00:00', 'UTC'), new NullLogger());

        $this->controller = $this->createController(WebhookSignatureFixture::createCertificateRetriever());
    }

    public function testStatusWebhookReturnsValidWithoutUrlSourcesByDefault(): void
    {
        $jsonResponse = $this->controller->statusWebhook(TestDefaults::SALES_CHANNEL);
        $content = $jsonResponse->getContent();
        static::assertNotFalse($content);

        $result = \json_decode($content, true);

        static::assertSame([
            'result' => WebhookService::STATUS_WEBHOOK_VALID,
            'urlSources' => [],
        ], $result);
    }

    /**
     * @param list<array{source: string, host: string}> $expected
     */
    #[DataProvider('provideUrlSourcesOfTheStatus')]
    public function testStatusWebhookListsTheSourcesToChooseFrom(string $appUrl, array $expected): void
    {
        $controller = $this->createControllerWithAppUrl($appUrl);

        $result = \json_decode((string) $controller->statusWebhook(TestDefaults::SALES_CHANNEL)->getContent(), true);

        static::assertSame($expected, $result['urlSources']);
    }

    /**
     * @return iterable<string, array{string, list<array{source: string, host: string}>}>
     */
    public static function provideUrlSourcesOfTheStatus(): iterable
    {
        yield 'without an APP_URL' => ['', [['source' => 'administration', 'host' => 'shop.example']]];
        yield 'with another APP_URL' => ['https://app.example', [
            ['source' => 'administration', 'host' => 'shop.example'],
            ['source' => 'app_url', 'host' => 'app.example'],
        ]];
        yield 'with the APP_URL of the Administration' => ['https://shop.example', [
            ['source' => 'administration', 'host' => 'shop.example'],
            ['source' => 'app_url', 'host' => 'shop.example'],
        ]];
    }

    public function testStatusWebhookTakesTheStatusFromTheService(): void
    {
        $webhookService = static::createStub(WebhookServiceInterface::class);
        $webhookService->method('getStatus')->willReturn('managed');

        $result = \json_decode((string) $this->createControllerWithAppUrl('', $webhookService)->statusWebhook(TestDefaults::SALES_CHANNEL)->getContent(), true);

        static::assertSame('managed', $result['result']);
    }

    public function testStatusWebhookNeverExposesTheExecuteToken(): void
    {
        $controller = $this->createControllerWithAppUrl('https://app.example');

        static::assertStringNotContainsString('sw-token', (string) $controller->statusWebhook(TestDefaults::SALES_CHANNEL)->getContent());
    }

    public function testRegisterWebhookReturnsTheCreatedResult(): void
    {
        $jsonResponse = $this->controller->registerWebhook(TestDefaults::SALES_CHANNEL);
        $content = $jsonResponse->getContent();
        static::assertNotFalse($content);

        $result = \json_decode($content, true);

        static::assertSame(['result' => WebhookService::WEBHOOK_CREATED], $result);
    }

    public function testDeregisterWebhookDoesNothingWithoutARegisteredWebhookId(): void
    {
        $jsonResponse = $this->controller->deregisterWebhook(TestDefaults::SALES_CHANNEL);
        $content = $jsonResponse->getContent();
        static::assertNotFalse($content);

        $result = \json_decode($content, true);

        // no action because no Webhook ID is defined by default
        static::assertSame(['result' => WebhookService::NO_WEBHOOK_ACTION_REQUIRED], $result);
    }

    public function testRegisterWebhookIncludesTheSandboxWebhook(): void
    {
        $webhookSystemConfigHelper = $this->createMock(WebhookSystemConfigHelper::class);
        $webhookSystemConfigHelper->expects($this->once())->method('checkSandboxWebhook')->with(TestDefaults::SALES_CHANNEL);

        $this->createController(WebhookSignatureFixture::createCertificateRetriever(), $webhookSystemConfigHelper)->registerWebhook(TestDefaults::SALES_CHANNEL);
    }

    public function testDeregisterWebhookIncludesTheSandboxWebhook(): void
    {
        $webhookSystemConfigHelper = $this->createMock(WebhookSystemConfigHelper::class);
        $webhookSystemConfigHelper->expects($this->once())->method('deregisterSandboxWebhook')->with(TestDefaults::SALES_CHANNEL);

        $this->createController(WebhookSignatureFixture::createCertificateRetriever(), $webhookSystemConfigHelper)->deregisterWebhook(TestDefaults::SALES_CHANNEL);
    }

    public function testExecuteWebhookRespondsOkAndLogsTheProcessedEventWithoutItsPayload(): void
    {
        $context = Context::createDefaultContext();
        $request = $this->createRequestWithWebhookData();

        $response = $this->controller->executeWebhook($request, $context);
        static::assertSame(Response::HTTP_OK, $response->getStatusCode());
        $this->assertRecorded(WebhookOutcome::Handled);

        $record = $this->assertPayPalLogged(
            LogCode::WEBHOOK_EVENT_PROCESSED,
            Level::Info,
            message: 'Processed PayPal webhook event {webhookEventType}',
        );
        static::assertArrayNotHasKey(Log::PAYLOAD, $record->context);
        static::assertArrayNotHasKey('webhook', $record->context);
    }

    public function testSubclassesCanDecideTheOutcomeThemselves(): void
    {
        $context = Context::createDefaultContext();
        $context->addExtension(self::THROW_TRANSACTION_UNKNOWN_EXCEPTION, new ArrayStruct());
        $systemConfig = SystemConfigServiceMock::createWithoutCredentials();
        $controller = new WebhookControllerSubclass(
            $this->createPayPalLogger(),
            new WebhookServiceMock($systemConfig),
            new StaticEntityRepository([], new SystemConfigDefinition()),
            $this->systemConfigService,
            static::createStub(WebhookSignatureValidator::class),
            $this->webhookStorage,
            new WebhookUrlBuilder(static::createStub(Router::class), new RequestStack(), $systemConfig, ''),
            static::createStub(WebhookSystemConfigHelper::class),
        );

        try {
            $controller->executeWebhook($this->createRequestWithWebhookData(), $context);
            static::fail('Expected an exception');
        } catch (BadRequestHttpException $e) {
            static::assertSame('An error occurred during execution of webhook', $e->getMessage());
            static::assertSame(WebhookOutcome::UnknownTransaction, $e instanceof WebhookRejectedException ? $e->outcome : null);
            static::assertInstanceOf(WebhookOrderTransactionNotFoundException::class, $e->getPrevious());
        }
    }

    public function testExecuteWebhookThrowsPayPalApiException(): void
    {
        $context = Context::createDefaultContext();
        $context->addExtension(self::THROW_PAYPAL_API_EXCEPTION, new ArrayStruct());
        $request = $this->createRequestWithWebhookData();

        $response = $this->controller->executeWebhook($request, $context);

        static::assertSame('An error occurred during execution of webhook', $response->getContent());
        static::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());

        $this->assertRecorded(WebhookOutcome::Failed);
        $record = $this->assertPayPalLogged(LogCode::WEBHOOK_EVENT_FAILED, Level::Error);
        static::assertSame(PayPalApiException::class, $record->context[Log::EXCEPTION]['class'] ?? null);
    }

    public function testExecuteWebhookThrowsWebhookException(): void
    {
        $context = Context::createDefaultContext();
        $context->addExtension(self::THROW_WEBHOOK_EXCEPTION, new ArrayStruct());
        $request = $this->createRequestWithWebhookData();

        $response = $this->controller->executeWebhook($request, $context);

        static::assertSame('An error occurred during execution of webhook', $response->getContent());
        static::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());

        $this->assertRecorded(WebhookOutcome::Failed);
        $record = $this->assertPayPalLogged(LogCode::WEBHOOK_EVENT_INVALID, Level::Error);
        static::assertSame(WebhookException::class, $record->context[Log::EXCEPTION]['class'] ?? null);
    }

    public function testExecuteWebhookThrowsGeneralException(): void
    {
        $context = Context::createDefaultContext();
        $context->addExtension(self::THROW_GENERAL_EXCEPTION, new ArrayStruct());
        $request = $this->createRequestWithWebhookData();

        $response = $this->controller->executeWebhook($request, $context);

        static::assertSame('An error occurred during execution of webhook', $response->getContent());
        static::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());

        $this->assertRecorded(WebhookOutcome::Failed);
        $record = $this->assertPayPalLogged(LogCode::WEBHOOK_EVENT_FAILED, Level::Error);
        static::assertSame(\RuntimeException::class, $record->context[Log::EXCEPTION]['class'] ?? null);
    }

    public function testExecuteWebhookEmptyToken(): void
    {
        $context = Context::createDefaultContext();
        $context->addExtension(self::EMPTY_TOKEN, new ArrayStruct());
        $request = $this->createRequestWithWebhookData();

        $response = $this->controller->executeWebhook($request, $context);

        static::assertSame('Shopware token is invalid', $response->getContent());
        static::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        $this->assertPayPalLogged(LogCode::WEBHOOK_TOKEN_INVALID, Level::Warning, [Log::WEBHOOK_EVENT_ID => WebhookDataFixture::get()['id']]);
    }

    public function testExecuteWebhookEmptyTokenSent(): void
    {
        $context = Context::createDefaultContext();
        $request = new Request();

        $response = $this->controller->executeWebhook($request, $context);

        static::assertSame('Shopware token is invalid', $response->getContent());
        static::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        static::assertSame([], $this->getPayPalLogRecords());
    }

    public function testExecuteWebhookInvalidToken(): void
    {
        $context = Context::createDefaultContext();
        $request = new Request(
            [WebhookService::PAYPAL_WEBHOOK_TOKEN_NAME => 'invalid-token']
        );

        $response = $this->controller->executeWebhook($request, $context);

        static::assertSame('Shopware token is invalid', $response->getContent());
        static::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        static::assertSame([], $this->getPayPalLogRecords());
        static::assertNull($this->webhookStorage->getLast('invalidtoken'));
        static::assertFalse($this->keyValueStorage->has(WebhookStorage::KEY_PREFIX . Hasher::hash('invalidtoken')));
    }

    public function testExecuteWebhookInvalidTokenWithId(): void
    {
        $context = Context::createDefaultContext();
        $request = $this->createRequestWithWebhookData();
        $request->query->set(WebhookService::PAYPAL_WEBHOOK_TOKEN_NAME, 'invalid-token');

        $response = $this->controller->executeWebhook($request, $context);

        static::assertSame('Shopware token is invalid', $response->getContent());
        static::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        $record = $this->assertPayPalLogged(LogCode::WEBHOOK_TOKEN_INVALID, Level::Warning, [Log::WEBHOOK_EVENT_ID => WebhookDataFixture::get()['id']]);
        static::assertStringNotContainsString('invalid-token', \json_encode($record->context, \JSON_THROW_ON_ERROR));
    }

    public function testExecuteWebhookNoData(): void
    {
        $context = Context::createDefaultContext();
        $request = new Request(
            [WebhookService::PAYPAL_WEBHOOK_TOKEN_NAME => WebhookServiceTest::ALREADY_EXISTING_WEBHOOK_EXECUTE_TOKEN]
        );
        $request->headers->add(WebhookSignatureFixture::createHeaders('', WebhookServiceTest::ALREADY_EXISTING_WEBHOOK_ID));

        $this->expectException(BadRequestHttpException::class);
        $this->expectExceptionMessageMatches('/\A' . \preg_quote('No webhook data sent', '/') . '\z/');
        $this->controller->executeWebhook($request, $context);
    }

    public function testExecuteWebhookHandlerNotFound(): void
    {
        $context = Context::createDefaultContext();
        $context->addExtension(self::THROW_NOT_FOUND_EXCEPTION, new ArrayStruct());
        $request = $this->createRequestWithWebhookData();

        $response = $this->controller->executeWebhook($request, $context);
        static::assertSame(Response::HTTP_OK, $response->getStatusCode());
        $this->assertRecorded(WebhookOutcome::Handled);

        $ignored = \array_filter(
            $this->getPayPalLogRecords(),
            static fn (LogRecord $record) => $record->message === 'Ignored PayPal webhook event {webhookEventType}: the plugin doesn\'t handle this event type',
        );
        static::assertCount(1, $ignored);
        static::assertSame(Level::Debug, \reset($ignored)->level);
        static::assertSame([], \array_filter($this->getPayPalLogRecords(), static fn (LogRecord $record) => $record->level === Level::Info));
    }

    public function testExecuteWebhookTransactionUnknown(): void
    {
        $context = Context::createDefaultContext();
        $context->addExtension(self::THROW_TRANSACTION_UNKNOWN_EXCEPTION, new ArrayStruct());
        $request = $this->createRequestWithWebhookData();

        $response = $this->controller->executeWebhook($request, $context);

        static::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        $this->assertRecorded(WebhookOutcome::UnknownTransaction);
        $record = $this->assertPayPalLogged(LogCode::WEBHOOK_TRANSACTION_UNKNOWN, Level::Warning);
        static::assertSame(WebhookOrderTransactionNotFoundException::class, $record->context[Log::EXCEPTION]['class'] ?? null);
    }

    public function testExecuteWebhookLogsTheRawPayload(): void
    {
        $request = $this->createRequestWithWebhookData();

        $this->controller->executeWebhook($request, Context::createDefaultContext());

        $records = \array_values(\array_filter(
            $this->getPayPalLogRecords(),
            static fn (LogRecord $record) => $record->message === 'Received a PayPal webhook event',
        ));
        static::assertCount(1, $records);
        static::assertSame(Level::Debug, $records[0]->level);
        static::assertSame(WebhookDataFixture::get(), $records[0]->context[Log::PAYLOAD]);
        static::assertArrayNotHasKey(Log::CODE, $records[0]->context);
    }

    public function testExecuteWebhookRecordsAnEmptyIdForAPayloadWithoutId(): void
    {
        $data = WebhookDataFixture::get();
        unset($data['id']);

        $this->controller->executeWebhook($this->createRequestWithWebhookData($data), Context::createDefaultContext());

        $lastWebhook = $this->webhookStorage->getLast(WebhookServiceTest::ALREADY_EXISTING_WEBHOOK_EXECUTE_TOKEN);
        static::assertSame('', $lastWebhook?->eventId);
    }

    public function testExecuteWebhookRecordsTheArrivalOfTheTestDespiteItsSignature(): void
    {
        $context = Context::createDefaultContext();
        $context->addExtension(self::THROW_GENERAL_EXCEPTION, new ArrayStruct());
        $this->webhookStorage->expectTest(WebhookServiceTest::ALREADY_EXISTING_WEBHOOK_EXECUTE_TOKEN, new TestWebhook('WH-MOCK', new \DateTimeImmutable('2026-11-12 10:00:00 UTC')));

        $response = $this->controller->executeWebhook($this->createSimulatedRequest('WH-MOCK'), $context);

        static::assertSame(Response::HTTP_OK, $response->getStatusCode());
        static::assertTrue($this->webhookStorage->hasTestArrived(WebhookServiceTest::ALREADY_EXISTING_WEBHOOK_EXECUTE_TOKEN));
        static::assertNull($this->webhookStorage->getLast(WebhookServiceTest::ALREADY_EXISTING_WEBHOOK_EXECUTE_TOKEN));
        static::assertSame([], $this->getPayPalLogRecords());
    }

    public function testExecuteWebhookRejectsSimulatedEventsOtherThanTheTest(): void
    {
        $this->webhookStorage->expectTest(WebhookServiceTest::ALREADY_EXISTING_WEBHOOK_EXECUTE_TOKEN, new TestWebhook('WH-MOCK', new \DateTimeImmutable('2026-11-12 10:00:00 UTC')));

        $this->assertSignatureRejected($this->createSimulatedRequest('WH-OTHER'), Level::Warning, 'The webhook signature does not match');
        static::assertFalse($this->webhookStorage->hasTestArrived(WebhookServiceTest::ALREADY_EXISTING_WEBHOOK_EXECUTE_TOKEN));
        static::assertNull($this->webhookStorage->getLast(WebhookServiceTest::ALREADY_EXISTING_WEBHOOK_EXECUTE_TOKEN));
    }

    public function testExecuteWebhookWithoutSignature(): void
    {
        $request = $this->createRequestWithWebhookData();
        foreach (\array_keys(WebhookSignatureFixture::createHeaders('', '')) as $header) {
            $request->headers->remove($header);
        }

        $this->assertSignatureRejected($request, Level::Warning, 'The webhook header "paypal-transmission-id" is missing.');
    }

    public function testExecuteWebhookWithSignatureOfOtherWebhook(): void
    {
        $request = $this->createRequestWithWebhookData();
        $request->headers->add(WebhookSignatureFixture::createHeaders($request->getContent(), 'otherWebhookId'));

        $this->assertSignatureRejected($request, Level::Warning, 'The webhook signature does not match');
    }

    public function testExecuteWebhookWithModifiedData(): void
    {
        $data = WebhookDataFixture::get();
        $data['event_type'] = 'PAYMENT.CAPTURE.REFUNDED';

        $request = $this->createRequestWithWebhookData($data);
        $request->headers->add(WebhookSignatureFixture::createHeaders(
            (string) \json_encode(WebhookDataFixture::get()),
            WebhookServiceTest::ALREADY_EXISTING_WEBHOOK_ID,
        ));

        $this->assertSignatureRejected($request, Level::Warning, 'The webhook signature does not match');
    }

    public function testExecuteWebhookWithoutRegisteredWebhookId(): void
    {
        $this->systemConfigService->set(Settings::WEBHOOK_ID, '');

        $this->assertSignatureRejected($this->createRequestWithWebhookData(), Level::Warning, 'No PayPal webhook ID is registered');
    }

    public function testExecuteWebhookWithSignatureOfSalesChannelWebhook(): void
    {
        // the token in the repository mock is configured for all sales channels
        $this->systemConfigService->set(Settings::WEBHOOK_ID, 'salesChannelWebhookId', TestDefaults::SALES_CHANNEL);

        $request = $this->createRequestWithWebhookData();
        $request->headers->add(WebhookSignatureFixture::createHeaders($request->getContent(), 'salesChannelWebhookId'));

        $this->assertSignatureRejected($request, Level::Warning, 'The webhook signature does not match');
    }

    /**
     * @param list<string> $expectedStates
     */
    #[DataProvider('provideWebhooks')]
    public function testExecuteWebhookTellsTheHandlersWhichWebhookGotTheEvent(string $tokenKey, string $webhookId, bool $sandbox, array $expectedStates): void
    {
        $context = Context::createDefaultContext();

        $response = $this->controller->executeWebhook($this->createSalesChannelRequest($tokenKey, $webhookId, $sandbox), $context);

        static::assertSame(Response::HTTP_OK, $response->getStatusCode());
        static::assertSame($expectedStates, $context->getStates());
    }

    /**
     * @return iterable<string, array{string, string, bool, list<string>}>
     */
    public static function provideWebhooks(): iterable
    {
        yield 'sandbox webhook of a live sales channel' => [Settings::WEBHOOK_EXECUTE_TOKEN_SANDBOX, 'sandboxWebhookId', false, [AbstractWebhookHandler::SANDBOX_WEBHOOK]];
        yield 'webhook of a sandbox sales channel' => [Settings::WEBHOOK_EXECUTE_TOKEN, 'webhookId', true, []];
        yield 'webhook of a live sales channel' => [Settings::WEBHOOK_EXECUTE_TOKEN, 'webhookId', false, [AbstractWebhookHandler::LIVE_WEBHOOK]];
    }

    #[DataProvider('provideSignaturesOfTheOtherWebhook')]
    public function testExecuteWebhookWithSignatureOfTheSalesChannelsOtherWebhook(string $tokenKey, string $webhookId): void
    {
        $this->assertSignatureRejected($this->createSalesChannelRequest($tokenKey, $webhookId), Level::Warning, 'The webhook signature does not match');
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideSignaturesOfTheOtherWebhook(): iterable
    {
        yield 'sandbox webhook' => [Settings::WEBHOOK_EXECUTE_TOKEN_SANDBOX, 'webhookId'];
        yield 'live webhook' => [Settings::WEBHOOK_EXECUTE_TOKEN, 'sandboxWebhookId'];
    }

    public function testExecuteWebhookIgnoresTheSandboxEventsOfOtherShops(): void
    {
        $context = Context::createDefaultContext();
        $context->addExtension(self::THROW_TRANSACTION_UNKNOWN_EXCEPTION, new ArrayStruct());

        $response = $this->controller->executeWebhook($this->createSalesChannelRequest(Settings::WEBHOOK_EXECUTE_TOKEN_SANDBOX, 'sandboxWebhookId'), $context);

        // PayPal sends rejected events again for days
        static::assertSame(Response::HTTP_OK, $response->getStatusCode());
    }

    public function testExecuteWebhookWithUnavailableCertificate(): void
    {
        $this->controller = $this->createController(new CertificateRetriever(
            new MockHttpClient(new MockResponse('', ['http_code' => Response::HTTP_SERVICE_UNAVAILABLE])),
            new ArrayAdapter(),
            WebhookSignatureFixture::createClock(),
        ));

        $this->assertSignatureRejected($this->createRequestWithWebhookData(), Level::Error, 'Unexpected status code 503', Response::HTTP_BAD_GATEWAY);
    }

    private function assertSignatureRejected(Request $request, Level $level, string $reason, int $statusCode = Response::HTTP_BAD_REQUEST): void
    {
        $response = $this->controller->executeWebhook($request, Context::createDefaultContext());

        static::assertSame('Webhook signature could not be verified', $response->getContent());
        static::assertSame($statusCode, $response->getStatusCode());
        $record = $this->assertPayPalLogged(
            LogCode::WEBHOOK_SIGNATURE_INVALID,
            $level,
            message: 'Rejected a PayPal webhook event whose signature could not be verified',
        );
        static::assertStringContainsString($reason, $record->context[Log::EXCEPTION]['message'] ?? '');
        $this->assertPayPalNotLogged(LogCode::WEBHOOK_EVENT_PROCESSED);
    }

    private function createController(CertificateRetriever $certificateRetriever, ?WebhookSystemConfigHelper $webhookSystemConfigHelper = null): WebhookController
    {
        $systemConfigRepo = new StaticEntityRepository([$this->searchSystemConfig(...)], new SystemConfigDefinition());

        return new WebhookController(
            $this->createPayPalLogger(),
            new WebhookServiceMock(SystemConfigServiceMock::createWithoutCredentials()),
            $systemConfigRepo,
            $this->systemConfigService,
            new WebhookSignatureValidator($certificateRetriever, WebhookSignatureFixture::createClock()),
            $this->webhookStorage,
            new WebhookUrlBuilder($this->createMock(Router::class), new RequestStack(), $this->systemConfigService, ''),
            $webhookSystemConfigHelper ?? static::createStub(WebhookSystemConfigHelper::class),
        );
    }

    private function searchSystemConfig(Criteria $criteria, Context $context): SystemConfigCollection
    {
        $filter = $criteria->getFilters()[0];
        \assert($filter instanceof EqualsFilter);

        if ($context->hasExtension(self::EMPTY_TOKEN) || $filter->getValue() !== WebhookServiceTest::ALREADY_EXISTING_WEBHOOK_EXECUTE_TOKEN) {
            return new SystemConfigCollection([]);
        }

        $systemConfigEntity = new SystemConfigEntity();
        $systemConfigEntity->setId(Uuid::randomHex());
        $systemConfigEntity->setConfigurationKey($this->tokenKey);
        $systemConfigEntity->setConfigurationValue(WebhookServiceTest::ALREADY_EXISTING_WEBHOOK_EXECUTE_TOKEN);
        $systemConfigEntity->setSalesChannelId($this->tokenSalesChannelId);

        return new SystemConfigCollection([$systemConfigEntity]);
    }

    private function createControllerWithAppUrl(string $appUrl, ?WebhookServiceInterface $webhookService = null): WebhookController
    {
        $routes = new RouteCollection();
        $routes->add('api.action.paypal.webhook.execute', new Route('/api/_action/paypal/webhook/execute'));
        $router = new Router(new ClosureLoader(), static fn () => $routes, [], new RequestContext(host: 'shop.example', scheme: 'http'));
        $requestStack = new RequestStack();
        $requestStack->push(new Request());
        $config = SystemConfigServiceMock::createWithoutCredentials();

        return new WebhookController(
            $this->createPayPalLogger(),
            $webhookService ?? new WebhookServiceMock($config),
            new StaticEntityRepository([], new SystemConfigDefinition()),
            $config,
            $this->createMock(WebhookSignatureValidator::class),
            $this->webhookStorage,
            new WebhookUrlBuilder($router, $requestStack, $config, $appUrl),
            static::createStub(WebhookSystemConfigHelper::class),
        );
    }

    private function assertRecorded(WebhookOutcome $outcome): void
    {
        $lastWebhook = $this->webhookStorage->getLast(WebhookServiceTest::ALREADY_EXISTING_WEBHOOK_EXECUTE_TOKEN);

        static::assertInstanceOf(LastWebhook::class, $lastWebhook);
        static::assertSame($outcome, $lastWebhook->outcome);
        static::assertSame(WebhookDataFixture::get()['event_type'], $lastWebhook->eventType);
        static::assertSame(WebhookDataFixture::get()['id'], $lastWebhook->eventId);
    }

    private function createSimulatedRequest(string $eventId): Request
    {
        $request = $this->createRequestWithWebhookData([...WebhookDataFixture::get(), 'id' => $eventId]);
        $request->headers->add(WebhookSignatureFixture::createHeaders($request->getContent(), 'WEBHOOK_ID'));

        return $request;
    }

    private function createSalesChannelRequest(string $tokenKey, string $signedForWebhookId, bool $sandbox = false): Request
    {
        $this->tokenKey = $tokenKey;
        $this->tokenSalesChannelId = TestDefaults::SALES_CHANNEL;
        $this->systemConfigService->set(Settings::SANDBOX, $sandbox, TestDefaults::SALES_CHANNEL);
        $this->systemConfigService->set(Settings::WEBHOOK_ID, 'webhookId', TestDefaults::SALES_CHANNEL);
        $this->systemConfigService->set(Settings::WEBHOOK_ID_SANDBOX, 'sandboxWebhookId', TestDefaults::SALES_CHANNEL);

        $request = $this->createRequestWithWebhookData();
        $request->headers->add(WebhookSignatureFixture::createHeaders($request->getContent(), $signedForWebhookId));

        return $request;
    }

    /**
     * @param array<string, mixed>|null $data
     */
    private function createRequestWithWebhookData(?array $data = null): Request
    {
        $data ??= WebhookDataFixture::get();
        $content = (string) \json_encode($data);

        $request = new Request(
            [WebhookService::PAYPAL_WEBHOOK_TOKEN_NAME => WebhookServiceTest::ALREADY_EXISTING_WEBHOOK_EXECUTE_TOKEN],
            $data,
            [],
            [],
            [],
            [],
            $content,
        );
        $request->headers->add(WebhookSignatureFixture::createHeaders($content, WebhookServiceTest::ALREADY_EXISTING_WEBHOOK_ID));

        return $request;
    }
}
