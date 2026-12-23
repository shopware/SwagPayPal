<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Unit\Webhook;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\System\SystemConfig\SystemConfigCollection;
use Shopware\Core\System\SystemConfig\SystemConfigEntity;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;
use Shopware\Core\Test\Stub\SystemConfigService\StaticSystemConfigService;
use Shopware\PayPalSDK\Struct\V1\Webhook\Event;
use Swag\PayPal\Diagnostics\Webhook\Recording\WebhookStorage;
use Swag\PayPal\Setting\Settings;
use Swag\PayPal\Test\Integration\Webhook\_fixtures\WebhookDataFixture;
use Swag\PayPal\Test\Integration\Webhook\_fixtures\WebhookSignatureFixture;
use Swag\PayPal\Webhook\Exception\WebhookOrderTransactionNotFoundException;
use Swag\PayPal\Webhook\Registration\WebhookSystemConfigHelper;
use Swag\PayPal\Webhook\Registration\WebhookUrlBuilder;
use Swag\PayPal\Webhook\Validation\WebhookSignatureValidator;
use Swag\PayPal\Webhook\WebhookController;
use Swag\PayPal\Webhook\WebhookEnvironment;
use Swag\PayPal\Webhook\WebhookEventTypes;
use Swag\PayPal\Webhook\WebhookService;
use Swag\PayPal\Webhook\WebhookServiceInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(WebhookController::class)]
class WebhookControllerEnvironmentTest extends TestCase
{
    private const TOKEN = 'token';
    private const WEBHOOK_ID = 'webhookId';
    private const SANDBOX_WEBHOOK_ID = 'sandboxWebhookId';

    private ?WebhookEnvironment $environment = null;

    #[DataProvider('environmentProvider')]
    public function testEventGetsTheEnvironmentOfItsWebhook(string $tokenKey, ?string $salesChannelId, string $webhookId, bool $sandbox, WebhookEnvironment $expected): void
    {
        $response = $this->executeWebhook($tokenKey, $salesChannelId, $webhookId, $sandbox);

        static::assertSame(Response::HTTP_OK, $response->getStatusCode());
        static::assertEquals($expected, $this->environment);
    }

    /**
     * @return iterable<string, array{string, ?string, string, bool, WebhookEnvironment}>
     */
    public static function environmentProvider(): iterable
    {
        yield 'sandbox webhook of a live sales channel' => [Settings::WEBHOOK_EXECUTE_TOKEN_SANDBOX, 'sales-channel-id', self::SANDBOX_WEBHOOK_ID, false, new WebhookEnvironment(true, true)];
        yield 'webhook of a sandbox sales channel' => [Settings::WEBHOOK_EXECUTE_TOKEN, 'sales-channel-id', self::WEBHOOK_ID, true, new WebhookEnvironment(true, false)];
        yield 'webhook of a live sales channel' => [Settings::WEBHOOK_EXECUTE_TOKEN, null, self::WEBHOOK_ID, false, new WebhookEnvironment(false, false)];
    }

    #[DataProvider('foreignSignatureProvider')]
    public function testEventSignedForTheOtherWebhookIsRejected(string $tokenKey, string $webhookId): void
    {
        $response = $this->executeWebhook($tokenKey, 'sales-channel-id', $webhookId);

        static::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        static::assertNull($this->environment);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function foreignSignatureProvider(): iterable
    {
        yield 'sandbox webhook' => [Settings::WEBHOOK_EXECUTE_TOKEN_SANDBOX, self::WEBHOOK_ID];
        yield 'live webhook' => [Settings::WEBHOOK_EXECUTE_TOKEN, self::SANDBOX_WEBHOOK_ID];
    }

    public function testSandboxWebhookIgnoresTheOrdersOfOtherShops(): void
    {
        $response = $this->executeWebhook(
            Settings::WEBHOOK_EXECUTE_TOKEN_SANDBOX,
            'sales-channel-id',
            self::SANDBOX_WEBHOOK_ID,
            exception: new WebhookOrderTransactionNotFoundException('of another shop', WebhookEventTypes::PAYMENT_CAPTURE_COMPLETED),
        );

        // PayPal sends rejected events again for days
        static::assertSame(Response::HTTP_OK, $response->getStatusCode());
    }

    public function testRegisterWebhookAlsoChecksTheSandboxWebhook(): void
    {
        $webhookService = $this->createMock(WebhookServiceInterface::class);
        $webhookService->expects($this->once())->method('registerWebhook')->with('sales-channel-id')->willReturn(WebhookService::NO_WEBHOOK_ACTION_REQUIRED);

        $webhookSystemConfigHelper = $this->createMock(WebhookSystemConfigHelper::class);
        $webhookSystemConfigHelper->expects($this->once())->method('checkSandboxWebhook')->with('sales-channel-id');

        static::assertSame(
            \json_encode(['result' => WebhookService::NO_WEBHOOK_ACTION_REQUIRED]),
            $this->createController($webhookService, $webhookSystemConfigHelper)->registerWebhook('sales-channel-id')->getContent(),
        );
    }

    public function testDeregisterWebhookAlsoRemovesTheSandboxWebhook(): void
    {
        $webhookService = $this->createMock(WebhookServiceInterface::class);
        $webhookService->expects($this->once())->method('deregisterWebhook')->with('sales-channel-id')->willReturn(WebhookService::WEBHOOK_DELETED);

        $webhookSystemConfigHelper = $this->createMock(WebhookSystemConfigHelper::class);
        $webhookSystemConfigHelper->expects($this->once())->method('deregisterSandboxWebhook')->with('sales-channel-id');

        static::assertSame(
            \json_encode(['result' => WebhookService::WEBHOOK_DELETED]),
            $this->createController($webhookService, $webhookSystemConfigHelper)->deregisterWebhook('sales-channel-id')->getContent(),
        );
    }

    private function createController(WebhookServiceInterface $webhookService, WebhookSystemConfigHelper $webhookSystemConfigHelper): WebhookController
    {
        return new WebhookController(
            new NullLogger(),
            $webhookService,
            new StaticEntityRepository([]),
            new StaticSystemConfigService(),
            static::createStub(WebhookSignatureValidator::class),
            static::createStub(WebhookStorage::class),
            static::createStub(WebhookUrlBuilder::class),
            $webhookSystemConfigHelper,
        );
    }

    private function executeWebhook(
        string $tokenKey,
        ?string $salesChannelId,
        string $signedForWebhookId,
        bool $sandbox = false,
        ?\Throwable $exception = null,
    ): Response {
        $settings = [
            Settings::SANDBOX => $sandbox,
            Settings::WEBHOOK_ID => self::WEBHOOK_ID,
            Settings::WEBHOOK_ID_SANDBOX => self::SANDBOX_WEBHOOK_ID,
        ];

        $systemConfig = new SystemConfigEntity();
        $systemConfig->setId('system-config-id');
        $systemConfig->setConfigurationKey($tokenKey);
        $systemConfig->setConfigurationValue(self::TOKEN);
        $systemConfig->setSalesChannelId($salesChannelId);

        $webhookService = static::createStub(WebhookServiceInterface::class);
        $webhookService
            ->method('executeWebhook')
            ->willReturnCallback(function (Event $webhook, Context $context) use ($exception): void {
                $environment = $context->getExtension(WebhookEnvironment::EXTENSION_NAME);
                static::assertInstanceOf(WebhookEnvironment::class, $environment);
                $this->environment = $environment;

                if ($exception !== null) {
                    throw $exception;
                }
            });

        $controller = new WebhookController(
            new NullLogger(),
            $webhookService,
            new StaticEntityRepository([new SystemConfigCollection([$systemConfig])]),
            new StaticSystemConfigService($salesChannelId === null ? $settings : [$salesChannelId => $settings]),
            new WebhookSignatureValidator(WebhookSignatureFixture::createCertificateRetriever(), WebhookSignatureFixture::createClock()),
            static::createStub(WebhookStorage::class),
            static::createStub(WebhookUrlBuilder::class),
            static::createStub(WebhookSystemConfigHelper::class),
        );

        $data = WebhookDataFixture::get();
        $content = (string) \json_encode($data);
        $request = new Request([WebhookService::PAYPAL_WEBHOOK_TOKEN_NAME => self::TOKEN], $data, content: $content);
        $request->headers->add(WebhookSignatureFixture::createHeaders($content, $signedForWebhookId));

        return $controller->executeWebhook($request, Context::createDefaultContext());
    }
}
