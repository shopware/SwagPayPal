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
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\System\SystemConfig\SystemConfigCollection;
use Shopware\Core\System\SystemConfig\SystemConfigEntity;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;
use Shopware\Core\Test\Stub\SystemConfigService\StaticSystemConfigService;
use Swag\PayPal\Setting\Service\SettingsValidationService;
use Swag\PayPal\Setting\Settings;
use Swag\PayPal\Test\Helper\PayPalLogTrait;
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
        Settings::WEBHOOK_URL_SOURCE,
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

    private StaticSystemConfigService $systemConfigService;

    /**
     * @var StaticEntityRepository<SystemConfigCollection>
     */
    private StaticEntityRepository $systemConfigRepository;

    private WebhookSystemConfigHelper $helper;

    protected function setUp(): void
    {
        $this->helper = new WebhookSystemConfigHelper(
            new NullLogger(),
            $this->webhookService = $this->createMock(WebhookServiceInterface::class),
            $this->systemConfigService = new StaticSystemConfigService(),
            new SettingsValidationService(
                $this->systemConfigService,
                new NullLogger(),
            ),
            $this->systemConfigRepository = new StaticEntityRepository([new SystemConfigCollection()]),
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
            true,
            ['null' => [...self::VALID_SETTINGS, Settings::WEBHOOK_URL_SOURCE => 'app_url']],
            ['null' => [...self::VALID_SETTINGS, Settings::WEBHOOK_URL_SOURCE => 'administration']],
        ];

        yield 'url source unchanged' => [
            false,
            ['null' => [...self::VALID_SETTINGS, Settings::WEBHOOK_URL_SOURCE => 'app_url']],
            ['null' => [...self::VALID_SETTINGS, Settings::WEBHOOK_URL_SOURCE => 'app_url']],
        ];

        yield 'url source of the sales channel changed' => [
            true,
            [self::SALES_CHANNEL_ID => [Settings::WEBHOOK_URL_SOURCE => 'app_url']],
            ['null' => [...self::VALID_SETTINGS, Settings::WEBHOOK_URL_SOURCE => 'administration'], self::SALES_CHANNEL_ID => [...self::OWN_CREDENTIALS, Settings::WEBHOOK_URL_SOURCE => 'administration']],
        ];

        yield 'url source of the sales channel changed to the inherited one' => [
            true,
            [self::SALES_CHANNEL_ID => [Settings::WEBHOOK_URL_SOURCE => null]],
            ['null' => [...self::VALID_SETTINGS, Settings::WEBHOOK_URL_SOURCE => 'administration'], self::SALES_CHANNEL_ID => [...self::OWN_CREDENTIALS, Settings::WEBHOOK_URL_SOURCE => 'app_url']],
        ];

        yield 'url source of the sales channel stays the inherited one' => [
            false,
            [self::SALES_CHANNEL_ID => [Settings::WEBHOOK_URL_SOURCE => null]],
            ['null' => [...self::VALID_SETTINGS, Settings::WEBHOOK_URL_SOURCE => 'administration'], self::SALES_CHANNEL_ID => [...self::OWN_CREDENTIALS, Settings::WEBHOOK_URL_SOURCE => 'administration']],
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
            new SettingsValidationService($this->systemConfigService, new NullLogger()),
            $this->systemConfigRepository,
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

    public function testCheckWebhookAfterRegistersASalesChannelThatOnlyOverridesTheUrlSource(): void
    {
        $this->systemConfigService->setMultiple([...self::VALID_SETTINGS, Settings::WEBHOOK_URL_SOURCE => 'administration']);
        $this->systemConfigService->setMultiple([...self::VALID_SETTINGS, Settings::WEBHOOK_URL_SOURCE => 'app_url'], self::SALES_CHANNEL_ID);

        $this->webhookService
            ->expects($this->once())
            ->method('registerWebhook')
            ->with(self::SALES_CHANNEL_ID);

        static::assertSame([], $this->helper->checkWebhookAfter([self::SALES_CHANNEL_ID]));
    }

    public function testCheckWebhookAfterSkipsASalesChannelWithoutOwnConfiguration(): void
    {
        $this->systemConfigService->setMultiple([...self::VALID_SETTINGS, Settings::WEBHOOK_URL_SOURCE => 'administration']);

        $this->webhookService->expects($this->never())->method('registerWebhook');

        $this->helper->checkWebhookAfter([self::SALES_CHANNEL_ID]);
    }

    public function testCheckWebhookAfterSkipsAnOverridingSalesChannelWithoutEffectiveCredentials(): void
    {
        $this->systemConfigService->setMultiple([Settings::WEBHOOK_URL_SOURCE => 'app_url'], self::SALES_CHANNEL_ID);

        $this->webhookService->expects($this->never())->method('registerWebhook');

        $this->helper->checkWebhookAfter([self::SALES_CHANNEL_ID]);
    }

    public function testRegistersTheSalesChannelsWithAnOwnWebhookWhenTheRootIsProcessed(): void
    {
        $this->systemConfigService->setMultiple([...self::VALID_SETTINGS, Settings::WEBHOOK_ID => 'root-id']);
        $this->systemConfigService->setMultiple(self::OWN_CREDENTIALS, 'sc-moved');
        $this->systemConfigRepository->searches = [new SystemConfigCollection([
            $this->config('1', Settings::WEBHOOK_ID, 'own-id', 'sc-moved'),
            $this->config('4', Settings::WEBHOOK_ID, 'root-id', 'sc-same-id'),
            $this->config('5', Settings::WEBHOOK_ID, '', 'sc-empty-id'),
        ])];

        $this->webhookService->expects($this->never())->method('deregisterWebhook');
        $registered = $this->collectRegistrations();

        static::assertSame([], $this->helper->checkWebhookAfter([null]));
        static::assertSame([null, 'sc-moved'], $registered());
    }

    public function testRegistersASalesChannelWithOwnSourceAndWebhookThatInheritsTheCredentials(): void
    {
        $this->systemConfigService->setMultiple([...self::VALID_SETTINGS, Settings::WEBHOOK_ID => 'root-id', Settings::WEBHOOK_URL_SOURCE => 'administration']);
        $this->systemConfigService->setMultiple([...self::VALID_SETTINGS, Settings::WEBHOOK_URL_SOURCE => 'app_url'], 'sc-own-source');
        $this->systemConfigRepository->searches = [new SystemConfigCollection([
            $this->config('1', Settings::WEBHOOK_ID, 'own-id', 'sc-own-source'),
            $this->config('2', Settings::WEBHOOK_URL_SOURCE, 'app_url', 'sc-own-source'),
        ])];
        $registered = $this->collectRegistrations();

        $this->helper->checkWebhookAfter([null]);

        static::assertSame([null, 'sc-own-source'], $registered());
    }

    public function testRegistersASalesChannelStoringTheRootsUrlSourceAfterTheRootSourceChanged(): void
    {
        $this->systemConfigService->setMultiple([...self::VALID_SETTINGS, Settings::WEBHOOK_URL_SOURCE => 'app_url']);
        $this->systemConfigService->setMultiple([...self::OWN_CREDENTIALS, Settings::WEBHOOK_URL_SOURCE => 'administration'], 'sc-stored-source');
        $this->systemConfigRepository->searches = [new SystemConfigCollection([
            $this->config('1', Settings::WEBHOOK_URL_SOURCE, 'administration', 'sc-stored-source'),
        ])];
        $registered = $this->collectRegistrations();

        $this->helper->checkWebhookAfter([null]);

        static::assertSame([null, 'sc-stored-source'], $registered());
    }

    public function testDoesNotRegisterASalesChannelWhoseStoredUrlSourceStillEqualsTheRoots(): void
    {
        $this->systemConfigService->setMultiple([...self::VALID_SETTINGS, Settings::WEBHOOK_URL_SOURCE => 'administration']);
        $this->systemConfigService->setMultiple([...self::VALID_SETTINGS, Settings::WEBHOOK_URL_SOURCE => 'administration'], 'sc-stored-source');
        $this->systemConfigRepository->searches = [new SystemConfigCollection([
            $this->config('1', Settings::WEBHOOK_URL_SOURCE, 'administration', 'sc-stored-source'),
        ])];
        $registered = $this->collectRegistrations();

        $this->helper->checkWebhookAfter([null]);

        static::assertSame([null], $registered());
    }

    #[DataProvider('provideRootIds')]
    public function testCascadesWhenTheRootIsProcessed(?string $rootId): void
    {
        $this->systemConfigService->setMultiple([...self::VALID_SETTINGS, Settings::WEBHOOK_ID => 'root-id']);
        $this->systemConfigService->setMultiple(self::OWN_CREDENTIALS, 'sc-moved');
        $this->systemConfigRepository->searches = [new SystemConfigCollection([
            $this->config('1', Settings::WEBHOOK_ID, 'own-id', 'sc-moved'),
        ])];
        $registered = $this->collectRegistrations();

        $this->helper->checkWebhookAfter([$rootId]);

        static::assertSame([null, 'sc-moved'], $registered());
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
        $this->systemConfigRepository->searches = [new SystemConfigCollection([
            $this->config('1', Settings::WEBHOOK_ID, 'own-id', 'sc-moved'),
        ])];
        $registered = $this->collectRegistrations();

        $this->helper->checkWebhookAfter([self::SALES_CHANNEL_ID]);

        static::assertSame([self::SALES_CHANNEL_ID], $registered());
    }

    public function testCascadesWithoutAValidRoot(): void
    {
        $this->systemConfigService->setMultiple([Settings::WEBHOOK_ID => 'root-id']);
        $this->systemConfigService->setMultiple(self::VALID_SETTINGS, 'sc-valid');
        $this->systemConfigRepository->searches = [new SystemConfigCollection([
            $this->config('1', Settings::WEBHOOK_ID, 'own-id', 'sc-valid'),
        ])];
        $registered = $this->collectRegistrations();

        $this->helper->checkWebhookAfter([null]);

        static::assertSame(['sc-valid'], $registered());
    }

    public function testDoesNotRegisterInheritingSalesChannelsInALocalEnvironment(): void
    {
        $this->systemConfigService->setMultiple([...self::VALID_SETTINGS, Settings::WEBHOOK_ID => 'root-id']);
        $this->systemConfigService->setMultiple([...self::VALID_SETTINGS, Settings::IS_LOCAL_ENVIRONMENT => true], 'sc-local');
        $this->systemConfigRepository->searches = [new SystemConfigCollection([
            $this->config('1', Settings::WEBHOOK_ID, 'own-id', 'sc-local'),
        ])];

        $registered = $this->collectRegistrations();

        $this->helper->checkWebhookAfter([null]);

        static::assertSame([null], $registered());
    }

    public function testDoesNotRegisterInheritingSalesChannelsWithoutEffectiveCredentials(): void
    {
        $this->systemConfigService->setMultiple([Settings::WEBHOOK_ID => 'root-id']);
        $this->systemConfigRepository->searches = [new SystemConfigCollection([
            $this->config('1', Settings::WEBHOOK_ID, 'own-id', 'sc-no-credentials'),
        ])];

        $this->webhookService->expects($this->never())->method('registerWebhook');

        $this->helper->checkWebhookAfter([null]);
    }

    public function testReportsFailuresOfTheInheritingSalesChannels(): void
    {
        $this->systemConfigService->setMultiple([...self::VALID_SETTINGS, Settings::WEBHOOK_ID => 'root-id']);
        $this->systemConfigService->setMultiple(self::OWN_CREDENTIALS, 'sc-1');
        $this->systemConfigService->setMultiple(self::OWN_CREDENTIALS, 'sc-2');
        $this->systemConfigRepository->searches = [new SystemConfigCollection([
            $this->config('1', Settings::WEBHOOK_ID, 'own-id', 'sc-1'),
            $this->config('2', Settings::WEBHOOK_ID, 'own-id-2', 'sc-2'),
        ])];

        $error = new \RuntimeException('register');
        $this->webhookService->method('registerWebhook')->willThrowException($error);

        static::assertSame([$error, $error, $error], $this->helper->checkWebhookAfter([null]));
    }

    /**
     * @return \Closure(): list<?string>
     */
    private function collectRegistrations(): \Closure
    {
        $registered = [];
        $this->webhookService->method('registerWebhook')->willReturnCallback(static function (?string $salesChannelId) use (&$registered): string {
            $registered[] = $salesChannelId;

            return 'registered';
        });

        return static function () use (&$registered): array {
            return $registered;
        };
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
