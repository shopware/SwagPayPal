<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Integration\Pos\Webhook;

use Doctrine\DBAL\Connection;
use Monolog\Logger;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Shopware\Core\Content\Product\ProductCollection;
use Shopware\Core\Content\Product\ProductDefinition;
use Shopware\Core\Content\Product\ProductEntity;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\SalesChannelCollection;
use Shopware\Core\System\SalesChannel\SalesChannelDefinition;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;
use Shopware\Core\Test\TestDefaults;
use Swag\PayPal\Pos\Api\Service\ApiKeyDecoder;
use Swag\PayPal\Pos\Api\Service\Converter\UuidConverter;
use Swag\PayPal\Pos\DataAbstractionLayer\Entity\PosSalesChannelInventoryCollection;
use Swag\PayPal\Pos\DataAbstractionLayer\Entity\PosSalesChannelInventoryDefinition;
use Swag\PayPal\Pos\DataAbstractionLayer\Entity\PosSalesChannelInventoryEntity;
use Swag\PayPal\Pos\DataAbstractionLayer\Entity\PosSalesChannelRunDefinition;
use Swag\PayPal\Pos\DataAbstractionLayer\Entity\PosSalesChannelRunLogDefinition;
use Swag\PayPal\Pos\Resource\InventoryResource;
use Swag\PayPal\Pos\Resource\SubscriptionResource;
use Swag\PayPal\Pos\Sync\Context\InventoryContextFactory;
use Swag\PayPal\Pos\Sync\Inventory\Calculator\LocalWebhookCalculator;
use Swag\PayPal\Pos\Sync\Inventory\LocalUpdater;
use Swag\PayPal\Pos\Sync\Inventory\RemoteUpdater;
use Swag\PayPal\Pos\Sync\InventorySyncer;
use Swag\PayPal\Pos\Webhook\Handler\InventoryChangedHandler;
use Swag\PayPal\Pos\Webhook\WebhookController;
use Swag\PayPal\Pos\Webhook\WebhookRegistry;
use Swag\PayPal\Pos\Webhook\WebhookService;
use Swag\PayPal\Test\Integration\Pos\Mock\Client\_fixtures\GetInventoryFixture;
use Swag\PayPal\Test\Integration\Pos\Mock\Client\_fixtures\GetInventoryLocationsFixture;
use Swag\PayPal\Test\Integration\Pos\Mock\Client\PosClientFactoryMock;
use Swag\PayPal\Test\Integration\Pos\Mock\RunServiceMock;
use Swag\PayPal\Test\Integration\Pos\Webhook\_fixtures\InventoryChangeFixture;
use Swag\PayPal\Test\Unit\Pos\_fixtures\ConstantsForTesting;
use Swag\PayPal\Test\Unit\Pos\Helper\PosSalesChannelFactory;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\RouterInterface;

/**
 * @internal
 */
#[Package('checkout')]
class InventoryChangedTest extends TestCase
{
    use KernelTestBehaviour;

    public function testInventoryWebhookAppliesTheStockChangeToProductsAndInventories(): void
    {
        $context = Context::createDefaultContext();

        $productA = $this->createProduct('testA', 5, 3, ConstantsForTesting::PRODUCT_A_ID);
        $variantA = $this->createProduct('testVariantA', 15, 15, ConstantsForTesting::VARIANT_A_ID);
        $variantB = $this->createProduct('testVariantB', 10, 9, ConstantsForTesting::VARIANT_B_ID);
        $variantA->setParentId(ConstantsForTesting::PRODUCT_F_ID);
        $variantB->setParentId(ConstantsForTesting::PRODUCT_F_ID);
        $productRepository = new StaticEntityRepository([new ProductCollection([$productA, $variantA, $variantB])], new ProductDefinition());

        $inventories = new PosSalesChannelInventoryCollection([
            $this->createInventory($productA, 3),
            $this->createInventory($variantA, 15),
            $this->createInventory($variantB, 11),
        ]);
        $inventoryRepository = new StaticEntityRepository([$inventories, $inventories], new PosSalesChannelInventoryDefinition());

        $localCalculator = new LocalWebhookCalculator();
        $inventoryContextFactory = new InventoryContextFactory(
            new InventoryResource(PosClientFactoryMock::withResponses(GetInventoryLocationsFixture::get(), GetInventoryFixture::get())),
            new UuidConverter(),
            $inventoryRepository
        );

        $localUpdater = new LocalUpdater(
            $productRepository,
            $localCalculator,
            new NullLogger()
        );

        $inventoryChangedHandler = new InventoryChangedHandler(
            new ApiKeyDecoder(),
            new RunServiceMock(
                new StaticEntityRepository([], new PosSalesChannelRunDefinition()),
                new StaticEntityRepository([], new PosSalesChannelRunLogDefinition()),
                static::createStub(Connection::class),
                new Logger('test'),
                new NativeClock()
            ),
            $localCalculator,
            $localUpdater,
            new InventorySyncer(
                $inventoryContextFactory,
                $localUpdater,
                static::createStub(RemoteUpdater::class),
                $inventoryRepository
            ),
            $inventoryContextFactory,
            $productRepository,
            new UuidConverter(),
            true,
        );

        $salesChannel = PosSalesChannelFactory::create();

        $webhookRegistry = new WebhookRegistry(new \ArrayObject([$inventoryChangedHandler]));
        $salesChannelRepository = new StaticEntityRepository([new SalesChannelCollection([$salesChannel])], new SalesChannelDefinition());

        $router = static::getContainer()->get('router');
        static::assertInstanceOf(RouterInterface::class, $router);

        $webhookService = new WebhookService(
            new SubscriptionResource(new PosClientFactoryMock()),
            $webhookRegistry,
            $salesChannelRepository,
            static::getContainer()->get(SystemConfigService::class),
            new UuidConverter(),
            $router
        );

        $webhookController = new WebhookController(
            new NullLogger(),
            $webhookService,
            $salesChannelRepository
        );

        $request = new Request([], InventoryChangeFixture::getWebhookFixture());
        $request->headers->add(['x-izettle-signature' => InventoryChangeFixture::getSignature()]);

        $webhookController->executeWebhook(TestDefaults::SALES_CHANNEL, $request, $context);

        static::assertSame([
            ConstantsForTesting::PRODUCT_A_ID => 4,
            ConstantsForTesting::VARIANT_A_ID => 13,
            ConstantsForTesting::VARIANT_B_ID => 7,
        ], \array_column($productRepository->updates[0], 'stock', 'id'));
        static::assertSame([
            ConstantsForTesting::PRODUCT_A_ID => 2,
            ConstantsForTesting::VARIANT_A_ID => 13,
            ConstantsForTesting::VARIANT_B_ID => 8,
        ], \array_column($inventoryRepository->upserts[0], 'stock', 'productId'));
    }

    public function testDisabledInventoryStockManagement(): void
    {
        $context = Context::createDefaultContext();

        $apiKeyDecoder = $this->createMock(ApiKeyDecoder::class);
        $apiKeyDecoder->expects($this->never())->method('decode');

        $inventoryContextFactory = $this->createMock(InventoryContextFactory::class);
        $inventoryContextFactory->expects($this->never())->method('getContext');

        $localUpdater = $this->createMock(LocalUpdater::class);
        $localUpdater->expects($this->never())->method('updateLocal');

        $inventorySyncer = $this->createMock(InventorySyncer::class);
        $inventorySyncer->expects($this->never())->method('updateLocalChanges');

        /** @var StaticEntityRepository<ProductCollection> $productRepository */
        $productRepository = new StaticEntityRepository([], new ProductDefinition());

        $inventoryChangedHandler = new InventoryChangedHandler(
            $apiKeyDecoder,
            static::createStub(RunServiceMock::class),
            static::createStub(LocalWebhookCalculator::class),
            $localUpdater,
            $inventorySyncer,
            $inventoryContextFactory,
            $productRepository,
            new UuidConverter(),
            false,
        );

        $salesChannel = PosSalesChannelFactory::create();

        $webhookRegistry = new WebhookRegistry(new \ArrayObject([$inventoryChangedHandler]));
        $salesChannelRepository = new StaticEntityRepository([new SalesChannelCollection([$salesChannel])], new SalesChannelDefinition());

        $router = self::getContainer()->get('router');
        static::assertInstanceOf(RouterInterface::class, $router);

        $webhookService = new WebhookService(
            new SubscriptionResource(new PosClientFactoryMock()),
            $webhookRegistry,
            $salesChannelRepository,
            self::getContainer()->get(SystemConfigService::class),
            new UuidConverter(),
            $router
        );

        $webhookController = new WebhookController(
            new NullLogger(),
            $webhookService,
            $salesChannelRepository
        );

        $request = new Request([], InventoryChangeFixture::getWebhookFixture());
        $request->headers->add(['x-izettle-signature' => InventoryChangeFixture::getSignature()]);

        $webhookController->executeWebhook(TestDefaults::SALES_CHANNEL, $request, $context);
    }

    private function createProduct(string $name, int $stock, int $availableStock, string $id): ProductEntity
    {
        $product = new ProductEntity();
        $product->setId($id);
        $product->setUniqueIdentifier($id);
        $product->setVersionId(Uuid::randomHex());
        $product->setName($name);
        $product->setStock($stock);
        $product->setAvailableStock($availableStock);

        return $product;
    }

    private function createInventory(ProductEntity $product, int $stock): PosSalesChannelInventoryEntity
    {
        $inventory = new PosSalesChannelInventoryEntity();
        $inventory->setSalesChannelId(TestDefaults::SALES_CHANNEL);
        $inventory->setProductId($product->getId());
        $inventory->setProductVersionId((string) $product->getVersionId());
        $inventory->setStock($stock);
        $inventory->setUniqueIdentifier(TestDefaults::SALES_CHANNEL . '-' . $product->getId());

        return $inventory;
    }
}
