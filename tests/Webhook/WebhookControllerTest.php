<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Webhook;

use Monolog\Handler\TestHandler;
use Monolog\Level;
use Monolog\Logger;
use Monolog\LogRecord;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Struct\ArrayStruct;
use Shopware\Core\Framework\Test\TestCaseBase\IntegrationTestBehaviour;
use Shopware\Core\System\SystemConfig\SystemConfigDefinition;
use Shopware\Core\Test\TestDefaults;
use Swag\PayPal\Setting\Settings;
use Swag\PayPal\Test\Mock\Repositories\DefinitionInstanceRegistryMock;
use Swag\PayPal\Test\Mock\Setting\Service\SystemConfigServiceMock;
use Swag\PayPal\Test\Mock\Webhook\WebhookServiceMock;
use Swag\PayPal\Test\Webhook\_fixtures\WebhookDataFixture;
use Swag\PayPal\Test\Webhook\_fixtures\WebhookSignatureFixture;
use Swag\PayPal\Webhook\Validation\CertificateRetriever;
use Swag\PayPal\Webhook\Validation\WebhookSignatureValidator;
use Swag\PayPal\Webhook\WebhookController;
use Swag\PayPal\Webhook\WebhookService;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

/**
 * @internal
 */
#[Package('checkout')]
class WebhookControllerTest extends TestCase
{
    use IntegrationTestBehaviour;

    public const THROW_PAYPAL_API_EXCEPTION = 'executeWebhookThrowsPayPalApiException';
    public const THROW_WEBHOOK_EXCEPTION = 'executeWebhookThrowsWebhookException';
    public const THROW_GENERAL_EXCEPTION = 'executeWebhookThrowsGeneralException';
    public const THROW_NOT_FOUND_EXCEPTION = 'executeWebhookThrowsNotFoundException';
    public const EMPTY_TOKEN = 'emptyExecuteToken';

    private WebhookController $controller;

    private TestHandler $logger;

    private SystemConfigServiceMock $systemConfigService;

    protected function setUp(): void
    {
        $this->logger = new TestHandler();
        $this->systemConfigService = SystemConfigServiceMock::createWithoutCredentials();
        $this->systemConfigService->set(Settings::WEBHOOK_ID, WebhookServiceTest::ALREADY_EXISTING_WEBHOOK_ID);

        $this->controller = $this->createController(WebhookSignatureFixture::createCertificateRetriever());
    }

    public function testStatusWebhook(): void
    {
        $jsonResponse = $this->controller->statusWebhook(TestDefaults::SALES_CHANNEL);
        $content = $jsonResponse->getContent();
        static::assertNotFalse($content);

        $result = \json_decode($content, true);

        static::assertEqualsCanonicalizing(['result' => WebhookService::STATUS_WEBHOOK_VALID], $result);
    }

    public function testRegisterWebhook(): void
    {
        $jsonResponse = $this->controller->registerWebhook(TestDefaults::SALES_CHANNEL);
        $content = $jsonResponse->getContent();
        static::assertNotFalse($content);

        $result = \json_decode($content, true);

        static::assertEqualsCanonicalizing(['result' => WebhookService::WEBHOOK_CREATED], $result);
    }

    public function testDeregisterWebhook(): void
    {
        $jsonResponse = $this->controller->deregisterWebhook(TestDefaults::SALES_CHANNEL);
        $content = $jsonResponse->getContent();
        static::assertNotFalse($content);

        $result = \json_decode($content, true);

        // no action because no Webhook ID is defined by default
        static::assertEqualsCanonicalizing(['result' => WebhookService::NO_WEBHOOK_ACTION_REQUIRED], $result);
    }

    public function testExecuteWebhook(): void
    {
        $context = Context::createDefaultContext();
        $request = $this->createRequestWithWebhookData();

        $response = $this->controller->executeWebhook($request, $context);
        static::assertSame(Response::HTTP_OK, $response->getStatusCode());

        static::assertTrue(
            $this->logger->hasRecordThatContains('Webhook successfully executed', Level::Info),
            'Expected "Webhook successfully executed" log entry not found',
        );
    }

    public function testExecuteWebhookThrowsPayPalApiException(): void
    {
        $context = Context::createDefaultContext();
        $context->addExtension(self::THROW_PAYPAL_API_EXCEPTION, new ArrayStruct());
        $request = $this->createRequestWithWebhookData();

        $response = $this->controller->executeWebhook($request, $context);

        static::assertSame('An error occurred during execution of webhook', $response->getContent());
        static::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());

        static::assertTrue(
            $this->logger->hasRecordThatContains('testPayPalApiExceptionMessage', Level::Error),
            'Expected "testPayPalApiExceptionMessage" log entry not found',
        );
    }

    public function testExecuteWebhookThrowsWebhookException(): void
    {
        $context = Context::createDefaultContext();
        $context->addExtension(self::THROW_WEBHOOK_EXCEPTION, new ArrayStruct());
        $request = $this->createRequestWithWebhookData();

        $response = $this->controller->executeWebhook($request, $context);

        static::assertSame('An error occurred during execution of webhook', $response->getContent());
        static::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());

        static::assertTrue(
            $this->logger->hasRecordThatContains('testWebhookExceptionMessage', Level::Error),
            'Expected "testWebhookExceptionMessage" log entry not found',
        );
    }

    public function testExecuteWebhookThrowsGeneralException(): void
    {
        $context = Context::createDefaultContext();
        $context->addExtension(self::THROW_GENERAL_EXCEPTION, new ArrayStruct());
        $request = $this->createRequestWithWebhookData();

        $response = $this->controller->executeWebhook($request, $context);

        static::assertSame('An error occurred during execution of webhook', $response->getContent());
        static::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());

        static::assertTrue(
            $this->logger->hasRecordThatContains('testGeneralExceptionMessage', Level::Error),
            'Expected "testGeneralExceptionMessage" log entry not found',
        );
    }

    public function testExecuteWebhookEmptyToken(): void
    {
        $context = Context::createDefaultContext();
        $context->addExtension(self::EMPTY_TOKEN, new ArrayStruct());
        $request = $this->createRequestWithWebhookData();

        $response = $this->controller->executeWebhook($request, $context);

        static::assertSame('Shopware token is invalid', $response->getContent());
        static::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        static::assertTrue(
            $this->logger->hasRecordThatContains('Shopware token of webhook "{webhookId}" is invalid', Level::Warning),
            'Expected invalid-shopware-token log entry not found',
        );
    }

    public function testExecuteWebhookEmptyTokenSent(): void
    {
        $context = Context::createDefaultContext();
        $request = new Request();

        $response = $this->controller->executeWebhook($request, $context);

        static::assertSame('Shopware token is invalid', $response->getContent());
        static::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        static::assertEquals([], $this->logger->getRecords());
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
        static::assertEquals([], $this->logger->getRecords());
    }

    public function testExecuteWebhookInvalidTokenWithId(): void
    {
        $context = Context::createDefaultContext();
        $request = $this->createRequestWithWebhookData();
        $request->query->set(WebhookService::PAYPAL_WEBHOOK_TOKEN_NAME, 'invalid-token');

        $response = $this->controller->executeWebhook($request, $context);

        static::assertSame('Shopware token is invalid', $response->getContent());
        static::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        static::assertTrue(
            $this->logger->hasRecordThatContains('Shopware token of webhook "{webhookId}" is invalid', Level::Warning),
            'Expected invalid-shopware-token log entry not found',
        );
    }

    public function testExecuteWebhookNoData(): void
    {
        $context = Context::createDefaultContext();
        $request = new Request(
            [WebhookService::PAYPAL_WEBHOOK_TOKEN_NAME => WebhookServiceTest::ALREADY_EXISTING_WEBHOOK_EXECUTE_TOKEN]
        );
        $request->headers->add(WebhookSignatureFixture::createHeaders('', WebhookServiceTest::ALREADY_EXISTING_WEBHOOK_ID));

        $this->expectException(BadRequestHttpException::class);
        $this->expectExceptionMessage('No webhook data sent');
        $this->controller->executeWebhook($request, $context);
    }

    public function testExecuteWebhookHandlerNotFound(): void
    {
        $context = Context::createDefaultContext();
        $context->addExtension(self::THROW_NOT_FOUND_EXCEPTION, new ArrayStruct());
        $request = $this->createRequestWithWebhookData();

        $response = $this->controller->executeWebhook($request, $context);
        static::assertSame(Response::HTTP_OK, $response->getStatusCode());

        static::assertTrue(
            $this->logger->hasRecordThatContains('No webhook handler found', Level::Info),
            'Expected "No webhook handler found" log entry not found',
        );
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
        static::assertTrue(
            $this->logger->hasRecordThatPasses(
                static fn (LogRecord $record): bool => \str_contains($record->message, 'Signature of webhook "{webhookId}" could not be verified')
                    && \str_contains((string) $record->context['reason'], $reason),
                $level,
            ),
            'Expected log entry for rejected signature not found',
        );
        static::assertFalse(
            $this->logger->hasRecordThatContains('Webhook successfully executed', Level::Info),
            'Webhook with rejected signature must not be executed',
        );
    }

    private function createController(CertificateRetriever $certificateRetriever): WebhookController
    {
        $definitionRegistry = new DefinitionInstanceRegistryMock([], $this->createMock(ContainerInterface::class));
        $systemConfigRepo = $definitionRegistry->getRepository(
            (new SystemConfigDefinition())->getEntityName()
        );

        return new WebhookController(
            new Logger('testlogger', [$this->logger]),
            new WebhookServiceMock(SystemConfigServiceMock::createWithoutCredentials()),
            $systemConfigRepo,
            $this->systemConfigService,
            new WebhookSignatureValidator($certificateRetriever, WebhookSignatureFixture::createClock()),
        );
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
