<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Unit\Setting\Service;

use Monolog\Level;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Shopware\Core\Test\TestDefaults;
use Swag\PayPal\Setting\Service\ApiCredentialService;
use Swag\PayPal\Setting\Service\SdkV6EligibilityService;
use Swag\PayPal\Setting\Service\SettingsSaver;
use Swag\PayPal\Setting\Settings;
use Swag\PayPal\Test\Unit\Util\Log\PayPalLogTrait;
use Swag\PayPal\Util\Log\Log;
use Swag\PayPal\Util\Log\LogCode;
use Swag\PayPal\Webhook\Registration\WebhookSystemConfigHelper;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(SettingsSaver::class)]
class SettingsSaverTest extends TestCase
{
    use PayPalLogTrait;

    private const VALID_LIVE_CREDENTIALS_1 = [
        Settings::CLIENT_ID => 'valid-client-id-1',
        Settings::CLIENT_SECRET => 'valid-client-secret-1',
        Settings::MERCHANT_PAYER_ID => 'valid-merchant-id-1',
    ];

    private const VALID_SANDBOX_CREDENTIALS_1 = [
        Settings::CLIENT_ID_SANDBOX => 'valid-client-id-sandbox-1',
        Settings::CLIENT_SECRET_SANDBOX => 'valid-client-secret-sandbox-1',
        Settings::MERCHANT_PAYER_ID_SANDBOX => 'valid-merchant-id-sandbox-1',
    ];

    private const VALID_LIVE_CREDENTIALS_2 = [
        Settings::CLIENT_ID => 'valid-client-id-2',
        Settings::CLIENT_SECRET => 'valid-client-secret-2',
        Settings::MERCHANT_PAYER_ID => 'valid-merchant-id-2',
    ];

    private const VALID_SANDBOX_CREDENTIALS_2 = [
        Settings::CLIENT_ID_SANDBOX => 'valid-client-id-sandbox-2',
        Settings::CLIENT_SECRET_SANDBOX => 'valid-client-secret-sandbox-2',
        Settings::MERCHANT_PAYER_ID_SANDBOX => 'valid-merchant-id-sandbox-2',
    ];

    private SystemConfigService&MockObject $systemConfigService;

    private ApiCredentialService&MockObject $apiCredentialService;

    private WebhookSystemConfigHelper&MockObject $webhookSystemConfigHelper;

    private SdkV6EligibilityService&MockObject $sdkV6EligibilityService;

    private SettingsSaver $settingsSaver;

    protected function setUp(): void
    {
        $this->systemConfigService = $this->createMock(SystemConfigService::class);
        $this->apiCredentialService = $this->createMock(ApiCredentialService::class);
        $this->webhookSystemConfigHelper = $this->createMock(WebhookSystemConfigHelper::class);
        $this->sdkV6EligibilityService = $this->createMock(SdkV6EligibilityService::class);

        $this->settingsSaver = new SettingsSaver(
            $this->systemConfigService,
            $this->apiCredentialService,
            $this->webhookSystemConfigHelper,
            $this->sdkV6EligibilityService,
            new NullLogger(),
        );
    }

    /**
     * @param array<string, mixed> $newSettings
     * @param array<string, array<string, mixed>> $oldSettings
     */
    #[DataProvider('saveDataProvider')]
    public function testSaveReportsWhichCredentialsChangedAndAreValid(
        array $newSettings,
        array $oldSettings,
        ?string $salesChannelId,
        bool $liveChanged,
        ?bool $liveValid,
        bool $sandboxChanged,
        ?bool $sandboxValid,
    ): void {
        $this->webhookSystemConfigHelper
            ->expects($this->exactly((int) ($liveValid || $sandboxValid)))
            ->method('checkWebhookBefore')
            ->with([($salesChannelId ?? '') => $newSettings])
            ->willReturn([]);

        $this->webhookSystemConfigHelper
            ->expects($liveValid || $sandboxValid ? $this->once() : $this->never())
            ->method('checkWebhookAfter')
            ->with([$salesChannelId ?? ''])
            ->willReturn([]);

        $this->systemConfigService
            ->expects($this->atLeast(6))
            ->method('get')
            ->willReturnCallback(static function (string $key, ?string $salesChannelId) use ($oldSettings) {
                return $oldSettings[$salesChannelId ?? ''][$key] ?? null;
            });

        $this->systemConfigService
            ->method('getString')
            ->willReturnCallback(static function (string $key, ?string $salesChannelId) use ($oldSettings): string {
                return (string) ($oldSettings[$salesChannelId ?? ''][$key] ?? '');
            });

        $this->systemConfigService
            ->expects($this->once())
            ->method('setMultiple')
            ->with($newSettings, $salesChannelId);

        $this->apiCredentialService
            ->expects($this->exactly((int) $liveChanged + (int) $sandboxChanged))
            ->method('testApiCredentials')
            ->willReturnCallback(static function (string $clientId, string $clientSecret, bool $sandbox, string $merchantId) use ($liveValid, $sandboxValid) {
                $validExpected = $sandbox ? $sandboxValid : $liveValid;
                $credentialsValid = \str_contains($clientId, 'valid')
                    && \str_contains($clientSecret, 'valid')
                    && \str_contains($merchantId, 'valid');

                return $validExpected && $credentialsValid;
            });

        $information = $this->settingsSaver->save($newSettings, $salesChannelId);

        static::assertSame(
            $liveChanged,
            $information->getLiveCredentialsChanged(),
            'Expected live credentials to be ' . ($liveChanged ? 'changed' : 'not changed'),
        );
        static::assertSame(
            $liveValid,
            $information->getLiveCredentialsValid(),
            'Expected live credentials to be ' . ($liveValid ? 'valid' : 'invalid'),
        );
        static::assertSame(
            $sandboxChanged,
            $information->getSandboxCredentialsChanged(),
            'Expected sandbox credentials to be ' . ($sandboxChanged ? 'changed' : 'not changed'),
        );
        static::assertSame(
            $sandboxValid,
            $information->getSandboxCredentialsValid(),
            'Expected sandbox credentials to be ' . ($sandboxValid ? 'valid' : 'invalid'),
        );
    }

    public static function saveDataProvider(): \Generator
    {
        yield 'save simple settings' => [
            'newSettings' => [Settings::BRAND_NAME => 'testBrandName'],
            'oldSettings' => ['' => []],
            'salesChannelId' => null,
            'liveChanged' => false,
            'liveValid' => null,
            'sandboxChanged' => false,
            'sandboxValid' => null,
        ];

        yield 'added live credentials' => [
            'newSettings' => self::VALID_LIVE_CREDENTIALS_1,
            'oldSettings' => ['' => []],
            'salesChannelId' => null,
            'liveChanged' => true,
            'liveValid' => true,
            'sandboxChanged' => false,
            'sandboxValid' => null,
        ];

        yield 'added sandbox credentials' => [
            'newSettings' => self::VALID_SANDBOX_CREDENTIALS_1,
            'oldSettings' => ['' => []],
            'salesChannelId' => null,
            'liveChanged' => false,
            'liveValid' => null,
            'sandboxChanged' => true,
            'sandboxValid' => true,
        ];

        yield 'added live + sandbox credentials' => [
            'newSettings' => [
                ...self::VALID_LIVE_CREDENTIALS_1,
                ...self::VALID_SANDBOX_CREDENTIALS_1,
            ],
            'oldSettings' => ['' => []],
            'salesChannelId' => null,
            'liveChanged' => true,
            'liveValid' => true,
            'sandboxChanged' => true,
            'sandboxValid' => true,
        ];

        yield 'changed live credentials' => [
            'newSettings' => [
                ...self::VALID_LIVE_CREDENTIALS_2,
                ...self::VALID_SANDBOX_CREDENTIALS_1,
            ],
            'oldSettings' => ['' => [
                ...self::VALID_LIVE_CREDENTIALS_1,
                ...self::VALID_SANDBOX_CREDENTIALS_1,
            ]],
            'salesChannelId' => null,
            'liveChanged' => true,
            'liveValid' => true,
            'sandboxChanged' => false,
            'sandboxValid' => null,
        ];

        yield 'changed sandbox credentials' => [
            'newSettings' => [
                ...self::VALID_LIVE_CREDENTIALS_1,
                ...self::VALID_SANDBOX_CREDENTIALS_2,
            ],
            'oldSettings' => ['' => [
                ...self::VALID_LIVE_CREDENTIALS_1,
                ...self::VALID_SANDBOX_CREDENTIALS_1,
            ]],
            'salesChannelId' => null,
            'liveChanged' => false,
            'liveValid' => null,
            'sandboxChanged' => true,
            'sandboxValid' => true,
        ];

        yield 'changed live + sandbox credentials' => [
            'newSettings' => [
                ...self::VALID_LIVE_CREDENTIALS_1,
                ...self::VALID_SANDBOX_CREDENTIALS_1,
            ],
            'oldSettings' => ['' => [
                ...self::VALID_LIVE_CREDENTIALS_2,
                ...self::VALID_SANDBOX_CREDENTIALS_2,
            ]],
            'salesChannelId' => null,
            'liveChanged' => true,
            'liveValid' => true,
            'sandboxChanged' => true,
            'sandboxValid' => true,
        ];

        yield 'changed live credentials to be invalid' => [
            'newSettings' => [
                ...self::VALID_LIVE_CREDENTIALS_1,
                ...self::VALID_SANDBOX_CREDENTIALS_1,
                Settings::CLIENT_ID => null,
            ],
            'oldSettings' => ['' => [
                ...self::VALID_LIVE_CREDENTIALS_1,
                ...self::VALID_SANDBOX_CREDENTIALS_1,
            ]],
            'salesChannelId' => null,
            'liveChanged' => true,
            'liveValid' => false,
            'sandboxChanged' => false,
            'sandboxValid' => null,
        ];

        yield 'changed sandbox credentials to be invalid' => [
            'newSettings' => [
                ...self::VALID_LIVE_CREDENTIALS_1,
                ...self::VALID_SANDBOX_CREDENTIALS_1,
                Settings::CLIENT_ID_SANDBOX => null,
            ],
            'oldSettings' => ['' => [
                ...self::VALID_LIVE_CREDENTIALS_1,
                ...self::VALID_SANDBOX_CREDENTIALS_1,
            ]],
            'salesChannelId' => null,
            'liveChanged' => false,
            'liveValid' => null,
            'sandboxChanged' => true,
            'sandboxValid' => false,
        ];

        yield 'changed live + sandbox credentials to be invalid' => [
            'newSettings' => [
                ...self::VALID_LIVE_CREDENTIALS_1,
                ...self::VALID_SANDBOX_CREDENTIALS_1,
                Settings::CLIENT_ID => null,
                Settings::CLIENT_ID_SANDBOX => null,
            ],
            'oldSettings' => ['' => [
                ...self::VALID_LIVE_CREDENTIALS_1,
                ...self::VALID_SANDBOX_CREDENTIALS_1,
            ]],
            'salesChannelId' => null,
            'liveChanged' => true,
            'liveValid' => false,
            'sandboxChanged' => true,
            'sandboxValid' => false,
        ];

        yield 'added partial live credentials will inherit' => [
            'newSettings' => [
                Settings::CLIENT_ID => 'valid-client-id',
            ],
            'oldSettings' => ['' => [
                ...self::VALID_LIVE_CREDENTIALS_1,
                Settings::CLIENT_ID => null,
            ]],
            'salesChannelId' => 'sales-channel-id',
            'liveChanged' => true,
            'liveValid' => true,
            'sandboxChanged' => false,
            'sandboxValid' => null,
        ];

        yield 'added partial sandbox credentials will inherit' => [
            'newSettings' => [
                Settings::CLIENT_ID_SANDBOX => 'valid-client-id-sandbox',
            ],
            'oldSettings' => ['' => [
                ...self::VALID_SANDBOX_CREDENTIALS_1,
                Settings::CLIENT_ID_SANDBOX => null,
            ]],
            'salesChannelId' => 'sales-channel-id',
            'liveChanged' => false,
            'liveValid' => null,
            'sandboxChanged' => true,
            'sandboxValid' => true,
        ];

        yield 'added partial live + sandbox credentials will inherit' => [
            'newSettings' => [
                Settings::CLIENT_ID => 'valid-client-id',
                Settings::CLIENT_ID_SANDBOX => 'valid-client-id-sandbox',
            ],
            'oldSettings' => ['' => [
                ...self::VALID_LIVE_CREDENTIALS_1,
                ...self::VALID_SANDBOX_CREDENTIALS_1,
                Settings::CLIENT_ID => null,
                Settings::CLIENT_ID_SANDBOX => null,
            ]],
            'salesChannelId' => 'sales-channel-id',
            'liveChanged' => true,
            'liveValid' => true,
            'sandboxChanged' => true,
            'sandboxValid' => true,
        ];

        yield 'added partial invalid live + sandbox credentials will inherit' => [
            'newSettings' => [
                Settings::CLIENT_ID => 'incorrect',
                Settings::CLIENT_ID_SANDBOX => 'incorrect',
            ],
            'oldSettings' => ['' => [
                ...self::VALID_LIVE_CREDENTIALS_1,
                ...self::VALID_SANDBOX_CREDENTIALS_1,
            ]],
            'salesChannelId' => 'sales-channel-id',
            'liveChanged' => true,
            'liveValid' => false,
            'sandboxChanged' => true,
            'sandboxValid' => false,
        ];
    }

    /**
     * @param array<string, mixed> $newSettings
     * @param list<string> $expectedErrors
     */
    #[DataProvider('sandboxWebhookErrorProvider')]
    public function testEverySaveChecksTheSandboxWebhook(array $newSettings, array $expectedErrors): void
    {
        $this->apiCredentialService->method('testApiCredentials')->willReturn(true);
        $this->webhookSystemConfigHelper
            ->expects($this->once())
            ->method('checkSandboxWebhook')
            ->with(TestDefaults::SALES_CHANNEL)
            ->willReturn([new \RuntimeException('PayPal is unreachable')]);

        $information = $this->settingsSaver->save($newSettings, TestDefaults::SALES_CHANNEL);

        static::assertSame($expectedErrors, $information->getWebhookErrors());
    }

    /**
     * @return iterable<string, array{array<string, mixed>, list<string>}>
     */
    public static function sandboxWebhookErrorProvider(): iterable
    {
        // the helper logs it, a warning would read like a problem with live payments
        yield 'other settings' => [[Settings::BRAND_NAME => 'Shop'], []];
        yield 'new live account' => [self::VALID_LIVE_CREDENTIALS_1, []];
        yield 'new sandbox account' => [self::VALID_SANDBOX_CREDENTIALS_1, ['PayPal is unreachable']];
    }

    public function testSaveKeepsTheStoredWebhooks(): void
    {
        $this->systemConfigService->expects($this->once())->method('setMultiple')->with([Settings::BRAND_NAME => 'Shop'], null);

        // the settings page still has the webhooks an earlier save replaced
        $this->settingsSaver->save([
            Settings::BRAND_NAME => 'Shop',
            Settings::WEBHOOK_ID => 'old-webhook-id',
            Settings::WEBHOOK_EXECUTE_TOKEN => 'old-token',
            Settings::WEBHOOK_ID_SANDBOX => 'old-sandbox-webhook-id',
            Settings::WEBHOOK_EXECUTE_TOKEN_SANDBOX => 'old-sandbox-token',
        ]);
    }

    public function testSaveReturnsTheWebhookErrorsFromBeforeAndAfterTheSave(): void
    {
        $salesChannelId = null;
        $newSettings = self::VALID_LIVE_CREDENTIALS_1;
        $errorsBefore = [new \RuntimeException('error-before')];
        $errorsAfter = [new \RuntimeException('error-after')];

        $this->webhookSystemConfigHelper
            ->expects($this->once())
            ->method('checkWebhookBefore')
            ->with(['' => $newSettings])
            ->willReturn($errorsBefore);

        $this->webhookSystemConfigHelper
            ->expects($this->once())
            ->method('checkWebhookAfter')
            ->with([''])
            ->willReturn($errorsAfter);

        $this->systemConfigService
            ->method('get')
            ->willReturn(null);

        $this->systemConfigService
            ->expects($this->once())
            ->method('setMultiple')
            ->with($newSettings, $salesChannelId);

        $this->apiCredentialService
            ->expects($this->once())
            ->method('testApiCredentials')
            ->willReturn(true);

        $information = $this->settingsSaver->save($newSettings, $salesChannelId);

        static::assertTrue($information->getLiveCredentialsChanged());
        static::assertTrue($information->getLiveCredentialsValid());
        static::assertEquals(['error-before', 'error-after'], $information->getWebhookErrors());
    }

    public function testApiCredentialsValidationError(): void
    {
        $salesChannelId = null;
        $newSettings = self::VALID_LIVE_CREDENTIALS_1;

        $this->webhookSystemConfigHelper
            ->expects($this->never())
            ->method('checkWebhookBefore')
            ->with(['' => $newSettings])
            ->willReturn([]);

        $this->webhookSystemConfigHelper
            ->expects($this->never())
            ->method('checkWebhookAfter')
            ->with([''])
            ->willReturn([]);

        $this->systemConfigService
            ->method('get')
            ->willReturn(null);

        $this->systemConfigService
            ->expects($this->once())
            ->method('setMultiple')
            ->with($newSettings, $salesChannelId);

        $this->apiCredentialService
            ->expects($this->once())
            ->method('testApiCredentials')
            ->willThrowException(new \RuntimeException('error'));

        $saver = new SettingsSaver(
            $this->systemConfigService,
            $this->apiCredentialService,
            $this->webhookSystemConfigHelper,
            $this->sdkV6EligibilityService,
            $this->createPayPalLogger(),
        );
        $information = $saver->save($newSettings, $salesChannelId);

        static::assertTrue($information->getLiveCredentialsChanged());
        static::assertFalse($information->getLiveCredentialsValid());
        $this->assertPayPalLogged(LogCode::SETTINGS_CREDENTIALS_UNVERIFIED, Level::Warning, [Log::SANDBOX => false]);
    }

    public function testSdkV6StaysEnabledWhenItIsActivatedInThePayPalAccount(): void
    {
        $this->systemConfigService->method('get')->willReturn(null);
        $this->systemConfigService->method('getBool')->willReturn(true);

        $this->sdkV6EligibilityService
            ->expects($this->once())
            ->method('isEligible')
            ->with('sales-channel-id')
            ->willReturn(true);

        $this->systemConfigService->expects($this->never())->method('set');
        $this->systemConfigService->expects($this->never())->method('delete');

        $this->settingsSaver->save([Settings::SDK_V6_ENABLED => true], 'sales-channel-id');
    }

    #[DataProvider('falsySdkV6EligibilityProvider')]
    public function testSdkV6IsDisabledOnTheRootConfiguration(?bool $eligible): void
    {
        $this->systemConfigService->method('get')->willReturn(null);
        $this->systemConfigService->method('getBool')->willReturn(true);
        $this->sdkV6EligibilityService->method('isEligible')->willReturn($eligible);

        // every other setting was saved before, only the guarded one is corrected
        $this->systemConfigService
            ->expects($this->once())
            ->method('setMultiple')
            ->with([
                Settings::SDK_V6_ENABLED => true,
                Settings::BRAND_NAME => 'testBrandName',
            ], null);

        $this->systemConfigService
            ->expects($this->once())
            ->method('set')
            ->with(Settings::SDK_V6_ENABLED, false);

        $this->settingsSaver->save([
            Settings::SDK_V6_ENABLED => true,
            Settings::BRAND_NAME => 'testBrandName',
        ], null);
    }

    #[DataProvider('falsySdkV6EligibilityProvider')]
    public function testSdkV6LosesItsOverrideOnASalesChannel(?bool $eligible): void
    {
        $this->systemConfigService->method('get')->willReturn(null);
        $this->systemConfigService->method('getBool')->willReturn(true);
        $this->sdkV6EligibilityService->method('isEligible')->willReturn($eligible);

        // the sales channel falls back to the root configuration instead of carrying an override
        $this->systemConfigService
            ->expects($this->once())
            ->method('delete')
            ->with(Settings::SDK_V6_ENABLED, 'sales-channel-id');

        $this->systemConfigService->expects($this->never())->method('set');

        $this->settingsSaver->save([Settings::SDK_V6_ENABLED => true], 'sales-channel-id');
    }

    public static function falsySdkV6EligibilityProvider(): \Generator
    {
        yield 'the PayPal account has not activated it' => ['eligible' => false];

        yield 'the eligibility could not be determined' => ['eligible' => null];
    }

    public function testSdkV6EligibilityIsCheckedAgainstTheCredentialsThatWereJustSaved(): void
    {
        $this->systemConfigService->method('get')->willReturn(null);
        $this->systemConfigService->method('getBool')->willReturn(true);
        $this->sdkV6EligibilityService->method('isEligible')->willReturn(true);

        $saveOrder = [];
        $this->systemConfigService
            ->method('setMultiple')
            ->willReturnCallback(static function () use (&$saveOrder): void {
                $saveOrder[] = 'setMultiple';
            });
        $this->sdkV6EligibilityService
            ->method('isEligible')
            ->willReturnCallback(static function () use (&$saveOrder): bool {
                $saveOrder[] = 'isEligible';

                return true;
            });

        $this->settingsSaver->save([
            Settings::SDK_V6_ENABLED => true,
            ...self::VALID_LIVE_CREDENTIALS_1,
        ], null);

        static::assertSame(['setMultiple', 'isEligible'], $saveOrder);
    }

    public function testSdkV6EligibilityIsNotCheckedWhenItEndsUpDisabled(): void
    {
        $this->systemConfigService->method('get')->willReturn(null);
        $this->systemConfigService->method('getBool')->willReturn(false);

        $this->sdkV6EligibilityService->expects($this->never())->method('isEligible');
        $this->systemConfigService->expects($this->never())->method('set');
        $this->systemConfigService->expects($this->never())->method('delete');

        $this->settingsSaver->save([Settings::SDK_V6_ENABLED => false], 'sales-channel-id');
    }

    public function testSdkV6IsGuardedForASalesChannelThatOnlyInheritsIt(): void
    {
        $this->systemConfigService->method('get')->willReturn(null);
        // the sales channel has no value of its own, the root configuration enables it
        $this->systemConfigService
            ->method('getBool')
            ->willReturnCallback(static fn (string $key) => $key === Settings::SDK_V6_ENABLED);

        $this->sdkV6EligibilityService
            ->expects($this->once())
            ->method('isEligible')
            ->with('sales-channel-id')
            ->willReturn(false);

        $this->systemConfigService
            ->expects($this->once())
            ->method('delete')
            ->with(Settings::SDK_V6_ENABLED, 'sales-channel-id');

        $this->settingsSaver->save([Settings::BRAND_NAME => 'testBrandName'], 'sales-channel-id');
    }

    public function testSaveLogsChangedKeysWithoutValues(): void
    {
        $stored = [
            Settings::BRAND_NAME => 'old-brand-secret-value',
            Settings::INTENT => 'sale',
        ];
        $this->systemConfigService->method('get')->willReturnCallback(static fn (string $key) => $stored[$key] ?? null);
        $this->systemConfigService->method('getBool')->willReturnCallback(static fn (string $key) => $key === Settings::SANDBOX);

        $saver = new SettingsSaver(
            $this->systemConfigService,
            $this->apiCredentialService,
            $this->webhookSystemConfigHelper,
            $this->sdkV6EligibilityService,
            $this->createPayPalLogger(),
        );

        $saver->save([
            Settings::BRAND_NAME => 'new-brand-secret-value',
            Settings::INTENT => 'sale',
        ], 'sales-channel-id');

        $record = $this->assertPayPalLogged(
            LogCode::SETTINGS_SAVED,
            Level::Info,
            [
                Log::CHANGED_KEYS => 'brandName',
                Log::SALES_CHANNEL_ID => 'sales-channel-id',
                Log::SANDBOX => true,
            ],
            'Saved the PayPal settings, changed: {changedKeys}',
        );
        static::assertStringNotContainsString('secret-value', \json_encode($record->context, \JSON_THROW_ON_ERROR));
    }

    public function testSaveTreatsInheritedValuesAsChangedOnlyIfTheSalesChannelHadItsOwnValue(): void
    {
        // the sales channel inherits the brand name, but has its own intent
        $this->systemConfigService->method('get')->willReturnCallback(static fn (string $key, ?string $salesChannelId = null) => match ($key) {
            Settings::BRAND_NAME => 'global-brand',
            Settings::INTENT => $salesChannelId === null ? 'CAPTURE' : 'AUTHORIZE',
            default => null,
        });

        $saver = new SettingsSaver(
            $this->systemConfigService,
            $this->apiCredentialService,
            $this->webhookSystemConfigHelper,
            $this->sdkV6EligibilityService,
            $this->createPayPalLogger(),
        );

        // the Administration sends null for every inherited value
        $saver->save([Settings::BRAND_NAME => null, Settings::INTENT => null], 'sales-channel-id');

        $this->assertPayPalLogged(LogCode::SETTINGS_SAVED, Level::Info, [Log::CHANGED_KEYS => 'intent']);
    }

    public function testSaveLogsNothingWithoutChanges(): void
    {
        $this->systemConfigService->method('get')->willReturnCallback(static fn (string $key) => $key === Settings::BRAND_NAME ? 'brand' : null);

        $saver = new SettingsSaver(
            $this->systemConfigService,
            $this->apiCredentialService,
            $this->webhookSystemConfigHelper,
            $this->sdkV6EligibilityService,
            $this->createPayPalLogger(),
        );

        $saver->save([Settings::BRAND_NAME => 'brand']);

        static::assertSame([], $this->getPayPalLogRecords());
    }

    public function testSaveChecksTheWebhookForAChangedUrlSource(): void
    {
        $this->systemConfigService->method('get')->willReturnCallback(static fn (string $key) => $key === Settings::WEBHOOK_URL_SOURCE ? 'administration' : null);

        $this->webhookSystemConfigHelper->method('checkWebhookBefore')->willReturn([]);
        $this->webhookSystemConfigHelper->expects($this->once())->method('checkWebhookAfter')->with([''])->willReturn([new \RuntimeException('failed')]);

        $information = $this->settingsSaver->save([Settings::WEBHOOK_URL_SOURCE => 'app_url']);

        static::assertSame(['failed'], $information->getWebhookErrors());
    }

    public function testSaveDoesNotCheckTheWebhookForAnUnchangedUrlSource(): void
    {
        $this->systemConfigService->method('get')->willReturnCallback(static fn (string $key) => $key === Settings::WEBHOOK_URL_SOURCE ? 'app_url' : null);

        $this->webhookSystemConfigHelper->expects($this->never())->method('checkWebhookBefore');
        $this->webhookSystemConfigHelper->expects($this->never())->method('checkWebhookAfter');

        $this->settingsSaver->save([Settings::WEBHOOK_URL_SOURCE => 'app_url']);
    }

    public function testSaveDoesNotCheckTheWebhookForTheUrlSourceOfASalesChannel(): void
    {
        $this->systemConfigService->method('get')->willReturnCallback(static fn (string $key) => $key === Settings::WEBHOOK_URL_SOURCE ? 'administration' : null);

        $this->webhookSystemConfigHelper->expects($this->never())->method('checkWebhookBefore');
        $this->webhookSystemConfigHelper->expects($this->never())->method('checkWebhookAfter');

        $this->settingsSaver->save([Settings::WEBHOOK_URL_SOURCE => 'app_url'], 'sales-channel-id');
    }
}
