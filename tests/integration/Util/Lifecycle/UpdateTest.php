<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Integration\Util\Lifecycle;

use Monolog\Level;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionDefinition;
use Shopware\Core\Checkout\Payment\PaymentMethodCollection;
use Shopware\Core\Checkout\Payment\PaymentMethodDefinition;
use Shopware\Core\Checkout\Payment\PaymentMethodEntity;
use Shopware\Core\Checkout\Shipping\ShippingMethodDefinition;
use Shopware\Core\Content\Media\Aggregate\MediaFolder\MediaFolderDefinition;
use Shopware\Core\Content\Media\File\FileSaver;
use Shopware\Core\Content\Media\File\MediaFile;
use Shopware\Core\Content\Media\MediaDefinition;
use Shopware\Core\Content\Rule\RuleDefinition;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsAnyFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Validation\RestrictDeleteViolationException;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Migration\MigrationCollectionLoader;
use Shopware\Core\Framework\Plugin\Context\UpdateContext;
use Shopware\Core\Framework\Plugin\Util\PluginIdProvider;
use Shopware\Core\Framework\Test\TestCaseBase\IntegrationTestBehaviour;
use Shopware\Core\System\CustomField\CustomFieldDefinition;
use Shopware\Core\System\CustomField\CustomFieldTypes;
use Shopware\Core\System\SalesChannel\Aggregate\SalesChannelType\SalesChannelTypeDefinition;
use Shopware\Core\System\SalesChannel\Aggregate\SalesChannelType\SalesChannelTypeEntity;
use Shopware\Core\System\SalesChannel\SalesChannelDefinition;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;
use Shopware\Core\Test\TestDefaults;
use Shopware\PayPalSDK\Struct\ConstantsV1;
use Shopware\PayPalSDK\Struct\ConstantsV2;
use Shopware\PayPalSDK\Struct\V1\Payment\ApplicationContext as ApplicationContextV1;
use Shopware\PayPalSDK\Struct\V2\Order\ApplicationContext as ApplicationContextV2;
use Shopware\PayPalSDK\Struct\V2\Order\PaymentSource\Common\ExperienceContext;
use Swag\PayPal\Checkout\Payment\Method\ACDCHandler;
use Swag\PayPal\Checkout\Payment\Method\PUIHandler;
use Swag\PayPal\Checkout\Payment\PayPalPaymentHandler;
use Swag\PayPal\Checkout\TestMode\TestModeScope;
use Swag\PayPal\Pos\Api\Service\Converter\UuidConverter;
use Swag\PayPal\Pos\Resource\SubscriptionResource;
use Swag\PayPal\Pos\Setting\Service\InformationDefaultService;
use Swag\PayPal\Pos\Util\PosSalesChannelTrait;
use Swag\PayPal\Pos\Webhook\WebhookRegistry as PosWebhookRegistry;
use Swag\PayPal\Pos\Webhook\WebhookService as PosWebhookService;
use Swag\PayPal\RestApi\V1\Resource\WebhookResource;
use Swag\PayPal\Setting\Service\CredentialsUtil;
use Swag\PayPal\Setting\Settings;
use Swag\PayPal\SwagPayPal;
use Swag\PayPal\Test\Helper\ServicesTrait;
use Swag\PayPal\Test\Integration\Pos\Mock\Client\PosClientFactoryMock;
use Swag\PayPal\Test\Mock\PayPalSDK\ApiContextFactoryMock;
use Swag\PayPal\Test\Mock\PayPalSDK\GatewayTestBehaviour;
use Swag\PayPal\Test\Mock\PayPalSDK\MockRequestHandler;
use Swag\PayPal\Test\Mock\Setting\Service\SystemConfigServiceMock;
use Swag\PayPal\Test\Mock\Webhook\Handler\DummyWebhook;
use Swag\PayPal\Test\Pos\Mock\Client\_fixtures\WebhookUpdateFixture;
use Swag\PayPal\Test\Unit\Pos\Helper\PosSalesChannelFactory;
use Swag\PayPal\Util\Lifecycle\Installer\MediaInstaller;
use Swag\PayPal\Util\Lifecycle\Installer\PaymentMethodInstaller;
use Swag\PayPal\Util\Lifecycle\Method\PaymentMethodDataRegistry;
use Swag\PayPal\Util\Lifecycle\State\AgenticCommerceService;
use Swag\PayPal\Util\Lifecycle\State\PaymentMethodStateService;
use Swag\PayPal\Util\Lifecycle\Update;
use Swag\PayPal\Webhook\Registration\WebhookRegistrationChecker;
use Swag\PayPal\Webhook\Registration\WebhookUrlBuilder;
use Swag\PayPal\Webhook\WebhookRegistry;
use Swag\PayPal\Webhook\WebhookService;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Exception\ServiceNotFoundException;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Routing\RouterInterface;

/**
 * @internal
 */
#[Package('checkout')]
class UpdateTest extends TestCase
{
    use GatewayTestBehaviour;
    use IntegrationTestBehaviour;
    use PosSalesChannelTrait;
    use ServicesTrait;

    private const CLIENT_ID = 'testClientId';
    private const CLIENT_SECRET = 'testClientSecret';
    private const OTHER_CLIENT_ID = 'someOtherTestClientId';
    private const OTHER_CLIENT_SECRET = 'someOtherTestClientSecret';

    /**
     * @var EntityRepository<PaymentMethodCollection>
     */
    private EntityRepository $paymentMethodRepository;

    private EntityRepository $salesChannelRepository;

    protected function setUp(): void
    {
        $this->paymentMethodRepository = $this->getRepository(PaymentMethodDefinition::ENTITY_NAME);
        $this->salesChannelRepository = $this->getRepository(SalesChannelDefinition::ENTITY_NAME);
    }

    public function testUpdateTo130WithNoPreviousSettings(): void
    {
        $systemConfigService = SystemConfigServiceMock::createWithoutCredentials();
        $updateContext = $this->createUpdateContext('1.2.0', '1.3.0');
        $update = $this->createUpdateService($systemConfigService);
        $update->update($updateContext);
        static::assertNull($systemConfigService->get(Settings::CLIENT_ID_SANDBOX));
        static::assertNull($systemConfigService->get(Settings::CLIENT_SECRET_SANDBOX));
    }

    public function testUpdateTo130WithSandboxEnabled(): void
    {
        $systemConfigService = SystemConfigServiceMock::createWithoutCredentials();
        $systemConfigService->set(Settings::CLIENT_ID, self::CLIENT_ID);
        $systemConfigService->set(Settings::CLIENT_SECRET, self::CLIENT_SECRET);
        $systemConfigService->set(Settings::SANDBOX, true);

        $updateContext = $this->createUpdateContext('1.2.0', '1.3.0');
        $update = $this->createUpdateService($systemConfigService);
        $update->update($updateContext);
        static::assertSame('', $systemConfigService->get(Settings::CLIENT_ID));
        static::assertSame('', $systemConfigService->get(Settings::CLIENT_SECRET));
        static::assertSame(self::CLIENT_ID, $systemConfigService->get(Settings::CLIENT_ID_SANDBOX));
        static::assertSame(self::CLIENT_SECRET, $systemConfigService->get(Settings::CLIENT_SECRET_SANDBOX));
    }

    public function testUpdateTo130WithSandboxDisabled(): void
    {
        $systemConfigService = SystemConfigServiceMock::createWithoutCredentials();
        $systemConfigService->set(Settings::CLIENT_ID, self::CLIENT_ID);
        $systemConfigService->set(Settings::CLIENT_SECRET, self::CLIENT_SECRET);
        $systemConfigService->set(Settings::SANDBOX, false);

        $updateContext = $this->createUpdateContext('1.2.0', '1.3.0');
        $update = $this->createUpdateService($systemConfigService);
        $update->update($updateContext);
        static::assertSame(self::CLIENT_ID, $systemConfigService->get(Settings::CLIENT_ID));
        static::assertSame(self::CLIENT_SECRET, $systemConfigService->get(Settings::CLIENT_SECRET));
        static::assertNull($systemConfigService->get(Settings::CLIENT_ID_SANDBOX));
        static::assertNull($systemConfigService->get(Settings::CLIENT_SECRET_SANDBOX));
    }

    public function testUpdateTo130WithSandboxSettingsSet(): void
    {
        $systemConfigService = SystemConfigServiceMock::createWithoutCredentials();
        $systemConfigService->set(Settings::CLIENT_ID, self::CLIENT_ID);
        $systemConfigService->set(Settings::CLIENT_SECRET, self::CLIENT_SECRET);
        $systemConfigService->set(Settings::CLIENT_ID_SANDBOX, self::OTHER_CLIENT_ID);
        $systemConfigService->set(Settings::CLIENT_SECRET_SANDBOX, self::OTHER_CLIENT_SECRET);
        $systemConfigService->set(Settings::SANDBOX, true);

        $updateContext = $this->createUpdateContext('1.2.0', '1.3.0');
        $update = $this->createUpdateService($systemConfigService);
        $update->update($updateContext);
        static::assertSame(self::OTHER_CLIENT_ID, $systemConfigService->get(Settings::CLIENT_ID_SANDBOX));
        static::assertSame(self::OTHER_CLIENT_SECRET, $systemConfigService->get(Settings::CLIENT_SECRET_SANDBOX));
    }

    public function testUpdateTo170(): void
    {
        $systemConfigService = SystemConfigServiceMock::createWithoutCredentials();
        $systemConfigService->set(Settings::CLIENT_ID_SANDBOX, self::OTHER_CLIENT_ID);
        $systemConfigService->set(Settings::CLIENT_SECRET_SANDBOX, self::OTHER_CLIENT_SECRET);
        $systemConfigService->set(Settings::SANDBOX, true);

        $updateContext = $this->createUpdateContext('1.6.9', '1.7.0');
        $update = $this->createUpdateService($systemConfigService, $this->createWebhookService($systemConfigService));
        $update->update($updateContext);
        static::assertSame(MockRequestHandler::TEST_WEBHOOK_ID, $systemConfigService->get(Settings::WEBHOOK_ID));
    }

    public function testUpdateTo172(): void
    {
        $updateContext = $this->createUpdateContext('1.7.1', '1.7.2');

        /** @var EntityRepository $customFieldRepository */
        $customFieldRepository = $this->getContainer()->get((new CustomFieldDefinition())->getEntityName() . '.repository');

        $criteria = new Criteria();
        $criteria->addFilter(new EqualsFilter('name', SwagPayPal::ORDER_TRANSACTION_CUSTOM_FIELDS_PAYPAL_TRANSACTION_ID));
        $context = $updateContext->getContext();

        $customFieldIds = $customFieldRepository->searchIds($criteria, $context);
        if ($customFieldIds->getTotal() !== 0) {
            $data = \array_map(static function ($id) {
                return ['id' => $id];
            }, $customFieldIds->getIds());
            $customFieldRepository->delete($data, $context);
        }

        $customFieldRepository->create(
            [
                [
                    'name' => SwagPayPal::ORDER_TRANSACTION_CUSTOM_FIELDS_PAYPAL_TRANSACTION_ID,
                    'type' => CustomFieldTypes::TEXT,
                ],
            ],
            $context
        );

        $update = $this->createUpdateService(SystemConfigServiceMock::createWithoutCredentials());
        $update->update($updateContext);

        static::assertSame(0, $customFieldRepository->searchIds($criteria, $context)->getTotal());
    }

    public function testUpdateTo200ChangePaymentHandlerIdentifier(): void
    {
        $updateContext = $this->createUpdateContext('1.9.1', '2.0.0');
        $context = $updateContext->getContext();

        $criteria = (new Criteria())->addFilter(new EqualsFilter('handlerIdentifier', PayPalPaymentHandler::class));
        $paypalId = $this->paymentMethodRepository->searchIds($criteria, $context)->firstId();
        static::assertNotNull($paypalId, 'Unable to find PayPalPaymentHandler');

        $this->paymentMethodRepository->upsert([[
            'id' => $paypalId,
            'handlerIdentifier' => 'Swag\PayPal\Payment\PayPalPaymentHandler',
        ]], $context);

        $updater = $this->createUpdateService(SystemConfigServiceMock::createWithoutCredentials());
        $updater->update($updateContext);

        /** @var PaymentMethodEntity|null $updatedPaymentMethod */
        $updatedPaymentMethod = $this->paymentMethodRepository->search(new Criteria([$paypalId]), $context)->getEntities()->first();
        static::assertNotNull($updatedPaymentMethod);
        static::assertSame(PayPalPaymentHandler::class, $updatedPaymentMethod->getHandlerIdentifier());
    }

    public function testUpdateTo200MigrateSettings(): void
    {
        $updateContext = $this->createUpdateContext('1.9.1', '2.0.0');
        $systemConfig = SystemConfigServiceMock::createWithoutCredentials();

        $systemConfig->set(Settings::INTENT, ConstantsV1::INTENT_SALE);
        $systemConfig->set(Settings::INTENT, ConstantsV1::INTENT_ORDER, TestDefaults::SALES_CHANNEL);

        $systemConfig->set(Settings::LANDING_PAGE, ApplicationContextV1::LANDING_PAGE_TYPE_LOGIN);
        $systemConfig->set(Settings::LANDING_PAGE, ApplicationContextV1::LANDING_PAGE_TYPE_BILLING, TestDefaults::SALES_CHANNEL);

        $updater = $this->createUpdateService($systemConfig);
        $updater->update($updateContext);

        static::assertSame(ConstantsV2::INTENT_CAPTURE, $systemConfig->get(Settings::INTENT, null, false));
        static::assertSame(ConstantsV2::INTENT_AUTHORIZE, $systemConfig->get(Settings::INTENT, TestDefaults::SALES_CHANNEL, false));
        static::assertSame(ApplicationContextV2::LANDING_PAGE_TYPE_LOGIN, $systemConfig->get(Settings::LANDING_PAGE, null, false));
        static::assertSame(ExperienceContext::LANDING_PAGE_TYPE_GUEST, $systemConfig->get(Settings::LANDING_PAGE, TestDefaults::SALES_CHANNEL, false));
    }

    public function testUpdateTo200MigrateIntentSettingWithInvalidIntent(): void
    {
        $updateContext = $this->createUpdateContext('1.9.1', '2.0.0');
        $systemConfig = SystemConfigServiceMock::createWithoutCredentials();
        $systemConfig->set(Settings::INTENT, 'invalidIntent');

        $updater = $this->createUpdateService($systemConfig);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/\A' . \preg_quote('Invalid value for "SwagPayPal.settings.intent" setting', '/') . '\z/');
        $updater->update($updateContext);
    }

    #[DataProvider('existingSettingsProvider')]
    public function testUpdateKeepsExistingSettingValue(string $currentVersion, string $nextVersion, string $setting, mixed $value): void
    {
        $updateContext = $this->createUpdateContext($currentVersion, $nextVersion);
        $systemConfig = SystemConfigServiceMock::createWithoutCredentials();
        $systemConfig->set($setting, $value);

        $updater = $this->createUpdateService($systemConfig);
        $updater->update($updateContext);

        static::assertSame($value, $systemConfig->get($setting));
    }

    public static function existingSettingsProvider(): \Generator
    {
        yield 'PUI instructions' => ['4.9.0', '5.0.0', Settings::PUI_CUSTOMER_SERVICE_INSTRUCTIONS, 'Existing instructions'];
        yield '3D Secure' => ['5.3.1', '5.4.0', Settings::ACDC_FORCE_3DS, true];
        yield 'express checkout pay later' => ['6.1.0', '6.2.0', Settings::ECS_SHOW_PAY_LATER, false];
        yield 'installment banner product detail page' => ['7.2.0', '7.3.0', Settings::INSTALLMENT_BANNER_DETAIL_PAGE_ENABLED, false];
        yield 'installment banner cart' => ['7.2.0', '7.3.0', Settings::INSTALLMENT_BANNER_CART_ENABLED, false];
        yield 'installment banner off-canvas cart' => ['7.2.0', '7.3.0', Settings::INSTALLMENT_BANNER_OFF_CANVAS_CART_ENABLED, false];
        yield 'installment banner login page' => ['7.2.0', '7.3.0', Settings::INSTALLMENT_BANNER_LOGIN_PAGE_ENABLED, false];
        yield 'installment banner footer' => ['7.2.0', '7.3.0', Settings::INSTALLMENT_BANNER_FOOTER_ENABLED, false];
        yield 'express checkout shipping callback' => ['10.5.0', '10.6.0', Settings::ECS_SHIPPING_CALLBACK_ENABLED, false];
        yield 'installment banner logo type' => ['10.6.0', '10.7.0', Settings::INSTALLMENT_BANNER_LOGO_TYPE, 'alternative'];
        yield 'installment banner text color' => ['10.6.0', '10.7.0', Settings::INSTALLMENT_BANNER_TEXT_COLOR, 'blue'];
        yield 'installment banner text size' => ['10.6.0', '10.7.0', Settings::INSTALLMENT_BANNER_TEXT_SIZE, 16];
        yield 'webhook url source' => ['10.10.1', '10.11.0', Settings::WEBHOOK_URL_SOURCE, 'app_url'];
        yield 'log level' => ['10.10.1', '10.11.0', Settings::LOG_LEVEL, 0];
    }

    public function testUpdateTo10110SetsTheDefaultWebhookUrlSource(): void
    {
        $systemConfig = SystemConfigServiceMock::createWithoutCredentials();
        $systemConfig->delete(Settings::WEBHOOK_URL_SOURCE);

        $this->createUpdateService($systemConfig)->update($this->createUpdateContext('10.10.1', '10.11.0'));

        static::assertSame('administration', $systemConfig->get(Settings::WEBHOOK_URL_SOURCE));
    }

    public function testUpdateTo10110SetsTheDefaultLogLevel(): void
    {
        $systemConfig = SystemConfigServiceMock::createWithoutCredentials();
        $systemConfig->delete(Settings::LOG_LEVEL);

        $this->createUpdateService($systemConfig)->update($this->createUpdateContext('10.10.1', '10.11.0'));

        static::assertSame(Level::Warning->value, $systemConfig->get(Settings::LOG_LEVEL));
    }

    public function testUpdateSkipsNonNumericCurrentPluginVersion(): void
    {
        $updateContext = $this->createUpdateContext('dev-trunk', '10.8.10');
        $systemConfig = SystemConfigServiceMock::createWithoutCredentials();
        $systemConfig->set(Settings::CLIENT_ID, self::CLIENT_ID);
        $systemConfig->set(Settings::CLIENT_SECRET, self::CLIENT_SECRET);
        $systemConfig->delete(Settings::CLIENT_ID_SANDBOX);
        $systemConfig->delete(Settings::CLIENT_SECRET_SANDBOX);
        $systemConfig->set(Settings::SANDBOX, true);

        $updater = $this->createUpdateService($systemConfig);
        $updater->update($updateContext);

        static::assertSame(self::CLIENT_ID, $systemConfig->get(Settings::CLIENT_ID));
        static::assertSame(self::CLIENT_SECRET, $systemConfig->get(Settings::CLIENT_SECRET));
        static::assertNull($systemConfig->get(Settings::CLIENT_ID_SANDBOX));
        static::assertNull($systemConfig->get(Settings::CLIENT_SECRET_SANDBOX));
    }

    public function testUpdateTo1085AddsAgenticCommerceSalesChannelType(): void
    {
        $updateContext = $this->createUpdateContext('10.8.4', '10.8.5');
        $updater = $this->createUpdateService(SystemConfigServiceMock::createWithoutCredentials());

        $updater->update($updateContext);

        $salesChannelType = $this->getRepository(SalesChannelTypeDefinition::ENTITY_NAME)->search(
            new Criteria([SwagPayPal::SALES_CHANNEL_TYPE_AGENTIC_COMMERCE]),
            Context::createDefaultContext(),
        )->getEntities()->first();

        static::assertNotNull($salesChannelType);
        static::assertInstanceOf(SalesChannelTypeEntity::class, $salesChannelType);
        static::assertSame('PayPal Agentic Commerce', $salesChannelType->getName());
    }

    public function testUpdateRunsUpdatesWithNonNumericTargetPluginVersion(): void
    {
        $updateContext = $this->createUpdateContext('9.0.1', 'dev-trunk');
        $systemConfig = SystemConfigServiceMock::createWithoutCredentials();
        $systemConfig->set(Settings::LANDING_PAGE, ApplicationContextV2::LANDING_PAGE_TYPE_BILLING, TestDefaults::SALES_CHANNEL);

        $updater = $this->createUpdateService($systemConfig);
        $updater->update($updateContext);

        static::assertSame(ExperienceContext::LANDING_PAGE_TYPE_GUEST, $systemConfig->get(Settings::LANDING_PAGE, TestDefaults::SALES_CHANNEL, false));
    }

    #[DataProvider('currentLandingPageValuesProvider')]
    public function testUpdateTo200KeepsCurrentLandingPageValue(string $landingPage): void
    {
        $updateContext = $this->createUpdateContext('1.9.1', '2.0.0');
        $systemConfig = SystemConfigServiceMock::createWithoutCredentials();
        $systemConfig->set(Settings::LANDING_PAGE, $landingPage, TestDefaults::SALES_CHANNEL);

        $updater = $this->createUpdateService($systemConfig);
        $updater->update($updateContext);

        static::assertSame($landingPage, $systemConfig->get(Settings::LANDING_PAGE, TestDefaults::SALES_CHANNEL, false));
    }

    public static function currentLandingPageValuesProvider(): \Generator
    {
        yield 'login' => [ExperienceContext::LANDING_PAGE_TYPE_LOGIN];
        yield 'guest checkout' => [ExperienceContext::LANDING_PAGE_TYPE_GUEST];
        yield 'no preference' => [ExperienceContext::LANDING_PAGE_TYPE_NO_PREFERENCE];
    }

    public function testUpdateTo200MigrateIntentSettingWithInvalidLandingPage(): void
    {
        $updateContext = $this->createUpdateContext('1.9.1', '2.0.0');
        $systemConfig = SystemConfigServiceMock::createWithoutCredentials();

        $systemConfig->set(Settings::LANDING_PAGE, 'invalidLandingPage');

        $updater = $this->createUpdateService($systemConfig);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/\A' . \preg_quote('Invalid value for "SwagPayPal.settings.landingPage" setting', '/') . '\z/');
        $updater->update($updateContext);
    }

    public function testUpdateTo300(): void
    {
        $systemConfigService = SystemConfigServiceMock::createWithoutCredentials();
        $systemConfigService->set(Settings::CLIENT_ID_SANDBOX, self::OTHER_CLIENT_ID);
        $systemConfigService->set(Settings::CLIENT_SECRET_SANDBOX, self::OTHER_CLIENT_SECRET);
        $systemConfigService->set(Settings::SANDBOX, true);
        $systemConfigService->set(Settings::WEBHOOK_ID, 'anyIdWillDo');

        $updateContext = $this->createUpdateContext('2.2.2', '3.0.0');
        $update = $this->createUpdateService(
            $systemConfigService,
            $this->createWebhookService($systemConfigService),
            $this->createPosWebhookService($systemConfigService)
        );

        $salesChannel = PosSalesChannelFactory::create();
        $this->salesChannelRepository->update([[
            'id' => TestDefaults::SALES_CHANNEL,
            'typeId' => SwagPayPal::SALES_CHANNEL_TYPE_POS,
            SwagPayPal::SALES_CHANNEL_POS_EXTENSION => \array_filter($this->getPosSalesChannel($salesChannel)->jsonSerialize()),
        ]], $updateContext->getContext());
        $systemConfigService->set('core.basicInformation.email', 'some@one.com', $salesChannel->getId());

        $update->update($updateContext);
        static::assertSame(MockRequestHandler::TEST_WEBHOOK_ID, $systemConfigService->get(Settings::WEBHOOK_ID));
        static::assertTrue(WebhookUpdateFixture::$sent);
    }

    public function testUpdateTo500ChangePaymentHandlerIdentifier(): void
    {
        $updateContext = $this->createUpdateContext('1.0.0', '5.0.0');
        $context = $updateContext->getContext();

        $criteria = (new Criteria())->addFilter(new EqualsFilter('handlerIdentifier', PUIHandler::class));
        $paypalPuiId = $this->paymentMethodRepository->searchIds($criteria, $context)->firstId();
        static::assertNotNull($paypalPuiId, 'Unable to find PayPalPuiPaymentHandler');

        $this->paymentMethodRepository->upsert([[
            'id' => $paypalPuiId,
            'handlerIdentifier' => 'Swag\PayPal\Payment\PayPalPuiPaymentHandler',
        ]], $context);

        $updater = $this->createUpdateService(SystemConfigServiceMock::createWithoutCredentials());
        $updater->update($updateContext);

        /** @var PaymentMethodEntity|null $updatedPaymentMethod */
        $updatedPaymentMethod = $this->paymentMethodRepository->search(new Criteria([$paypalPuiId]), $context)->getEntities()->first();
        static::assertNotNull($updatedPaymentMethod);
        static::assertSame(PUIHandler::class, $updatedPaymentMethod->getHandlerIdentifier());
    }

    public function testUpdateTo500CreatesNewPaymentMethod(): void
    {
        $updateContext = $this->createUpdateContext('4.1.0', '5.0.0');
        $context = $updateContext->getContext();

        $criteria = (new Criteria())->addFilter(new EqualsFilter('handlerIdentifier', ACDCHandler::class));
        $acdcPaymentMethodId = $this->paymentMethodRepository->searchIds($criteria, $context)->firstId();
        static::assertNotNull($acdcPaymentMethodId);

        try {
            $this->paymentMethodRepository->update([[
                'id' => $acdcPaymentMethodId,
                'pluginId' => null,
            ]], $context);

            $this->paymentMethodRepository->delete([[
                'id' => $acdcPaymentMethodId,
            ]], $context);
        } catch (RestrictDeleteViolationException $e) {
            static::markTestSkipped('Could not delete payment method, probably orders exist');
        }

        $updater = $this->createUpdateService(SystemConfigServiceMock::createWithoutCredentials());
        $updater->update($updateContext);

        $acdcPaymentMethodId = $this->paymentMethodRepository->searchIds($criteria, $context)->firstId();
        static::assertNotNull($acdcPaymentMethodId);
    }

    public function testUpdateTo730(): void
    {
        $updateContext = $this->createUpdateContext('6.2.0', '7.3.0');

        $systemConfigServiceMock = SystemConfigServiceMock::createWithoutCredentials();
        $systemConfigServiceMock->set(Settings::SYSTEM_CONFIG_DOMAIN . 'installmentBannerEnabled', true);

        $updater = $this->createUpdateService($systemConfigServiceMock);
        $updater->update($updateContext);

        static::assertTrue($systemConfigServiceMock->get(Settings::INSTALLMENT_BANNER_DETAIL_PAGE_ENABLED));
        static::assertTrue($systemConfigServiceMock->get(Settings::INSTALLMENT_BANNER_CART_ENABLED));
        static::assertTrue($systemConfigServiceMock->get(Settings::INSTALLMENT_BANNER_OFF_CANVAS_CART_ENABLED));
        static::assertTrue($systemConfigServiceMock->get(Settings::INSTALLMENT_BANNER_LOGIN_PAGE_ENABLED));
        static::assertTrue($systemConfigServiceMock->get(Settings::INSTALLMENT_BANNER_FOOTER_ENABLED));
    }

    public function testUpdateTo900(): void
    {
        $updateContext = $this->createUpdateContext('7.3.0', '9.0.0');

        $updater = $this->createUpdateService(SystemConfigServiceMock::createWithoutCredentials());
        $updater->update($updateContext);

        $paymentMethodDataRegistry = $this->getContainer()->get(PaymentMethodDataRegistry::class);

        $criteria = (new Criteria())
            ->addFilter(new EqualsAnyFilter(
                'handlerIdentifier',
                $paymentMethodDataRegistry->getPaymentHandlers()
            ));

        /** @var PaymentMethodCollection $paymentMethods */
        $paymentMethods = $this->paymentMethodRepository->search($criteria, Context::createDefaultContext())->getEntities();

        foreach ($paymentMethods as $method) {
            $handler = $paymentMethodDataRegistry->getPaymentMethodByHandler($method->getHandlerIdentifier());
            static::assertNotNull($handler, 'Unable to find handler `' . $method->getHandlerIdentifier() . '` in registry');

            static::assertSame(
                $handler->getTechnicalName(),
                $method->getTechnicalName(),
                \sprintf('Technical name `%s` for handler `%s` doesn\'t match expected `%s`', $method->getTechnicalName(), $method->getHandlerIdentifier(), $handler->getTechnicalName())
            );
        }
    }

    public function testUpdateTo902(): void
    {
        $updateContext = $this->createUpdateContext('9.0.1', '9.0.2');
        $systemConfig = SystemConfigServiceMock::createWithoutCredentials();

        $systemConfig->set(Settings::LANDING_PAGE, ApplicationContextV2::LANDING_PAGE_TYPE_BILLING, TestDefaults::SALES_CHANNEL);

        $updater = $this->createUpdateService($systemConfig);
        $updater->update($updateContext);

        static::assertSame(ExperienceContext::LANDING_PAGE_TYPE_GUEST, $systemConfig->get(Settings::LANDING_PAGE, TestDefaults::SALES_CHANNEL, false));
    }

    public function testUpdateTo1040(): void
    {
        $paymentMethods = static::getContainer()->get(PaymentMethodDataRegistry::class)->getPaymentMethods();

        $criteria = new Criteria();
        $criteria->addAssociation('media');
        $criteria->addFilter(new EqualsAnyFilter(
            'handlerIdentifier',
            \array_map(static fn ($method) => $method->getHandler(), $paymentMethods),
        ));

        // override all media files
        $paymentMethods = $this->paymentMethodRepository->search($criteria, Context::createDefaultContext());
        $filePath = \sprintf('%s/src/Resources/icons/%s.svg', \dirname(__DIR__, 4), 'paypal');
        $stubMediaFile = new MediaFile(
            $filePath,
            \mime_content_type($filePath) ?: '',
            \pathinfo($filePath, \PATHINFO_EXTENSION),
            \filesize($filePath) ?: 0
        );

        foreach ($paymentMethods->getEntities() as $paymentMethod) {
            static::assertNotNull($paymentMethod->getMedia());
            static::assertNotNull($paymentMethod->getMedia()->getFileName());

            static::getContainer()->get(FileSaver::class)->persistFileToMedia(
                $stubMediaFile,
                $paymentMethod->getMedia()->getFileName(),
                $paymentMethod->getMedia()->getId(),
                Context::createDefaultContext(),
            );
        }

        $paymentMethods = $this->paymentMethodRepository->search($criteria, Context::createDefaultContext());
        $media = [];
        foreach ($paymentMethods->getEntities() as $paymentMethod) {
            static::assertNotNull($paymentMethod->getMedia());
            $fileName = $paymentMethod->getMedia()->getFileName();
            static::assertNotNull($fileName);
            $media[$fileName] = $paymentMethod->getMedia()->getFileSize();
        }

        static::assertEquals([
            'swag_paypal_apm_bancontact' => 890,
            'swag_paypal_apm_blik' => 890,
            'swag_paypal_apm_eps' => 890,
            'swag_paypal_apm_ideal' => 890,
            'swag_paypal_apm_multibanco' => 890,
            'swag_paypal_apm_mybank' => 890,
            'swag_paypal_apm_oxxo' => 890,
            'swag_paypal_apm_p24' => 890,
            'swag_paypal_apm_trustly' => 890,
            'swag_paypal_apple_pay' => 890,
            'swag_paypal_card' => 890,
            'swag_paypal_google_pay' => 890,
            'swag_paypal_paypal' => 890,
            'swag_paypal_pui' => 890,
            'swag_paypal_sepa' => 890,
            'swag_paypal_venmo' => 890,
        ], $media);

        // run update
        $updateContext = $this->createUpdateContext('10.3.0', '10.4.0');
        $systemConfig = SystemConfigServiceMock::createWithoutCredentials();

        $updater = $this->createUpdateService($systemConfig);
        $updater->update($updateContext);

        $paymentMethods = $this->paymentMethodRepository->search($criteria, Context::createDefaultContext());
        $media = [];
        foreach ($paymentMethods->getEntities() as $paymentMethod) {
            static::assertNotNull($paymentMethod->getMedia());
            $fileName = $paymentMethod->getMedia()->getFileName();
            static::assertNotNull($fileName);
            $media[$fileName] = $paymentMethod->getMedia()->getFileSize();
        }

        static::assertEquals([
            'swag_paypal_apm_bancontact' => 22830,
            'swag_paypal_apm_blik' => 3335,
            'swag_paypal_apm_eps' => 8596,
            'swag_paypal_apm_ideal' => 6001,
            'swag_paypal_apm_multibanco' => 13673,
            'swag_paypal_apm_mybank' => 4899,
            'swag_paypal_apm_oxxo' => 2372,
            'swag_paypal_apm_p24' => 8755,
            'swag_paypal_apm_trustly' => 12295,
            'swag_paypal_apple_pay' => 2815,
            'swag_paypal_card' => 2397,
            'swag_paypal_google_pay' => 2153,
            'swag_paypal_paypal' => 890,
            'swag_paypal_pui' => 2163,
            'swag_paypal_sepa' => 3567,
            'swag_paypal_venmo' => 494,
        ], $media);
    }

    private function createUpdateContext(string $currentPluginVersion, string $nextPluginVersion): UpdateContext
    {
        return new UpdateContext(
            new SwagPayPal(true, ''),
            Context::createDefaultContext(),
            '',
            $currentPluginVersion,
            $this->getContainer()->get(MigrationCollectionLoader::class)->collect('core'),
            $nextPluginVersion
        );
    }

    private function createUpdateService(
        SystemConfigService $systemConfigService,
        ?WebhookService $webhookService = null,
        ?PosWebhookService $posWebhookService = null,
    ): Update {
        $informationDefaultService = $this->getContainer()->get(InformationDefaultService::class);
        $salesChannelTypeRepository = $this->getRepository(SalesChannelTypeDefinition::ENTITY_NAME);

        static::assertInstanceOf(InformationDefaultService::class, $informationDefaultService);

        $paymentMethodDataRegistry = new PaymentMethodDataRegistry($this->paymentMethodRepository, $this->getContainer());

        return new Update(
            $systemConfigService,
            $this->paymentMethodRepository,
            $this->getRepository(CustomFieldDefinition::ENTITY_NAME),
            $webhookService,
            $this->salesChannelRepository,
            $salesChannelTypeRepository,
            $informationDefaultService,
            $this->getRepository(ShippingMethodDefinition::ENTITY_NAME),
            $posWebhookService,
            new PaymentMethodInstaller(
                $this->paymentMethodRepository,
                $this->getRepository(RuleDefinition::ENTITY_NAME),
                $this->getContainer()->get(PluginIdProvider::class),
                $paymentMethodDataRegistry,
                new MediaInstaller(
                    $this->getRepository(MediaDefinition::ENTITY_NAME),
                    $this->getRepository(MediaFolderDefinition::ENTITY_NAME),
                    $this->paymentMethodRepository,
                    $this->getContainer()->get(FileSaver::class),
                ),
            ),
            new PaymentMethodStateService(
                $paymentMethodDataRegistry,
                $this->paymentMethodRepository,
            ),
            $paymentMethodDataRegistry,
            new AgenticCommerceService($this->salesChannelRepository, $salesChannelTypeRepository),
        );
    }

    private function createWebhookService(SystemConfigService $systemConfigService): WebhookService
    {
        $webhookResource = new WebhookResource(self::webhookGateway(), new ApiContextFactoryMock());
        $urlBuilder = new WebhookUrlBuilder($this->createMock(RouterInterface::class), new RequestStack(), $systemConfigService, '');
        /** @var StaticEntityRepository<OrderTransactionCollection> $orderTransactionRepo */
        $orderTransactionRepo = new StaticEntityRepository([], new OrderTransactionDefinition());

        return new WebhookService(
            $webhookResource,
            new WebhookRegistry([new DummyWebhook($orderTransactionRepo)]),
            $systemConfigService,
            new WebhookRegistrationChecker($webhookResource, $systemConfigService, $urlBuilder),
            $urlBuilder,
            new CredentialsUtil($systemConfigService, new TestModeScope()),
            new NullLogger(),
        );
    }

    private function createPosWebhookService(SystemConfigService $systemConfigService): PosWebhookService
    {
        $webhookRegistry = new PosWebhookRegistry(new \ArrayObject([]));
        $router = $this->getContainer()->get('router');

        static::assertInstanceOf(RouterInterface::class, $router);

        return new PosWebhookService(
            new SubscriptionResource(new PosClientFactoryMock()),
            $webhookRegistry,
            $this->salesChannelRepository,
            $systemConfigService,
            new UuidConverter(),
            $router
        );
    }

    private function getRepository(string $entityName): EntityRepository
    {
        $repository = $this->getContainer()->get(\sprintf('%s.repository', $entityName), ContainerInterface::NULL_ON_INVALID_REFERENCE);

        if (!$repository instanceof EntityRepository) {
            throw new ServiceNotFoundException(\sprintf('%s.repository', $entityName));
        }

        return $repository;
    }
}
