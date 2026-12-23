<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Unit\Webhook\Registration;

use Monolog\Level;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\System\SystemConfig\SystemConfigCollection;
use Shopware\Core\System\SystemConfig\SystemConfigEntity;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;
use Shopware\Core\Test\Stub\SystemConfigService\StaticSystemConfigService;
use Swag\PayPal\Checkout\TestMode\TestModeScope;
use Swag\PayPal\Setting\Service\SettingsValidationService;
use Swag\PayPal\Setting\Settings;
use Swag\PayPal\Test\Unit\Util\Log\PayPalLogTrait;
use Swag\PayPal\Util\Log\Log;
use Swag\PayPal\Util\Log\LogCode;
use Swag\PayPal\Webhook\Exception\WebhookValidationError;
use Swag\PayPal\Webhook\Registration\WebhookSystemConfigHelper;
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

    private const VALID_SETTINGS = [
        Settings::CLIENT_ID => 'valid-client-id',
        Settings::CLIENT_SECRET => 'valid-client-secret',
        Settings::SANDBOX => false,
        Settings::IS_LOCAL_ENVIRONMENT => false,
    ];

    private const SALES_CHANNEL_ID = 'a0b1c2d3e4f5061728394a5b6c7d8e9f';

    private const OWN_CREDENTIALS = [
        Settings::CLIENT_ID => 'own-client-id',
        Settings::CLIENT_SECRET => 'own-client-secret',
    ];

    private MockObject&WebhookServiceInterface $webhookService;

    private MockObject&WebhookServiceInterface $sandboxWebhookService;

    private Stub&TestModeScope $testModeScope;

    private bool $supportsTestOrders = true;

    private StaticSystemConfigService $systemConfigService;

    /**
     * @var StaticEntityRepository<SystemConfigCollection>
     */
    private StaticEntityRepository $systemConfigRepository;

    private SystemConfigCollection $ownWebhooks;

    private SystemConfigCollection $ownSandboxWebhooks;

    /**
     * @var list<?string>
     */
    private array $registered = [];

    private WebhookSystemConfigHelper $helper;

    protected function setUp(): void
    {
        $this->testModeScope = static::createStub(TestModeScope::class);
        $this->testModeScope->method('supportsTestOrders')->willReturnCallback(fn (): bool => $this->supportsTestOrders);

        $this->ownWebhooks = new SystemConfigCollection();
        $this->ownSandboxWebhooks = new SystemConfigCollection();
        $searchOwnWebhooks = function (Criteria $criteria): SystemConfigCollection {
            $keyFilter = $criteria->getFilters()[0];
            static::assertInstanceOf(EqualsFilter::class, $keyFilter);

            return $keyFilter->getValue() === Settings::WEBHOOK_ID_SANDBOX ? $this->ownSandboxWebhooks : $this->ownWebhooks;
        };
        $this->systemConfigRepository = new StaticEntityRepository([$searchOwnWebhooks, $searchOwnWebhooks]);
        $this->helper = new WebhookSystemConfigHelper(
            new NullLogger(),
            $this->webhookService = $this->createMock(WebhookServiceInterface::class),
            $this->systemConfigService = new StaticSystemConfigService(),
            new SettingsValidationService(
                $this->systemConfigService,
                new NullLogger(),
                new TestModeScope(),
            ),
            $this->systemConfigRepository,
            $this->sandboxWebhookService = $this->createMock(WebhookServiceInterface::class),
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

        yield 'url source changed' => [
            false,
            ['null' => [...self::VALID_SETTINGS, Settings::WEBHOOK_URL_SOURCE => 'app_url']],
            ['null' => [...self::VALID_SETTINGS, Settings::WEBHOOK_URL_SOURCE => 'administration']],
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
            $this->systemConfigRepository,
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

        yield 'live sales channel with the sandbox account of all sales channels, which are a local environment' => [
            'register',
            ['null' => [...$sandboxAccount, Settings::IS_LOCAL_ENVIRONMENT => true], self::SALES_CHANNEL_ID => [...self::VALID_SETTINGS, ...$sandboxAccount]],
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

        // PayPal can't be asked to remove it
        yield 'sandbox account removed' => [
            null,
            [self::SALES_CHANNEL_ID => [...self::VALID_SETTINGS, Settings::WEBHOOK_ID_SANDBOX => 'sandbox-webhook-id']],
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
            $this->systemConfigRepository,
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
     * @param array<string, mixed> $storedSettings
     */
    #[DataProvider('providerCheckSandboxWebhookBefore')]
    public function testCheckSandboxWebhookBefore(bool $expected, array $newSettings, array $storedSettings = []): void
    {
        $this->systemConfigService->setMultiple([
            ...self::VALID_SETTINGS,
            Settings::CLIENT_ID_SANDBOX => 'sandbox-client-id',
            Settings::CLIENT_SECRET_SANDBOX => 'sandbox-client-secret',
            Settings::WEBHOOK_ID_SANDBOX => 'sandbox-webhook-id',
            ...$storedSettings,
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

        yield 'new sandbox account after the old one was removed' => [
            false,
            [Settings::CLIENT_ID_SANDBOX => 'new-sandbox-client-id', Settings::CLIENT_SECRET_SANDBOX => 'new-sandbox-client-secret'],
            [Settings::CLIENT_ID_SANDBOX => '', Settings::CLIENT_SECRET_SANDBOX => ''],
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
    public function testNeedsCheckOnlyForConfigKeysThatAffectTheWebhook(bool $expected, array $config): void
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

    public function testCheckWebhookAfterIgnoresASalesChannelThatOnlyOverridesTheUrlSource(): void
    {
        $this->systemConfigService->setMultiple([...self::VALID_SETTINGS, Settings::WEBHOOK_URL_SOURCE => 'administration']);
        $this->systemConfigService->setMultiple([...self::VALID_SETTINGS, Settings::WEBHOOK_URL_SOURCE => 'app_url'], self::SALES_CHANNEL_ID);

        $this->webhookService->expects($this->never())->method('registerWebhook');

        $this->helper->checkWebhookAfter([self::SALES_CHANNEL_ID]);
    }

    public function testCheckWebhookAfterSkipsASalesChannelWithoutOwnConfiguration(): void
    {
        $this->systemConfigService->setMultiple([...self::VALID_SETTINGS, Settings::WEBHOOK_URL_SOURCE => 'administration']);

        $this->webhookService->expects($this->never())->method('registerWebhook');

        $this->helper->checkWebhookAfter([self::SALES_CHANNEL_ID]);
    }

    public function testRegistersTheSalesChannelsWithAnOwnWebhookWhenTheRootIsProcessed(): void
    {
        $this->systemConfigService->setMultiple([...self::VALID_SETTINGS, Settings::WEBHOOK_ID => 'root-id']);
        $this->systemConfigService->setMultiple(self::OWN_CREDENTIALS, 'sc-moved');
        $this->ownWebhooks = new SystemConfigCollection([
            $this->config('1', Settings::WEBHOOK_ID, 'own-id', 'sc-moved'),
            $this->config('4', Settings::WEBHOOK_ID, 'root-id', 'sc-same-id'),
            $this->config('5', Settings::WEBHOOK_ID, '', 'sc-empty-id'),
        ]);

        $this->webhookService->expects($this->never())->method('deregisterWebhook');
        $this->recordRegistrations();

        static::assertSame([], $this->helper->checkWebhookAfter([null]));
        static::assertSame([null, 'sc-moved'], $this->registered);
    }

    public function testChecksTheSalesChannelsWithAnOwnSandboxWebhookWhenTheRootIsProcessed(): void
    {
        $this->systemConfigService->setMultiple([...self::VALID_SETTINGS, Settings::CLIENT_ID_SANDBOX => 'sandbox-client-id', Settings::CLIENT_SECRET_SANDBOX => 'sandbox-client-secret']);
        $this->systemConfigService->setMultiple([Settings::CLIENT_ID_SANDBOX => 'own-sandbox-client-id', Settings::CLIENT_SECRET_SANDBOX => 'own-sandbox-client-secret'], 'sc-moved');
        $this->ownSandboxWebhooks = new SystemConfigCollection([
            $this->config('1', Settings::WEBHOOK_ID_SANDBOX, 'own-sandbox-id', 'sc-moved'),
        ]);
        $this->sandboxWebhookService->method('registerWebhook')->willReturnCallback(function (?string $salesChannelId): string {
            $this->registered[] = $salesChannelId;

            return 'registered';
        });

        static::assertSame([], $this->helper->checkWebhookAfter([null]));
        static::assertSame([null, 'sc-moved'], $this->registered);
    }

    /**
     * @param array<string, mixed> $rootSettings
     * @param array<string, mixed> $salesChannelSettings
     */
    #[DataProvider('provideInheritedCredentials')]
    public function testCascadesToAnOwnWebhookWithInheritedCredentials(array $rootSettings, array $salesChannelSettings): void
    {
        $this->systemConfigService->setMultiple([...$rootSettings, Settings::WEBHOOK_ID => 'root-id']);
        $this->systemConfigService->setMultiple($salesChannelSettings, 'sc-inherits');
        $this->ownWebhooks = new SystemConfigCollection([
            $this->config('1', Settings::WEBHOOK_ID, 'own-id', 'sc-inherits'),
        ]);
        $this->recordRegistrations();

        $this->helper->checkWebhookAfter([null]);

        static::assertSame([null, 'sc-inherits'], $this->registered);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, array<string, mixed>}>
     */
    public static function provideInheritedCredentials(): iterable
    {
        yield 'inherits everything' => [self::VALID_SETTINGS, self::VALID_SETTINGS];

        $sandboxSettings = [
            ...self::VALID_SETTINGS,
            Settings::CLIENT_ID_SANDBOX => 'valid-client-id-sandbox',
            Settings::CLIENT_SECRET_SANDBOX => 'valid-client-secret-sandbox',
            Settings::SANDBOX => true,
        ];
        yield 'only turns the sandbox off' => [$sandboxSettings, [...$sandboxSettings, Settings::SANDBOX => false]];
    }

    #[DataProvider('provideRootIds')]
    public function testCascadesWhenTheRootIsProcessed(?string $rootId): void
    {
        $this->systemConfigService->setMultiple([...self::VALID_SETTINGS, Settings::WEBHOOK_ID => 'root-id']);
        $this->systemConfigService->setMultiple(self::OWN_CREDENTIALS, 'sc-moved');
        $this->ownWebhooks = new SystemConfigCollection([
            $this->config('1', Settings::WEBHOOK_ID, 'own-id', 'sc-moved'),
        ]);
        $this->recordRegistrations();

        $this->helper->checkWebhookAfter([$rootId]);

        static::assertSame([null, 'sc-moved'], $this->registered);
    }

    /**
     * @return iterable<string, array{?string}>
     */
    public static function provideRootIds(): iterable
    {
        yield 'null' => [null];
        yield 'empty id of the subscriber' => [''];
        yield 'null as string' => ['null'];
    }

    public function testDoesNotCascadeForASalesChannel(): void
    {
        $this->systemConfigService->setMultiple([...self::VALID_SETTINGS, Settings::WEBHOOK_ID => 'root-id']);
        $this->systemConfigService->setMultiple(self::OWN_CREDENTIALS, self::SALES_CHANNEL_ID);
        $this->ownWebhooks = new SystemConfigCollection([
            $this->config('1', Settings::WEBHOOK_ID, 'own-id', 'sc-moved'),
        ]);
        $this->recordRegistrations();

        $this->helper->checkWebhookAfter([self::SALES_CHANNEL_ID]);

        static::assertSame([self::SALES_CHANNEL_ID], $this->registered);
    }

    public function testCascadesWithoutAValidRoot(): void
    {
        $this->systemConfigService->setMultiple([Settings::WEBHOOK_ID => 'root-id']);
        $this->systemConfigService->setMultiple(self::VALID_SETTINGS, 'sc-valid');
        $this->ownWebhooks = new SystemConfigCollection([
            $this->config('1', Settings::WEBHOOK_ID, 'own-id', 'sc-valid'),
        ]);
        $this->recordRegistrations();

        $this->helper->checkWebhookAfter([null]);

        static::assertSame(['sc-valid'], $this->registered);
    }

    public function testDoesNotRegisterInheritingSalesChannelsInALocalEnvironment(): void
    {
        $this->systemConfigService->setMultiple([...self::VALID_SETTINGS, Settings::WEBHOOK_ID => 'root-id']);
        $this->systemConfigService->setMultiple([...self::VALID_SETTINGS, Settings::IS_LOCAL_ENVIRONMENT => true], 'sc-local');
        $this->ownWebhooks = new SystemConfigCollection([
            $this->config('1', Settings::WEBHOOK_ID, 'own-id', 'sc-local'),
        ]);

        $this->recordRegistrations();

        $this->helper->checkWebhookAfter([null]);

        static::assertSame([null], $this->registered);
    }

    public function testDoesNotRegisterInheritingSalesChannelsWithoutEffectiveCredentials(): void
    {
        $this->systemConfigService->setMultiple([Settings::WEBHOOK_ID => 'root-id']);
        $this->ownWebhooks = new SystemConfigCollection([
            $this->config('1', Settings::WEBHOOK_ID, 'own-id', 'sc-no-credentials'),
        ]);

        $this->webhookService->expects($this->never())->method('registerWebhook');

        $this->helper->checkWebhookAfter([null]);
    }

    public function testReportsFailuresOfTheInheritingSalesChannels(): void
    {
        $this->systemConfigService->setMultiple([...self::VALID_SETTINGS, Settings::WEBHOOK_ID => 'root-id']);
        $this->systemConfigService->setMultiple(self::OWN_CREDENTIALS, 'sc-1');
        $this->systemConfigService->setMultiple(self::OWN_CREDENTIALS, 'sc-2');
        $this->ownWebhooks = new SystemConfigCollection([
            $this->config('1', Settings::WEBHOOK_ID, 'own-id', 'sc-1'),
            $this->config('2', Settings::WEBHOOK_ID, 'own-id-2', 'sc-2'),
        ]);

        $error = new \RuntimeException('register');
        $this->webhookService->method('registerWebhook')->willThrowException($error);

        static::assertSame([$error, $error, $error], $this->helper->checkWebhookAfter([null]));
    }

    private function recordRegistrations(): void
    {
        $this->webhookService->method('registerWebhook')->willReturnCallback(function (?string $salesChannelId): string {
            $this->registered[] = $salesChannelId;

            return 'registered';
        });
    }

    private function config(string $id, string $key, string $value, string $salesChannelId): SystemConfigEntity
    {
        $config = new SystemConfigEntity();
        $config->setUniqueIdentifier($id);
        $config->setConfigurationKey($key);
        $config->setConfigurationValue($value);
        $config->setSalesChannelId($salesChannelId);

        return $config;
    }
}
