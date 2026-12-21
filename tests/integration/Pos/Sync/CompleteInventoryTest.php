<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Integration\Pos\Sync;

use Doctrine\DBAL\Connection;
use Monolog\Logger;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Shopware\Core\Content\Product\Aggregate\ProductVisibility\ProductVisibilityDefinition;
use Shopware\Core\Content\Product\ProductCollection;
use Shopware\Core\Content\ProductStream\Service\ProductStreamBuilder;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\DatabaseTransactionBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextFactory;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextService;
use Shopware\Core\System\SalesChannel\Entity\SalesChannelRepository;
use Shopware\Core\System\SalesChannel\SalesChannelDefinition;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;
use Shopware\Core\Test\TestDefaults;
use Swag\PayPal\Pos\Api\Inventory\BulkChanges;
use Swag\PayPal\Pos\Api\Inventory\BulkChanges\ProductChange;
use Swag\PayPal\Pos\Api\Inventory\BulkChanges\ProductChange\VariantChange;
use Swag\PayPal\Pos\Api\Service\Converter\UuidConverter;
use Swag\PayPal\Pos\DataAbstractionLayer\Entity\PosSalesChannelInventoryCollection;
use Swag\PayPal\Pos\MessageQueue\Handler\Sync\InventorySyncHandler;
use Swag\PayPal\Pos\MessageQueue\Manager\InventorySyncManager;
use Swag\PayPal\Pos\MessageQueue\MessageDispatcher;
use Swag\PayPal\Pos\MessageQueue\MessageHydrator;
use Swag\PayPal\Pos\Resource\InventoryResource;
use Swag\PayPal\Pos\Sync\Context\InventoryContextFactory;
use Swag\PayPal\Pos\Sync\Inventory\Calculator\LocalCalculator;
use Swag\PayPal\Pos\Sync\Inventory\Calculator\RemoteCalculator;
use Swag\PayPal\Pos\Sync\Inventory\LocalUpdater;
use Swag\PayPal\Pos\Sync\Inventory\RemoteUpdater;
use Swag\PayPal\Pos\Sync\InventorySyncer;
use Swag\PayPal\Pos\Sync\ProductSelection;
use Swag\PayPal\Test\Integration\Pos\Mock\Client\_fixtures\ChangeBulkInventoryFixture;
use Swag\PayPal\Test\Integration\Pos\Mock\Client\_fixtures\GetInventoryFixture;
use Swag\PayPal\Test\Integration\Pos\Mock\Client\_fixtures\GetInventoryLocationsFixture;
use Swag\PayPal\Test\Integration\Pos\Mock\Client\PosClientFactoryMock;
use Swag\PayPal\Test\Integration\Pos\Mock\MessageBusMock;
use Swag\PayPal\Test\Integration\Pos\Mock\RunServiceMock;
use Swag\PayPal\Test\Unit\Pos\_fixtures\ConstantsForTesting;
use Swag\PayPal\Test\Unit\Pos\Helper\PosSalesChannelFactory;
use Symfony\Component\Clock\NativeClock;

/**
 * @internal
 */
#[Package('checkout')]
class CompleteInventoryTest extends TestCase
{
    use DatabaseTransactionBehaviour;
    use KernelTestBehaviour;

    public function testInventorySyncReconcilesLocalAndRemoteStock(): void
    {
        $context = Context::createDefaultContext();
        /** @var EntityRepository<PosSalesChannelInventoryCollection> $inventoryRepository */
        $inventoryRepository = $this->getContainer()->get('swag_paypal_pos_sales_channel_inventory.repository');
        /** @var EntityRepository<ProductCollection> $productRepository */
        $productRepository = $this->getContainer()->get('product.repository');
        $salesChannelProductRepository = $this->getContainer()->get('sales_channel.product.repository');
        $posClientFactory = PosClientFactoryMock::withResponses(
            GetInventoryLocationsFixture::get(),
            GetInventoryFixture::get(),
            GetInventoryLocationsFixture::get(),
            GetInventoryFixture::get(),
            ChangeBulkInventoryFixture::get(),
        );
        $inventoryResource = new InventoryResource($posClientFactory);

        $inventoryContextFactory = new InventoryContextFactory(
            $inventoryResource,
            new UuidConverter(),
            $inventoryRepository
        );

        $messageBus = new MessageBusMock();
        $messageDispatcher = new MessageDispatcher($messageBus, static::createStub(Connection::class), new NativeClock());
        $messageHydrator = new MessageHydrator(static::createStub(SalesChannelContextService::class), new StaticEntityRepository([], new SalesChannelDefinition()));

        $inventorySyncManager = new InventorySyncManager(
            $messageDispatcher,
            new ProductSelection(
                $salesChannelProductRepository,
                static::createStub(ProductStreamBuilder::class),
                $this->getContainer()->get(SalesChannelContextFactory::class)
            ),
            $salesChannelProductRepository,
            $inventoryContextFactory,
            true,
        );

        $runService = new RunServiceMock(
            $this->getContainer()->get('swag_paypal_pos_sales_channel_run.repository'),
            $this->getContainer()->get('swag_paypal_pos_sales_channel_run_log.repository'),
            static::createStub(Connection::class),
            new Logger('test'),
            new NativeClock()
        );

        $inventorySyncHandler = new InventorySyncHandler(
            $runService,
            new NullLogger(),
            $messageDispatcher,
            $messageHydrator,
            $productRepository,
            $inventoryContextFactory,
            new InventorySyncer(
                $inventoryContextFactory,
                new LocalUpdater(
                    $productRepository,
                    new LocalCalculator(),
                    new NullLogger()
                ),
                new RemoteUpdater(
                    $inventoryResource,
                    new RemoteCalculator(
                        new UuidConverter()
                    ),
                    new NullLogger()
                ),
                $inventoryRepository
            )
        );

        $salesChannel = PosSalesChannelFactory::create();

        $productIds = [
            ConstantsForTesting::PRODUCT_A_ID,
            ConstantsForTesting::PRODUCT_B_ID,
            ConstantsForTesting::PRODUCT_C_ID,
            ConstantsForTesting::PRODUCT_D_ID,
            ConstantsForTesting::PRODUCT_E_ID,
            ConstantsForTesting::PRODUCT_G_ID,
        ];

        $inventoryContext = $inventoryContextFactory->getContext($salesChannel);
        $inventoryContext->setProductIds($productIds);
        $inventoryContextFactory->updateLocal($inventoryContext);

        /*
         * A - unchanged
         * B - new
         * C - changed online
         * D - changed local
         * E - changed both sides
         * G - disabled tracking online afterwards
         */
        $this->createProduct(ConstantsForTesting::PRODUCT_A_ID, 'productA', 2, 1);
        $this->createProduct(ConstantsForTesting::PRODUCT_B_ID, 'productB', 2, 2);
        $this->createProduct(ConstantsForTesting::PRODUCT_C_ID, 'productC', 3, 1);
        $this->createProduct(ConstantsForTesting::PRODUCT_D_ID, 'productD', 3, 2);
        $this->createProduct(ConstantsForTesting::PRODUCT_E_ID, 'productE', 3, 3);
        $this->createProduct(ConstantsForTesting::PRODUCT_G_ID, 'productG', 3, 3);

        $inventoryRepository->create([
            $this->inventory(ConstantsForTesting::PRODUCT_A_ID, 1),
            $this->inventory(ConstantsForTesting::PRODUCT_C_ID, 1),
            $this->inventory(ConstantsForTesting::PRODUCT_D_ID, 3),
            $this->inventory(ConstantsForTesting::PRODUCT_E_ID, 4),
            $this->inventory(ConstantsForTesting::PRODUCT_G_ID, 3),
        ], $context);

        $runId = $runService->startRun(TestDefaults::SALES_CHANNEL, 'inventory', [], $context);
        $messages = $inventorySyncManager->createMessages($salesChannel, $context, $runId);
        $messageDispatcher->bulkDispatch($messages, $runId);
        $messageBus->execute([$inventorySyncHandler]);

        $criteria = new Criteria();
        $criteria->addFilter(new EqualsFilter('salesChannelId', TestDefaults::SALES_CHANNEL));
        $inventoryStocks = [];
        foreach ($inventoryRepository->search($criteria, $context)->getEntities() as $inventory) {
            $inventoryStocks[$inventory->getProductId()] = $inventory->getStock();
        }

        // inventories saved correctly, product B added
        static::assertEquals([
            ConstantsForTesting::PRODUCT_A_ID => 1,
            ConstantsForTesting::PRODUCT_B_ID => 2,
            ConstantsForTesting::PRODUCT_C_ID => 0,
            ConstantsForTesting::PRODUCT_D_ID => 2,
            ConstantsForTesting::PRODUCT_E_ID => 2,
            ConstantsForTesting::PRODUCT_G_ID => 3,
        ], $inventoryStocks);

        $productStocks = [];
        foreach ($productRepository->search(new Criteria($productIds), $context)->getEntities() as $product) {
            $productStocks[$product->getId()] = $product->getStock();
        }

        // stock updated in product
        static::assertEquals([
            ConstantsForTesting::PRODUCT_A_ID => 2,
            ConstantsForTesting::PRODUCT_B_ID => 2,
            ConstantsForTesting::PRODUCT_C_ID => 2,
            ConstantsForTesting::PRODUCT_D_ID => 3,
            ConstantsForTesting::PRODUCT_E_ID => 2,
            ConstantsForTesting::PRODUCT_G_ID => 3,
        ], $productStocks);

        // inventory updated online
        $bulkChanges = $posClientFactory->getJsonBodies('POST');
        static::assertCount(1, $bulkChanges);
        $changes = (new BulkChanges())->assign($bulkChanges[0]);
        $expected = self::createExpectedBulkChanges();
        static::assertSame($expected->getReturnBalanceForLocationUuid(), $changes->getReturnBalanceForLocationUuid());
        static::assertEqualsCanonicalizing(\array_values($expected->getProductChanges()), \array_values($changes->getProductChanges()));
    }

    public function testDisabledInventoryStockManagement(): void
    {
        $messageDispatcher = new MessageDispatcher(new MessageBusMock(), static::createStub(Connection::class), new NativeClock());

        $productSelection = $this->createMock(ProductSelection::class);
        $productSelection->expects($this->never())->method('getSalesChannelContext');

        $salesChannelProductRepository = $this->createMock(SalesChannelRepository::class);
        $salesChannelProductRepository->expects($this->never())->method('searchIds');

        $inventoryContextFactory = $this->createMock(InventoryContextFactory::class);
        $inventoryContextFactory->expects($this->never())->method('getContext');

        $inventorySyncManager = new InventorySyncManager(
            $messageDispatcher,
            $productSelection,
            $salesChannelProductRepository,
            $inventoryContextFactory,
            false,
        );

        $messages = $inventorySyncManager->createMessages(
            PosSalesChannelFactory::create(),
            Context::createDefaultContext(),
            Uuid::randomHex()
        );

        static::assertCount(0, $messages);
    }

    private function createProduct(string $id, string $number, int $stock, int $availableStock): void
    {
        $this->getContainer()->get('product.repository')->create([[
            'id' => $id,
            'productNumber' => $number,
            'name' => $number,
            'stock' => $stock,
            'tax' => ['name' => 'tax', 'taxRate' => 19],
            'price' => [['currencyId' => Defaults::CURRENCY, 'gross' => 10.0, 'net' => 10.0, 'linked' => false]],
            'visibilities' => [['salesChannelId' => TestDefaults::SALES_CHANNEL, 'visibility' => ProductVisibilityDefinition::VISIBILITY_ALL]],
        ]], Context::createDefaultContext());

        // availableStock is write-protected, it is stock minus open orders
        $this->getContainer()->get(Connection::class)->executeStatement(
            'UPDATE `product` SET `available_stock` = :availableStock WHERE `id` = :id',
            ['availableStock' => $availableStock, 'id' => Uuid::fromHexToBytes($id)],
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function inventory(string $productId, int $stock): array
    {
        return [
            'salesChannelId' => TestDefaults::SALES_CHANNEL,
            'productId' => $productId,
            'productVersionId' => Defaults::LIVE_VERSION,
            'stock' => $stock,
        ];
    }

    private static function createExpectedBulkChanges(): BulkChanges
    {
        $expected = new BulkChanges();
        $expected->setReturnBalanceForLocationUuid(ConstantsForTesting::LOCATION_STORE);
        $variantChange = new VariantChange();
        $variantChange->setProductUuid(ConstantsForTesting::PRODUCT_B_ID_CONVERTED);
        $variantChange->setVariantUuid(ConstantsForTesting::PRODUCT_B_ID_VARIANT);
        $variantChange->setFromLocationUuid(ConstantsForTesting::LOCATION_SUPPLIER);
        $variantChange->setToLocationUuid(ConstantsForTesting::LOCATION_STORE);
        $variantChange->setChange(2);
        $productChange = new ProductChange();
        $productChange->setTrackingStatusChange(ProductChange::TRACKING_START);
        $productChange->setProductUuid(ConstantsForTesting::PRODUCT_B_ID_CONVERTED);
        $productChange->setVariantChanges([$variantChange]);
        $expected->addProductChange($productChange);
        $variantChange = new VariantChange();
        $variantChange->setProductUuid(ConstantsForTesting::PRODUCT_D_ID_CONVERTED);
        $variantChange->setVariantUuid(ConstantsForTesting::PRODUCT_D_ID_VARIANT);
        $variantChange->setFromLocationUuid(ConstantsForTesting::LOCATION_STORE);
        $variantChange->setToLocationUuid(ConstantsForTesting::LOCATION_BIN);
        $variantChange->setChange(1);
        $productChange = new ProductChange();
        $productChange->setTrackingStatusChange(ProductChange::TRACKING_NOCHANGE);
        $productChange->setProductUuid(ConstantsForTesting::PRODUCT_D_ID_CONVERTED);
        $productChange->setVariantChanges([$variantChange]);
        $expected->addProductChange($productChange);
        $variantChange = new VariantChange();
        $variantChange->setProductUuid(ConstantsForTesting::PRODUCT_E_ID_CONVERTED);
        $variantChange->setVariantUuid(ConstantsForTesting::PRODUCT_E_ID_VARIANT);
        $variantChange->setFromLocationUuid(ConstantsForTesting::LOCATION_STORE);
        $variantChange->setToLocationUuid(ConstantsForTesting::LOCATION_BIN);
        $variantChange->setChange(1);
        $productChange = new ProductChange();
        $productChange->setTrackingStatusChange(ProductChange::TRACKING_NOCHANGE);
        $productChange->setProductUuid(ConstantsForTesting::PRODUCT_E_ID_CONVERTED);
        $productChange->setVariantChanges([$variantChange]);
        $expected->addProductChange($productChange);
        $variantChange = new VariantChange();
        $variantChange->setProductUuid(ConstantsForTesting::PRODUCT_G_ID_CONVERTED);
        $variantChange->setVariantUuid(ConstantsForTesting::PRODUCT_G_ID_VARIANT);
        $variantChange->setFromLocationUuid(ConstantsForTesting::LOCATION_SUPPLIER);
        $variantChange->setToLocationUuid(ConstantsForTesting::LOCATION_STORE);
        $variantChange->setChange(2);
        $productChange = new ProductChange();
        $productChange->setTrackingStatusChange(ProductChange::TRACKING_START);
        $productChange->setProductUuid(ConstantsForTesting::PRODUCT_G_ID_CONVERTED);
        $productChange->setVariantChanges([$variantChange]);
        $expected->addProductChange($productChange);

        return $expected;
    }
}
