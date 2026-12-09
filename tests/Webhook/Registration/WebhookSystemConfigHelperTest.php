<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Webhook\Registration;

use Monolog\Level;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Test\Stub\SystemConfigService\StaticSystemConfigService;
use Swag\PayPal\Checkout\TestMode\TestModeScope;
use Swag\PayPal\Setting\Service\SettingsValidationService;
use Swag\PayPal\Setting\Settings;
use Swag\PayPal\Test\Helper\PayPalLogTrait;
use Swag\PayPal\Util\Log\Log;
use Swag\PayPal\Util\Log\LogCode;
use Swag\PayPal\Webhook\Exception\WebhookValidationError;
use Swag\PayPal\Webhook\Registration\WebhookSystemConfigHelper;
use Swag\PayPal\Webhook\SandboxWebhookService;
use Swag\PayPal\Webhook\WebhookServiceInterface;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(WebhookSystemConfigHelper::class)]
class WebhookSystemConfigHelperTest extends TestCase
{
    use PayPalLogTrait;

    private const WEBHOOK_KEYS = [
        Settings::CLIENT_ID,
        Settings::CLIENT_SECRET,
        Settings::CLIENT_ID_SANDBOX,
        Settings::CLIENT_SECRET_SANDBOX,
        Settings::SANDBOX,
    ];

    private const SALES_CHANNEL_ID = 'sales-channel-id';

    private const VALID_SETTINGS = [
        Settings::CLIENT_ID => 'valid-client-id',
        Settings::CLIENT_SECRET => 'valid-client-secret',
        Settings::SANDBOX => false,
        Settings::IS_LOCAL_ENVIRONMENT => false,
    ];

    private MockObject&WebhookServiceInterface $webhookService;

    private MockObject&SandboxWebhookService $sandboxWebhookService;

    private Stub&TestModeScope $testModeScope;

    private bool $supportsTestOrders = true;

    private StaticSystemConfigService $systemConfigService;

    private WebhookSystemConfigHelper $helper;

    protected function setUp(): void
    {
        $this->testModeScope = static::createStub(TestModeScope::class);
        $this->testModeScope->method('supportsTestOrders')->willReturnCallback(fn (): bool => $this->supportsTestOrders);

        $this->helper = new WebhookSystemConfigHelper(
            new NullLogger(),
            $this->webhookService = $this->createMock(WebhookServiceInterface::class),
            $this->systemConfigService = new StaticSystemConfigService(),
            new SettingsValidationService(
                $this->systemConfigService,
                new NullLogger(),
                new TestModeScope(),
            ),
            $this->sandboxWebhookService = $this->createMock(SandboxWebhookService::class),
            $this->testModeScope,
        );
    }

    /**
     * @param array<string, array<string, mixed>> $newConfig
     * @param array<string, array<string, mixed>> $existingConfig
     */
    #[DataProvider('providerCheckWebhookBefore')]
    public function testCheckWebhookBefore(bool $expected, array $newConfig, array $existingConfig): void
    {
        foreach ($existingConfig as $salesChannelId => $config) {
            $salesChannelId = $salesChannelId === 'null' ? null : $salesChannelId;
            $this->systemConfigService->setMultiple($config, $salesChannelId);
        }

        $this->webhookService
            ->expects($expected ? $this->once() : $this->never())
            ->method('deregisterWebhook');

        $this->helper->checkWebhookBefore($newConfig);
    }

    public static function providerCheckWebhookBefore(): \Generator
    {
        yield 'no old distinct settings' => [
            false,
            ['null' => self::VALID_SETTINGS],
            [],
        ];

        yield 'missing actual settings' => [
            false,
            ['null' => self::VALID_SETTINGS],
            ['null' => [Settings::CLIENT_ID => 'old-client-id']],
        ];

        yield 'no actual settings changes' => [
            false,
            ['null' => [Settings::CLIENT_ID => 'same-client-id']],
            ['null' => [Settings::CLIENT_ID => 'same-client-id']],
        ];

        yield 'actual settings changed' => [
            true,
            ['null' => [...self::VALID_SETTINGS, Settings::CLIENT_ID => 'new-client-id']],
            ['null' => self::VALID_SETTINGS],
        ];

        yield 'paypal callbacks disabled' => [
            true,
            ['null' => [...self::VALID_SETTINGS, Settings::CLIENT_ID => 'new-client-id', Settings::IS_LOCAL_ENVIRONMENT => true]],
            ['null' => self::VALID_SETTINGS],
        ];

        yield 'sandbox credentials of a live sales channel changed' => [
            false,
            ['null' => [...self::VALID_SETTINGS, Settings::CLIENT_ID_SANDBOX => 'new-sandbox-client-id', Settings::CLIENT_SECRET_SANDBOX => 'new-sandbox-client-secret']],
            ['null' => self::VALID_SETTINGS],
        ];

        yield 'live credentials of a sandbox sales channel changed' => [
            false,
            ['null' => [...self::VALID_SETTINGS, Settings::SANDBOX => true, Settings::CLIENT_ID => 'new-client-id']],
            ['null' => [...self::VALID_SETTINGS, Settings::SANDBOX => true, Settings::CLIENT_ID_SANDBOX => 'sandbox-client-id', Settings::CLIENT_SECRET_SANDBOX => 'sandbox-client-secret']],
        ];

        yield 'switched to sandbox' => [
            true,
            ['null' => [...self::VALID_SETTINGS, Settings::SANDBOX => true]],
            ['null' => [...self::VALID_SETTINGS, Settings::CLIENT_ID_SANDBOX => 'sandbox-client-id', Settings::CLIENT_SECRET_SANDBOX => 'sandbox-client-secret']],
        ];
    }

    /**
     * @param array<string, array<string, mixed>> $config
     */
    #[DataProvider('providerCheckWebhookAfter')]
    public function testCheckWebhookAfter(bool $expected, array $config): void
    {
        foreach ($config as $salesChannelId => $values) {
            $salesChannelId = $salesChannelId === 'null' ? null : $salesChannelId;
            $this->systemConfigService->setMultiple($values, $salesChannelId);
        }

        $this->webhookService
            ->expects($expected ? $this->once() : $this->never())
            ->method('registerWebhook');

        $this->helper->checkWebhookAfter([null]);
    }

    public function testRegistrationFailureIsLoggedWithoutTheWebhookToken(): void
    {
        $this->systemConfigService->setMultiple(self::VALID_SETTINGS);
        $this->webhookService
            ->method('registerWebhook')
            ->willThrowException(new WebhookValidationError('https://shop.example/api/_action/paypal/webhook/execute?sw-token=0123456789abcdef0123456789abcdef'));

        $helper = new WebhookSystemConfigHelper(
            $this->createPayPalLogger(),
            $this->webhookService,
            $this->systemConfigService,
            new SettingsValidationService($this->systemConfigService, new NullLogger(), new TestModeScope()),
            $this->sandboxWebhookService,
            $this->testModeScope,
        );
        $helper->checkWebhookAfter([null]);

        $record = $this->assertPayPalLogged(LogCode::WEBHOOK_REGISTRATION_FAILED, Level::Error);
        static::assertStringNotContainsString('0123456789abcdef', \json_encode($record->toArray(), \JSON_THROW_ON_ERROR));
        static::assertSame(
            'https://shop.example/api/_action/paypal/webhook/execute',
            $record->context[Log::EXCEPTION]['parameters']['webhookUrl'] ?? null,
        );
    }

    public static function providerCheckWebhookAfter(): \Generator
    {
        yield 'no valid settings' => [
            false,
            ['null' => [Settings::CLIENT_ID => 'incomplete-client-id']],
        ];

        yield 'valid settings' => [
            true,
            ['null' => self::VALID_SETTINGS],
        ];

        yield 'paypal callbacks disabled' => [
            false,
            ['null' => [...self::VALID_SETTINGS, Settings::IS_LOCAL_ENVIRONMENT => true]],
        ];
    }

    /**
     * @param array<string, array<string, mixed>> $config
     */
    #[DataProvider('providerCheckSandboxWebhook')]
    public function testCheckSandboxWebhook(?string $expected, array $config, bool $supportsTestOrders = true): void
    {
        $this->supportsTestOrders = $supportsTestOrders;

        foreach ($config as $salesChannelId => $values) {
            $this->systemConfigService->setMultiple($values, $salesChannelId === 'null' ? null : $salesChannelId);
        }

        $this->sandboxWebhookService
            ->expects($expected === 'register' ? $this->once() : $this->never())
            ->method('registerWebhook')
            ->with(self::SALES_CHANNEL_ID);
        $this->sandboxWebhookService
            ->expects($expected === 'deregister' ? $this->once() : $this->never())
            ->method('deregisterWebhook')
            ->with(self::SALES_CHANNEL_ID);

        static::assertSame([], $this->helper->checkSandboxWebhook(self::SALES_CHANNEL_ID));
    }

    public static function providerCheckSandboxWebhook(): \Generator
    {
        $sandboxAccount = [Settings::CLIENT_ID_SANDBOX => 'sandbox-client-id', Settings::CLIENT_SECRET_SANDBOX => 'sandbox-client-secret'];

        yield 'live sales channel with its own sandbox account' => [
            'register',
            [self::SALES_CHANNEL_ID => [...self::VALID_SETTINGS, ...$sandboxAccount]],
        ];

        yield 'live sales channel without a sandbox account' => [
            null,
            [self::SALES_CHANNEL_ID => self::VALID_SETTINGS],
        ];

        // the sandbox webhook of all sales channels receives its events, the stub resolves inherited values per scope
        yield 'live sales channel with the sandbox account of all sales channels' => [
            null,
            ['null' => $sandboxAccount, self::SALES_CHANNEL_ID => [...self::VALID_SETTINGS, ...$sandboxAccount]],
        ];

        // its own webhook already belongs to the sandbox account
        yield 'sales channel switched to sandbox' => [
            'deregister',
            [self::SALES_CHANNEL_ID => [...self::VALID_SETTINGS, ...$sandboxAccount, Settings::SANDBOX => true, Settings::WEBHOOK_ID_SANDBOX => 'sandbox-webhook-id']],
        ];

        yield 'paypal callbacks disabled' => [
            'deregister',
            [self::SALES_CHANNEL_ID => [...self::VALID_SETTINGS, ...$sandboxAccount, Settings::IS_LOCAL_ENVIRONMENT => true, Settings::WEBHOOK_ID_SANDBOX => 'sandbox-webhook-id']],
        ];

        yield 'inherited sandbox webhook' => [
            null,
            [
                'null' => [Settings::WEBHOOK_ID_SANDBOX => 'sandbox-webhook-id'],
                self::SALES_CHANNEL_ID => [...self::VALID_SETTINGS, Settings::SANDBOX => true, Settings::WEBHOOK_ID_SANDBOX => 'sandbox-webhook-id'],
            ],
        ];

        yield 'core without test orders' => [
            null,
            [self::SALES_CHANNEL_ID => [...self::VALID_SETTINGS, ...$sandboxAccount]],
            false,
        ];

        // e.g. registered before core was downgraded
        yield 'core without test orders, with a sandbox webhook' => [
            'deregister',
            [self::SALES_CHANNEL_ID => [...self::VALID_SETTINGS, ...$sandboxAccount, Settings::WEBHOOK_ID_SANDBOX => 'sandbox-webhook-id']],
            false,
        ];
    }

    public function testCheckSandboxWebhookOfAllSalesChannels(): void
    {
        $this->systemConfigService->setMultiple([...self::VALID_SETTINGS, Settings::CLIENT_ID_SANDBOX => 'sandbox-client-id', Settings::CLIENT_SECRET_SANDBOX => 'sandbox-client-secret']);

        $this->sandboxWebhookService->expects($this->once())->method('registerWebhook')->with(null);

        $this->helper->checkWebhookAfter([null]);
    }

    public function testSandboxWebhookFailureIsLogged(): void
    {
        $this->systemConfigService->setMultiple([...self::VALID_SETTINGS, Settings::CLIENT_ID_SANDBOX => 'sandbox-client-id', Settings::CLIENT_SECRET_SANDBOX => 'sandbox-client-secret']);
        $this->sandboxWebhookService->method('registerWebhook')->willThrowException(new \RuntimeException('PayPal is unreachable'));

        $helper = new WebhookSystemConfigHelper(
            $this->createPayPalLogger(),
            $this->webhookService,
            $this->systemConfigService,
            new SettingsValidationService($this->systemConfigService, new NullLogger(), new TestModeScope()),
            $this->sandboxWebhookService,
            $this->testModeScope,
        );

        // the webhook of the configured environment is registered anyway
        $this->webhookService->expects($this->once())->method('registerWebhook');

        static::assertCount(1, $helper->checkWebhookAfter([null]));
        $record = $this->assertPayPalLogged(LogCode::WEBHOOK_REGISTRATION_FAILED, Level::Error);
        static::assertTrue($record->context[Log::SANDBOX] ?? null);
    }

    /**
     * @param array<string, mixed> $newSettings
     */
    #[DataProvider('providerCheckSandboxWebhookBefore')]
    public function testCheckSandboxWebhookBefore(bool $expected, array $newSettings): void
    {
        $this->systemConfigService->setMultiple([
            ...self::VALID_SETTINGS,
            Settings::CLIENT_ID_SANDBOX => 'sandbox-client-id',
            Settings::CLIENT_SECRET_SANDBOX => 'sandbox-client-secret',
            Settings::WEBHOOK_ID_SANDBOX => 'sandbox-webhook-id',
        ], self::SALES_CHANNEL_ID);

        // with the old sandbox account, before the new one is saved
        $this->sandboxWebhookService
            ->expects($expected ? $this->once() : $this->never())
            ->method('deregisterWebhook')
            ->with(self::SALES_CHANNEL_ID);

        $this->helper->checkWebhookBefore([self::SALES_CHANNEL_ID => $newSettings]);
    }

    public static function providerCheckSandboxWebhookBefore(): \Generator
    {
        yield 'other sandbox account' => [
            true,
            [Settings::CLIENT_ID_SANDBOX => 'new-sandbox-client-id', Settings::CLIENT_SECRET_SANDBOX => 'new-sandbox-client-secret'],
        ];

        yield 'same sandbox account' => [
            false,
            [Settings::CLIENT_ID_SANDBOX => 'sandbox-client-id', Settings::CLIENT_SECRET_SANDBOX => 'sandbox-client-secret'],
        ];

        yield 'other settings' => [
            false,
            [Settings::BRAND_NAME => 'Shop'],
        ];
    }

    /**
     * @param array<string, mixed> $config
     */
    #[DataProvider('providerNeedsCheck')]
    public function testNeedsCheck(bool $expected, array $config): void
    {
        static::assertSame($expected, $this->helper->needsCheck($config));
    }

    public static function providerNeedsCheck(): \Generator
    {
        foreach (self::WEBHOOK_KEYS as $key) {
            yield \sprintf('needs check for "%s"', $key) => [
                true,
                [$key => 'some-value'],
            ];

            yield \sprintf('needs check for "%s" with null value', $key) => [
                true,
                [$key => null],
            ];
        }

        foreach (Settings::DEFAULT_VALUES as $key => $value) {
            if (\in_array($key, self::WEBHOOK_KEYS, true)) {
                continue;
            }

            yield \sprintf('no check for "%s"', $key) => [
                false,
                [$key => $value],
            ];
        }
    }
}
