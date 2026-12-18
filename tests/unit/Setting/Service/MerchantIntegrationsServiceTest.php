<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Unit\Setting\Service;

use Monolog\Level;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\PayPalSDK\Struct\V1\MerchantIntegrations;
use Shopware\PayPalSDK\Struct\V1\Token;
use Swag\PayPal\RestApi\V1\Resource\MerchantIntegrationsResourceInterface;
use Swag\PayPal\RestApi\V1\Resource\TokenResourceInterface;
use Swag\PayPal\Setting\Exception\PayPalSettingsInvalidException;
use Swag\PayPal\Setting\Service\CredentialsUtil;
use Swag\PayPal\Setting\Service\MerchantIntegrationsService;
use Swag\PayPal\Setting\Service\SdkV6EligibilityServiceInterface;
use Swag\PayPal\Setting\Settings;
use Swag\PayPal\Test\Mock\PayPal\Client\_fixtures\V1\GetResourceMerchantIntegrations;
use Swag\PayPal\Test\Mock\Setting\Service\SystemConfigServiceMock;
use Swag\PayPal\Test\Unit\Util\Log\Stub\PayPalLogRecorder;
use Swag\PayPal\Util\Lifecycle\Method\AbstractMethodData;
use Swag\PayPal\Util\Lifecycle\Method\ACDCMethodData;
use Swag\PayPal\Util\Lifecycle\Method\PayLaterMethodData;
use Swag\PayPal\Util\Lifecycle\Method\PaymentMethodDataRegistry;
use Swag\PayPal\Util\Lifecycle\Method\PayPalMethodData;
use Swag\PayPal\Util\Lifecycle\Method\PUIMethodData;
use Swag\PayPal\Util\Log\LogCode;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(MerchantIntegrationsService::class)]
class MerchantIntegrationsServiceTest extends TestCase
{
    private PayPalLogRecorder $payPalLogs;

    protected function setUp(): void
    {
        $this->payPalLogs = new PayPalLogRecorder();
    }

    public function testGetInformation(): void
    {
        $merchantIntegrationsResource = static::createStub(MerchantIntegrationsResourceInterface::class);
        $merchantIntegrationsResource->method('get')->willReturn((new MerchantIntegrations())->assign(GetResourceMerchantIntegrations::get()));
        $sdkV6EligibilityService = static::createStub(SdkV6EligibilityServiceInterface::class);
        $sdkV6EligibilityService->method('isEligible')->willReturn(true);

        $merchantIntegrationService = $this->createMerchantIntegrationService(
            SystemConfigServiceMock::createWithCredentials(),
            $merchantIntegrationsResource,
            static::createStub(TokenResourceInterface::class),
            $sdkV6EligibilityService,
        );
        $information = $merchantIntegrationService->getMerchantInformation(Context::createDefaultContext());

        $integrations = $information->getMerchantIntegrations();
        static::assertNotNull($integrations);
        static::assertSame(GetResourceMerchantIntegrations::LEGAL_NAME, $integrations->getLegalName());

        $capabilities = $information->getCapabilities();
        static::assertSame(AbstractMethodData::CAPABILITY_INELIGIBLE, $capabilities['pui']);
        static::assertSame(AbstractMethodData::CAPABILITY_ACTIVE, $capabilities['paypal']);
        static::assertSame(AbstractMethodData::CAPABILITY_ACTIVE, $capabilities['paylater']);
        static::assertSame(AbstractMethodData::CAPABILITY_ACTIVE, $capabilities['acdc']);

        static::assertTrue($information->getSdkV6Eligible());
    }

    public function testGetInformationWithoutCredentials(): void
    {
        $settingsInvalid = new PayPalSettingsInvalidException(Settings::CLIENT_ID);
        $merchantIntegrationsResource = static::createStub(MerchantIntegrationsResourceInterface::class);
        $merchantIntegrationsResource->method('get')->willThrowException($settingsInvalid);
        $tokenResource = static::createStub(TokenResourceInterface::class);
        $tokenResource->method('getToken')->willThrowException($settingsInvalid);
        $sdkV6EligibilityService = static::createStub(SdkV6EligibilityServiceInterface::class);
        $sdkV6EligibilityService->method('isEligible')->willReturn(null);

        $merchantIntegrationService = $this->createMerchantIntegrationService(
            SystemConfigServiceMock::createWithCredentials(),
            $merchantIntegrationsResource,
            $tokenResource,
            $sdkV6EligibilityService,
            $this->payPalLogs->createLogger(),
        );
        $information = $merchantIntegrationService->getMerchantInformation(Context::createDefaultContext());

        $capabilities = $information->getCapabilities();
        static::assertSame(AbstractMethodData::CAPABILITY_INACTIVE, $capabilities['pui']);
        static::assertSame(AbstractMethodData::CAPABILITY_INACTIVE, $capabilities['paypal']);
        static::assertSame(AbstractMethodData::CAPABILITY_INACTIVE, $capabilities['paylater']);
        static::assertSame(AbstractMethodData::CAPABILITY_INACTIVE, $capabilities['acdc']);

        static::assertNull($information->getMerchantIntegrations());
        static::assertNull($information->getSdkV6Eligible());

        $this->payPalLogs->assertLogged(LogCode::SETTINGS_MERCHANT_INTEGRATIONS_UNAVAILABLE, Level::Warning);
    }

    public function testGetInformationWithoutMerchantId(): void
    {
        $merchantIntegrationsResource = $this->createMock(MerchantIntegrationsResourceInterface::class);
        $merchantIntegrationsResource->expects($this->never())->method('get');
        $tokenResource = static::createStub(TokenResourceInterface::class);
        $tokenResource->method('getToken')->willReturn(new Token());

        $merchantIntegrationService = $this->createMerchantIntegrationService(
            SystemConfigServiceMock::createWithCredentials([Settings::MERCHANT_PAYER_ID => null]),
            $merchantIntegrationsResource,
            $tokenResource,
            static::createStub(SdkV6EligibilityServiceInterface::class),
        );
        $information = $merchantIntegrationService->getMerchantInformation(Context::createDefaultContext());

        $capabilities = $information->getCapabilities();
        static::assertSame(AbstractMethodData::CAPABILITY_INACTIVE, $capabilities['pui']);
        static::assertSame(AbstractMethodData::CAPABILITY_ACTIVE, $capabilities['paypal']);
        static::assertSame(AbstractMethodData::CAPABILITY_ACTIVE, $capabilities['paylater']);
        static::assertSame(AbstractMethodData::CAPABILITY_INACTIVE, $capabilities['acdc']);

        static::assertNull($information->getMerchantIntegrations());
    }

    private function createMerchantIntegrationService(
        SystemConfigServiceMock $systemConfigService,
        MerchantIntegrationsResourceInterface $merchantIntegrationsResource,
        TokenResourceInterface $tokenResource,
        SdkV6EligibilityServiceInterface $sdkV6EligibilityService,
        LoggerInterface $logger = new NullLogger(),
    ): MerchantIntegrationsService {
        $container = $this->createMock(ContainerInterface::class);

        $dataRegistry = $this->createMock(PaymentMethodDataRegistry::class);
        $dataRegistry
            ->expects($this->once())
            ->method('getPaymentMethods')
            ->willReturn([
                new ACDCMethodData($container),
                new PUIMethodData($container),
                new PayPalMethodData($container),
                new PayLaterMethodData($container),
            ]);

        $dataRegistry
            ->expects($this->exactly(4))
            ->method('getEntityIdFromData')
            ->willReturnCallback(static function (AbstractMethodData $methodData) {
                if ($methodData instanceof ACDCMethodData) {
                    return 'acdc';
                }
                if ($methodData instanceof PUIMethodData) {
                    return 'pui';
                }
                if ($methodData instanceof PayLaterMethodData) {
                    return 'paylater';
                }
                if ($methodData instanceof PayPalMethodData) {
                    return 'paypal';
                }

                throw new \RuntimeException('Invalid method data');
            });

        return new MerchantIntegrationsService(
            $merchantIntegrationsResource,
            $tokenResource,
            new CredentialsUtil($systemConfigService),
            $dataRegistry,
            $sdkV6EligibilityService,
            $logger,
        );
    }
}
