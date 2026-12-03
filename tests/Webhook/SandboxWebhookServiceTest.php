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
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Test\Stub\SystemConfigService\StaticSystemConfigService;
use Shopware\PayPalSDK\Struct\V1\Webhook;
use Swag\PayPal\Checkout\TestMode\TestModeScope;
use Swag\PayPal\RestApi\V1\Resource\WebhookResource;
use Swag\PayPal\Setting\Settings;
use Swag\PayPal\Webhook\SandboxWebhookService;
use Swag\PayPal\Webhook\WebhookRegistry;
use Swag\PayPal\Webhook\WebhookService;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\RouterInterface;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(SandboxWebhookService::class)]
class SandboxWebhookServiceTest extends TestCase
{
    public function testRegistersTheWebhookWithTheSandboxAccount(): void
    {
        $testModeScope = new TestModeScope();
        $systemConfigService = new StaticSystemConfigService([
            Settings::WEBHOOK_ID => 'live-webhook-id',
            Settings::WEBHOOK_EXECUTE_TOKEN => 'live-token',
        ]);

        $webhookResource = $this->createMock(WebhookResource::class);
        $webhookResource
            ->expects($this->once())
            ->method('createWebhook')
            ->willReturnCallback(static function (string $url, Webhook $webhook, ?string $salesChannelId) use ($testModeScope): string {
                // the credentials follow the scope, see CredentialsUtil::isSandbox()
                static::assertTrue($testModeScope->isActive());
                static::assertStringNotContainsString('live-token', $url);

                return 'sandbox-webhook-id';
            });

        $router = $this->createMock(RouterInterface::class);
        $router->method('getContext')->willReturn(new RequestContext());
        $router->method('generate')->willReturnCallback(static fn (string $name, array $parameters): string => 'https://shop.example/webhook?sw-token=' . $parameters[WebhookService::PAYPAL_WEBHOOK_TOKEN_NAME]);

        $service = new SandboxWebhookService($webhookResource, new WebhookRegistry([]), $systemConfigService, $router, new NullLogger(), $testModeScope);

        static::assertSame(WebhookService::WEBHOOK_CREATED, $service->registerWebhook(null));
        static::assertFalse($testModeScope->isActive());

        // the webhook of the configured environment stays as it is
        static::assertSame('sandbox-webhook-id', $systemConfigService->getString(Settings::WEBHOOK_ID_SANDBOX));
        static::assertNotSame('', $systemConfigService->getString(Settings::WEBHOOK_EXECUTE_TOKEN_SANDBOX));
        static::assertSame('live-webhook-id', $systemConfigService->getString(Settings::WEBHOOK_ID));
        static::assertSame('live-token', $systemConfigService->getString(Settings::WEBHOOK_EXECUTE_TOKEN));
    }

    public function testDeregistersOnlyTheSandboxWebhook(): void
    {
        $testModeScope = new TestModeScope();
        $systemConfigService = new StaticSystemConfigService([
            Settings::WEBHOOK_ID => 'live-webhook-id',
            Settings::WEBHOOK_ID_SANDBOX => 'sandbox-webhook-id',
            Settings::WEBHOOK_EXECUTE_TOKEN_SANDBOX => 'sandbox-token',
        ]);

        $webhookResource = $this->createMock(WebhookResource::class);
        $webhookResource
            ->expects($this->once())
            ->method('deleteWebhook')
            ->with('sandbox-webhook-id', null)
            ->willReturnCallback(static fn () => static::assertTrue($testModeScope->isActive()));

        $service = new SandboxWebhookService($webhookResource, new WebhookRegistry([]), $systemConfigService, $this->createMock(RouterInterface::class), new NullLogger(), $testModeScope);

        static::assertSame(WebhookService::WEBHOOK_DELETED, $service->deregisterWebhook(null));
        static::assertSame('', $systemConfigService->getString(Settings::WEBHOOK_ID_SANDBOX));
        static::assertSame('live-webhook-id', $systemConfigService->getString(Settings::WEBHOOK_ID));
    }
}
