<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Setting\Service;

use Monolog\Level;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Swag\PayPal\Checkout\TestMode\TestModeScope;
use Swag\PayPal\RestApi\ApiContextFactory;
use Swag\PayPal\RestApi\V1\Resource\MerchantIntegrationsResource;
use Swag\PayPal\RestApi\V1\Resource\TokenResource;
use Swag\PayPal\Setting\Service\CredentialsUtil;
use Swag\PayPal\Setting\Service\MerchantIntegrationsService;
use Swag\PayPal\Setting\Service\SandboxCredentialsCheck;
use Swag\PayPal\Setting\Service\SdkV6EligibilityService;
use Swag\PayPal\Setting\Service\SettingsValidationService;
use Swag\PayPal\Setting\Settings;
use Swag\PayPal\Test\Helper\PayPalLogTrait;
use Swag\PayPal\Test\Mock\PayPal\Client\_fixtures\V1\GetResourceMerchantIntegrations;
use Swag\PayPal\Test\Mock\PayPalSDK\GatewayTestBehaviour;
use Swag\PayPal\Test\Mock\Setting\Service\SystemConfigServiceMock;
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
class MerchantIntegrationsServiceTest extends TestCase
{
    use GatewayTestBehaviour;
    use PayPalLogTrait;

    private SystemConfigServiceMock $systemConfigService;

    public function testGetInformation(): void
    {
        $merchantIntegrationService = $this->createMerchantIntegrationService();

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
        $merchantIntegrationService = $this->createMerchantIntegrationService($this->createPayPalLogger());
        $this->systemConfigService->set(Settings::CLIENT_ID, null);
        $this->systemConfigService->set(Settings::CLIENT_SECRET, null);

        $information = $merchantIntegrationService->getMerchantInformation(Context::createDefaultContext());

        $capabilities = $information->getCapabilities();
        static::assertSame(AbstractMethodData::CAPABILITY_INACTIVE, $capabilities['pui']);
        static::assertSame(AbstractMethodData::CAPABILITY_INACTIVE, $capabilities['paypal']);
        static::assertSame(AbstractMethodData::CAPABILITY_INACTIVE, $capabilities['paylater']);
        static::assertSame(AbstractMethodData::CAPABILITY_INACTIVE, $capabilities['acdc']);

        $integrations = $information->getMerchantIntegrations();
        static::assertNull($integrations);

        // without credentials no client token can be requested, so the eligibility stays unknown
        static::assertNull($information->getSdkV6Eligible());

        $this->assertPayPalLogged(LogCode::SETTINGS_MERCHANT_INTEGRATIONS_UNAVAILABLE, Level::Warning);
    }

    public function testGetInformationWithoutMerchantId(): void
    {
        $merchantIntegrationService = $this->createMerchantIntegrationService();
        $this->systemConfigService->set(Settings::MERCHANT_PAYER_ID, null);

        $information = $merchantIntegrationService->getMerchantInformation(Context::createDefaultContext());

        $capabilities = $information->getCapabilities();
        static::assertSame(AbstractMethodData::CAPABILITY_INACTIVE, $capabilities['pui']);
        static::assertSame(AbstractMethodData::CAPABILITY_ACTIVE, $capabilities['paypal']);
        static::assertSame(AbstractMethodData::CAPABILITY_ACTIVE, $capabilities['paylater']);
        static::assertSame(AbstractMethodData::CAPABILITY_INACTIVE, $capabilities['acdc']);

        $integrations = $information->getMerchantIntegrations();
        static::assertNull($integrations);
    }

    private function createMerchantIntegrationService(LoggerInterface $logger = new NullLogger()): MerchantIntegrationsService
    {
        $this->systemConfigService = SystemConfigServiceMock::createWithCredentials();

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

        $apiContextFactory = new ApiContextFactory(
            new SettingsValidationService($this->systemConfigService, new NullLogger(), new TestModeScope(), new SandboxCredentialsCheck($this->systemConfigService)),
            $this->systemConfigService,
            new CredentialsUtil($this->systemConfigService, new TestModeScope()),
            new TestModeScope(),
        );

        return new MerchantIntegrationsService(
            new MerchantIntegrationsResource(self::customerGateway(), $apiContextFactory),
            new TokenResource(self::tokenGateway(), $apiContextFactory),
            new CredentialsUtil($this->systemConfigService, new TestModeScope()),
            $dataRegistry,
            new SdkV6EligibilityService(self::tokenGateway(), $apiContextFactory, new NullLogger()),
            $logger,
        );
    }
}
