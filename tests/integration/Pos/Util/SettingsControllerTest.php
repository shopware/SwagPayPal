<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Integration\Pos\Util;

use Doctrine\DBAL\Connection;
use Monolog\Logger;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Shopware\Core\Content\Product\Aggregate\ProductVisibility\ProductVisibilityDefinition;
use Shopware\Core\Content\ProductStream\Service\ProductStreamBuilder;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Api\Util\AccessKeyHelper;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Sorting\FieldSorting;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Plugin\Util\PluginIdProvider;
use Shopware\Core\Framework\Test\TestCaseBase\IntegrationTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextFactory;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextService;
use Shopware\Core\System\SalesChannel\SalesChannelEntity;
use Shopware\Core\Test\TestDefaults;
use Swag\PayPal\Pos\Api\Error\PosTokenError;
use Swag\PayPal\Pos\Api\Exception\PosTokenException;
use Swag\PayPal\Pos\Api\Service\ApiKeyDecoder;
use Swag\PayPal\Pos\Client\TokenClient;
use Swag\PayPal\Pos\Client\TokenClientFactory;
use Swag\PayPal\Pos\DataAbstractionLayer\Entity\PosSalesChannelRunCollection;
use Swag\PayPal\Pos\DataAbstractionLayer\Entity\PosSalesChannelRunDefinition;
use Swag\PayPal\Pos\Exception\ExistingPosAccountException;
use Swag\PayPal\Pos\MessageQueue\Handler\CloneVisibilityHandler;
use Swag\PayPal\Pos\MessageQueue\Handler\SyncManagerHandler;
use Swag\PayPal\Pos\MessageQueue\Manager\ImageSyncManager;
use Swag\PayPal\Pos\MessageQueue\Manager\InventorySyncManager;
use Swag\PayPal\Pos\MessageQueue\Manager\ProductSyncManager;
use Swag\PayPal\Pos\MessageQueue\MessageDispatcher;
use Swag\PayPal\Pos\MessageQueue\MessageHydrator;
use Swag\PayPal\Pos\Resource\ProductResource;
use Swag\PayPal\Pos\Resource\TokenResource;
use Swag\PayPal\Pos\Resource\UserResource;
use Swag\PayPal\Pos\Setting\Service\ApiCredentialService;
use Swag\PayPal\Pos\Setting\Service\InformationDefaultService;
use Swag\PayPal\Pos\Setting\Service\InformationFetchService;
use Swag\PayPal\Pos\Setting\Service\ProductCountService;
use Swag\PayPal\Pos\Setting\Service\ProductVisibilityCloneService;
use Swag\PayPal\Pos\Setting\SettingsController;
use Swag\PayPal\Pos\Setting\Struct\AdditionalInformation;
use Swag\PayPal\Pos\Setting\Struct\ProductCount;
use Swag\PayPal\Pos\Sync\ProductSelection;
use Swag\PayPal\SwagPayPal;
use Swag\PayPal\Test\Integration\Mock\CacheMock;
use Swag\PayPal\Test\Integration\Pos\Mock\Client\_fixtures\FetchInformationResponseFixture;
use Swag\PayPal\Test\Integration\Pos\Mock\Client\_fixtures\GetProductCountFixture;
use Swag\PayPal\Test\Integration\Pos\Mock\Client\PosClientFactoryMock;
use Swag\PayPal\Test\Integration\Pos\Mock\MessageBusMock;
use Swag\PayPal\Test\Integration\Pos\Mock\RunServiceMock;
use Swag\PayPal\Test\Unit\Pos\_fixtures\ConstantsForTesting;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\HttpFoundation\Request;

/**
 * @internal
 */
#[Package('checkout')]
class SettingsControllerTest extends TestCase
{
    use IntegrationTestBehaviour;

    private const LOCAL_PRODUCT_COUNT = 5;

    private MessageBusMock $messageBus;

    private RunServiceMock $runService;

    public function testValidateCredentialsValid(): void
    {
        $response = $this->getSettingsController()->validateApiCredentials(new Request([], [
            'apiKey' => ConstantsForTesting::VALID_API_KEY,
        ]), Context::createDefaultContext());
        static::assertSame($response->getContent(), \json_encode(['credentialsValid' => true]));
    }

    public function testValidateCredentialsInvalid(): void
    {
        $tokenError = (new PosTokenError())->assign(['error' => 'invalid_grant', 'error_description' => 'Invalid assertion JWT']);

        $this->expectException(PosTokenException::class);
        $this->getSettingsController(new PosTokenException($tokenError, 400))->validateApiCredentials(new Request([], [
            'apiKey' => ConstantsForTesting::INVALID_API_KEY,
        ]), Context::createDefaultContext());
    }

    public function testValidateCredentialsDuplicate(): void
    {
        $this->createPosSalesChannel();

        $this->expectException(ExistingPosAccountException::class);
        $this->getSettingsController()->validateApiCredentials(new Request([], [
            'apiKey' => ConstantsForTesting::VALID_API_KEY,
        ]), Context::createDefaultContext());
    }

    public function testValidateCredentialsDuplicateSameSalesChannel(): void
    {
        $salesChannelId = $this->createPosSalesChannel();

        $response = $this->getSettingsController()->validateApiCredentials(new Request([], [
            'apiKey' => ConstantsForTesting::VALID_API_KEY,
            'salesChannelId' => $salesChannelId,
        ]), Context::createDefaultContext());
        static::assertSame($response->getContent(), \json_encode(['credentialsValid' => true]));
    }

    public function testFetchInformationReturnsTheAccountInformationAsJson(): void
    {
        $context = Context::createDefaultContext();
        $response = $this->getSettingsController()->fetchInformation(new Request([], [
            'apiKey' => ConstantsForTesting::VALID_API_KEY,
        ]), $context);
        static::assertSame($response->getContent(), \json_encode($this->createExpectedFetchedInformation($context)));
    }

    public function testCloneProductVisibility(): void
    {
        $context = Context::createDefaultContext();
        $settingsController = $this->getSettingsController();
        $toSalesChannelId = $this->createPosSalesChannel();

        $this->createProducts(TestDefaults::SALES_CHANNEL, 3);
        $this->createProducts($toSalesChannelId, 1);

        static::assertSame(3, $this->countVisibilities(TestDefaults::SALES_CHANNEL, $context));
        static::assertSame(1, $this->countVisibilities($toSalesChannelId, $context));

        $settingsController->cloneProductVisibility(new Request([], [
            'fromSalesChannelId' => TestDefaults::SALES_CHANNEL,
            'toSalesChannelId' => $toSalesChannelId,
        ]), $context);

        $salesChannelRepository = $this->getContainer()->get('sales_channel.repository');
        $messageDispatcher = new MessageDispatcher($this->messageBus, static::createStub(Connection::class), new NativeClock());
        $messageHydrator = new MessageHydrator(static::createStub(SalesChannelContextService::class), $salesChannelRepository);

        $this->messageBus->execute([
            new CloneVisibilityHandler(
                $this->runService,
                new Logger('test'),
                $messageDispatcher,
                $messageHydrator,
                $this->getContainer()->get('product_visibility.repository')
            ),
            new SyncManagerHandler(
                $messageDispatcher,
                $messageHydrator,
                $this->runService,
                new NullLogger(),
                static::createStub(ImageSyncManager::class),
                static::createStub(InventorySyncManager::class),
                static::createStub(ProductSyncManager::class)
            ),
        ]);

        static::assertSame(3, $this->countVisibilities(TestDefaults::SALES_CHANNEL, $context));
        static::assertSame(3, $this->countVisibilities($toSalesChannelId, $context));

        $criteria = new Criteria();
        $criteria->addFilter(new EqualsFilter('salesChannelId', $toSalesChannelId));
        /** @var EntityRepository<PosSalesChannelRunCollection> $runRepository */
        $runRepository = $this->getContainer()->get('swag_paypal_pos_sales_channel_run.repository');
        $run = $runRepository->search($criteria, $context)->getEntities()->first();
        static::assertNotNull($run);
        static::assertSame(PosSalesChannelRunDefinition::STATUS_FINISHED, $run->getStatus());
    }

    public function testProductCountsContainLocalProductsOfTheCloneSalesChannelAndRemoteProducts(): void
    {
        $context = Context::createDefaultContext();
        $settingsController = $this->getSettingsController();

        $this->createProducts(TestDefaults::SALES_CHANNEL, self::LOCAL_PRODUCT_COUNT, true);

        $request = new Request([
            'salesChannelId' => $this->createPosSalesChannel(),
            'cloneSalesChannelId' => TestDefaults::SALES_CHANNEL,
        ]);

        $response = $settingsController->getProductCounts($request, $context);

        $expected = new ProductCount();
        $expected->setLocalCount(self::LOCAL_PRODUCT_COUNT);
        $expected->setRemoteCount(GetProductCountFixture::PRODUCT_COUNT);

        static::assertSame(\json_encode($expected), $response->getContent());
    }

    public function testProductCountNoClone(): void
    {
        $context = Context::createDefaultContext();
        $settingsController = $this->getSettingsController();

        $request = new Request([
            'salesChannelId' => $this->createPosSalesChannel(),
        ]);

        $response = $settingsController->getProductCounts($request, $context);

        $expected = new ProductCount();
        $expected->setLocalCount(0);
        $expected->setRemoteCount(GetProductCountFixture::PRODUCT_COUNT);

        static::assertSame(\json_encode($expected), $response->getContent());
    }

    private function getSettingsController(?PosTokenException $tokenError = null): SettingsController
    {
        /** @var EntityRepository $countryRepository */
        $countryRepository = $this->getContainer()->get('country.repository');
        /** @var EntityRepository $currencyRepository */
        $currencyRepository = $this->getContainer()->get('currency.repository');
        /** @var EntityRepository $languageRepository */
        $languageRepository = $this->getContainer()->get('language.repository');
        /** @var EntityRepository $customerGroupRepository */
        $customerGroupRepository = $this->getContainer()->get('customer_group.repository');
        /** @var EntityRepository $categoryRepository */
        $categoryRepository = $this->getContainer()->get('category.repository');
        /** @var EntityRepository $shippingMethodRepository */
        $shippingMethodRepository = $this->getContainer()->get('shipping_method.repository');
        /** @var EntityRepository $paymentMethodRepository */
        $paymentMethodRepository = $this->getContainer()->get('payment_method.repository');
        /** @var EntityRepository $deliveryTimeRepository */
        $deliveryTimeRepository = $this->getContainer()->get('delivery_time.repository');
        /** @var EntityRepository $ruleRepository */
        $ruleRepository = $this->getContainer()->get('rule.repository');
        $salesChannelRepository = $this->getContainer()->get('sales_channel.repository');
        $salesChannelProductRepository = $this->getContainer()->get('sales_channel.product.repository');

        $this->messageBus = new MessageBusMock();
        $this->runService = new RunServiceMock(
            $this->getContainer()->get('swag_paypal_pos_sales_channel_run.repository'),
            $this->getContainer()->get('swag_paypal_pos_sales_channel_run_log.repository'),
            static::createStub(Connection::class),
            new Logger('test'),
            new NativeClock()
        );

        $messageDispatcher = new MessageDispatcher($this->messageBus, static::createStub(Connection::class), new NativeClock());

        return new SettingsController(
            new ApiCredentialService(
                new TokenResource(
                    new CacheMock(),
                    self::createTokenClientFactory($tokenError),
                    new NativeClock()
                ),
                $salesChannelRepository,
                new ApiKeyDecoder()
            ),
            new InformationFetchService(
                new UserResource(PosClientFactoryMock::withResponses(FetchInformationResponseFixture::get())),
                $countryRepository,
                $currencyRepository,
                $languageRepository
            ),
            new InformationDefaultService(
                $customerGroupRepository,
                $categoryRepository,
                $this->getContainer()->get(PluginIdProvider::class),
                $paymentMethodRepository,
                $ruleRepository,
                $deliveryTimeRepository,
                $shippingMethodRepository
            ),
            new ProductVisibilityCloneService(
                $messageDispatcher,
                $this->getContainer()->get('product_visibility.repository'),
                $this->runService,
                $salesChannelRepository
            ),
            new ProductCountService(
                new ProductResource(PosClientFactoryMock::withResponses(GetProductCountFixture::get())),
                new ProductSelection(
                    $salesChannelProductRepository,
                    $this->createMock(ProductStreamBuilder::class),
                    $this->getContainer()->get(SalesChannelContextFactory::class)
                ),
                $salesChannelProductRepository,
                $salesChannelRepository
            )
        );
    }

    private static function createTokenClientFactory(?PosTokenException $tokenError): TokenClientFactory
    {
        $tokenClient = static::createStub(TokenClient::class);
        if ($tokenError === null) {
            $tokenClient->method('getToken')->willReturn(['access_token' => 'testAccessToken', 'expires_in' => 7200]);
        } else {
            $tokenClient->method('getToken')->willThrowException($tokenError);
        }

        $tokenClientFactory = static::createStub(TokenClientFactory::class);
        $tokenClientFactory->method('createTokenClient')->willReturn($tokenClient);

        return $tokenClientFactory;
    }

    private function createPosSalesChannel(): string
    {
        $context = Context::createDefaultContext();
        $salesChannelRepository = $this->getContainer()->get('sales_channel.repository');
        $storefront = $salesChannelRepository->search(new Criteria([TestDefaults::SALES_CHANNEL]), $context)->getEntities()->first();
        static::assertInstanceOf(SalesChannelEntity::class, $storefront);

        $id = Uuid::randomHex();
        $salesChannelRepository->create([[
            'id' => $id,
            'typeId' => SwagPayPal::SALES_CHANNEL_TYPE_POS,
            'name' => 'PayPal POS',
            'accessKey' => AccessKeyHelper::generateAccessKey('sales-channel'),
            'languageId' => $storefront->getLanguageId(),
            'languages' => [['id' => $storefront->getLanguageId()]],
            'currencyId' => $storefront->getCurrencyId(),
            'paymentMethodId' => $storefront->getPaymentMethodId(),
            'shippingMethodId' => $storefront->getShippingMethodId(),
            'countryId' => $storefront->getCountryId(),
            'navigationCategoryId' => $storefront->getNavigationCategoryId(),
            'customerGroupId' => $storefront->getCustomerGroupId(),
            SwagPayPal::SALES_CHANNEL_POS_EXTENSION => [
                'apiKey' => ConstantsForTesting::VALID_API_KEY,
            ],
        ]], $context);

        return $id;
    }

    private function createProducts(string $salesChannelId, int $count, bool $withVariant = false): void
    {
        $products = [];
        for ($i = 0; $i < $count; ++$i) {
            $productId = Uuid::randomHex();
            $product = [
                'id' => $productId,
                'productNumber' => $productId,
                'name' => 'product',
                'stock' => 1,
                'tax' => ['name' => 'tax', 'taxRate' => 19],
                'price' => [['currencyId' => Defaults::CURRENCY, 'gross' => 10.0, 'net' => 10.0, 'linked' => false]],
                'visibilities' => [['salesChannelId' => $salesChannelId, 'visibility' => ProductVisibilityDefinition::VISIBILITY_ALL]],
            ];
            if ($withVariant) {
                $variantId = Uuid::randomHex();
                $product['children'] = [['id' => $variantId, 'productNumber' => $variantId, 'stock' => 1]];
            }
            $products[] = $product;
        }

        $this->getContainer()->get('product.repository')->create($products, Context::createDefaultContext());
    }

    private function countVisibilities(string $salesChannelId, Context $context): int
    {
        $criteria = new Criteria();
        $criteria->addFilter(new EqualsFilter('salesChannelId', $salesChannelId));

        return $this->getContainer()->get('product_visibility.repository')->searchIds($criteria, $context)->getTotal();
    }

    private function createExpectedFetchedInformation(Context $context): AdditionalInformation
    {
        $countryCriteria = new Criteria();
        $countryCriteria->addFilter(new EqualsFilter('iso', 'DE'));
        $countryCriteria->setLimit(1);
        /** @var EntityRepository $countryRepository */
        $countryRepository = $this->getContainer()->get('country.repository');

        $languageCriteria = new Criteria();
        $languageCriteria->addFilter(new EqualsFilter('name', 'Deutsch'));
        $languageCriteria->setLimit(1);
        /** @var EntityRepository $languageRepository */
        $languageRepository = $this->getContainer()->get('language.repository');

        $customerGroupCriteria = new Criteria();
        $customerGroupCriteria->addFilter(new EqualsFilter('displayGross', true));
        $customerGroupCriteria->addSorting(new FieldSorting('createdAt'));
        $customerGroupCriteria->setLimit(1);
        /** @var EntityRepository $customerGroupRepository */
        $customerGroupRepository = $this->getContainer()->get('customer_group.repository');

        $categoryCriteria = new Criteria();
        $categoryCriteria->addFilter(new EqualsFilter('parentId', null));
        $categoryCriteria->addSorting(new FieldSorting('createdAt'));
        $categoryCriteria->setLimit(1);
        /** @var EntityRepository $categoryRepository */
        $categoryRepository = $this->getContainer()->get('category.repository');

        $shippingMethodCriteria = new Criteria([InformationDefaultService::POS_SHIPPING_METHOD_ID]);
        /** @var EntityRepository $shippingMethodRepository */
        $shippingMethodRepository = $this->getContainer()->get('shipping_method.repository');

        $paymentMethodCriteria = new Criteria([InformationDefaultService::POS_PAYMENT_METHOD_ID]);
        /** @var EntityRepository $paymentMethodRepository */
        $paymentMethodRepository = $this->getContainer()->get('payment_method.repository');

        $expected = new AdditionalInformation();
        $expected->assign([
            'countryId' => $countryRepository->searchIds($countryCriteria, $context)->firstId(),
            'currencyId' => Defaults::CURRENCY,
            'languageId' => $languageRepository->searchIds($languageCriteria, $context)->firstId(),
            'customerGroupId' => $customerGroupRepository->searchIds($customerGroupCriteria, $context)->firstId(),
            'navigationCategoryId' => $categoryRepository->searchIds($categoryCriteria, $context)->firstId(),
            'shippingMethodId' => $shippingMethodRepository->searchIds($shippingMethodCriteria, $context)->firstId(),
            'paymentMethodId' => $paymentMethodRepository->searchIds($paymentMethodCriteria, $context)->firstId(),
            'merchantInformation' => [
                'name' => 'Max Mustermann',
                'contactEmail' => 'someone@somewhere.com',
            ],
        ]);

        return $expected;
    }
}
