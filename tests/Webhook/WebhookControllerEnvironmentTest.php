<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Webhook;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\System\SystemConfig\SystemConfigCollection;
use Shopware\Core\System\SystemConfig\SystemConfigEntity;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;
use Shopware\Core\Test\Stub\SystemConfigService\StaticSystemConfigService;
use Shopware\PayPalSDK\Struct\V1\Webhook\Event;
use Swag\PayPal\Setting\Settings;
use Swag\PayPal\Test\Checkout\TestMode\TestOrderFactory;
use Swag\PayPal\Test\Webhook\_fixtures\WebhookDataFixture;
use Swag\PayPal\Webhook\Registration\WebhookSystemConfigHelper;
use Swag\PayPal\Webhook\WebhookController;
use Swag\PayPal\Webhook\WebhookEnvironment;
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

    private ?WebhookEnvironment $environment = null;

    public function testEventOfTheSandboxWebhookOfALiveSalesChannel(): void
    {
        $this->executeWebhook(Settings::WEBHOOK_EXECUTE_TOKEN_SANDBOX, 'sales-channel-id', new StaticSystemConfigService());

        $environment = $this->environment;
        static::assertNotNull($environment);
        static::assertTrue($environment->isSandbox());
        static::assertTrue($environment->accepts(TestOrderFactory::createOrder()));
        static::assertFalse($environment->accepts(TestOrderFactory::createOrder(false)));
    }

    public function testEventOfTheWebhookOfASandboxSalesChannel(): void
    {
        $this->executeWebhook(Settings::WEBHOOK_EXECUTE_TOKEN, 'sales-channel-id', new StaticSystemConfigService([
            'sales-channel-id' => [Settings::SANDBOX => true],
        ]));

        $environment = $this->environment;
        static::assertNotNull($environment);
        static::assertTrue($environment->isSandbox());
        static::assertTrue($environment->accepts(TestOrderFactory::createOrder(false)));
    }

    public function testEventOfTheWebhookOfALiveSalesChannel(): void
    {
        $this->executeWebhook(Settings::WEBHOOK_EXECUTE_TOKEN, null, new StaticSystemConfigService([Settings::SANDBOX => false]));

        $environment = $this->environment;
        static::assertNotNull($environment);
        static::assertFalse($environment->isSandbox());
        static::assertFalse($environment->accepts(TestOrderFactory::createOrder()));
    }

    public function testRegisterWebhookAlsoChecksTheSandboxWebhook(): void
    {
        $webhookService = $this->createMock(WebhookServiceInterface::class);
        $webhookService->expects($this->once())->method('registerWebhook')->with('sales-channel-id')->willReturn(WebhookService::NO_WEBHOOK_ACTION_REQUIRED);

        $webhookSystemConfigHelper = $this->createMock(WebhookSystemConfigHelper::class);
        $webhookSystemConfigHelper->expects($this->once())->method('checkSandboxWebhook')->with('sales-channel-id');

        $controller = new WebhookController(new NullLogger(), $webhookService, new StaticEntityRepository([]), new StaticSystemConfigService(), $webhookSystemConfigHelper);

        static::assertSame(
            \json_encode(['result' => WebhookService::NO_WEBHOOK_ACTION_REQUIRED]),
            $controller->registerWebhook('sales-channel-id')->getContent(),
        );
    }

    private function executeWebhook(string $tokenKey, ?string $salesChannelId, StaticSystemConfigService $systemConfigService): void
    {
        $systemConfig = new SystemConfigEntity();
        $systemConfig->setId('system-config-id');
        $systemConfig->setConfigurationKey($tokenKey);
        $systemConfig->setConfigurationValue(self::TOKEN);
        $systemConfig->setSalesChannelId($salesChannelId);

        $webhookService = $this->createMock(WebhookServiceInterface::class);
        $webhookService
            ->expects($this->once())
            ->method('executeWebhook')
            ->willReturnCallback(function (Event $webhook, Context $context): void {
                $environment = $context->getExtension(WebhookEnvironment::EXTENSION_NAME);
                static::assertInstanceOf(WebhookEnvironment::class, $environment);
                $this->environment = $environment;
            });

        $controller = new WebhookController(
            new NullLogger(),
            $webhookService,
            new StaticEntityRepository([new SystemConfigCollection([$systemConfig])]),
            $systemConfigService,
            $this->createMock(WebhookSystemConfigHelper::class),
        );

        $request = new Request([WebhookService::PAYPAL_WEBHOOK_TOKEN_NAME => self::TOKEN], WebhookDataFixture::get());

        static::assertSame(Response::HTTP_OK, $controller->executeWebhook($request, Context::createDefaultContext())->getStatusCode());
    }
}
