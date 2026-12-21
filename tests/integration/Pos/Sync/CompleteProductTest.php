<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Integration\Pos\Sync;

use Doctrine\DBAL\Connection;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response;
use Monolog\Logger;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use Psr\Log\NullLogger;
use Shopware\Core\Content\Product\Aggregate\ProductVisibility\ProductVisibilityDefinition;
use Shopware\Core\Content\Product\ProductCollection;
use Shopware\Core\Content\Product\SalesChannel\SalesChannelProductCollection;
use Shopware\Core\Content\Product\SalesChannel\SalesChannelProductEntity;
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
use Shopware\Core\System\SalesChannel\Context\AbstractSalesChannelContextFactory;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextService;
use Shopware\Core\System\SalesChannel\Entity\SalesChannelRepository;
use Shopware\Core\System\SalesChannel\SalesChannelDefinition;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;
use Shopware\Core\Test\TestDefaults;
use Swag\PayPal\Pos\Api\Product;
use Swag\PayPal\Pos\Api\Product\Presentation;
use Swag\PayPal\Pos\Api\Product\Variant;
use Swag\PayPal\Pos\Api\Product\Variant\Option;
use Swag\PayPal\Pos\Api\Product\VariantOptionDefinitions;
use Swag\PayPal\Pos\Api\Product\VariantOptionDefinitions\Definition\Property;
use Swag\PayPal\Pos\Api\Service\Converter\CategoryConverter;
use Swag\PayPal\Pos\Api\Service\Converter\OptionGroupConverter;
use Swag\PayPal\Pos\Api\Service\Converter\PresentationConverter;
use Swag\PayPal\Pos\Api\Service\Converter\PriceConverter;
use Swag\PayPal\Pos\Api\Service\Converter\UuidConverter;
use Swag\PayPal\Pos\Api\Service\Converter\VariantConverter;
use Swag\PayPal\Pos\Api\Service\MediaConverter;
use Swag\PayPal\Pos\Api\Service\MetadataGenerator;
use Swag\PayPal\Pos\Api\Service\ProductConverter;
use Swag\PayPal\Pos\DataAbstractionLayer\Entity\PosSalesChannelMediaCollection;
use Swag\PayPal\Pos\DataAbstractionLayer\Entity\PosSalesChannelProductCollection;
use Swag\PayPal\Pos\MessageQueue\Handler\Sync\ProductCleanupSyncHandler;
use Swag\PayPal\Pos\MessageQueue\Handler\Sync\ProductSingleSyncHandler;
use Swag\PayPal\Pos\MessageQueue\Handler\Sync\ProductVariantSyncHandler;
use Swag\PayPal\Pos\MessageQueue\Manager\ProductSyncManager;
use Swag\PayPal\Pos\MessageQueue\MessageDispatcher;
use Swag\PayPal\Pos\MessageQueue\MessageHydrator;
use Swag\PayPal\Pos\Resource\ImageResource;
use Swag\PayPal\Pos\Resource\ProductResource;
use Swag\PayPal\Pos\Sync\Context\ProductContext;
use Swag\PayPal\Pos\Sync\Context\ProductContextFactory;
use Swag\PayPal\Pos\Sync\ImageSyncer;
use Swag\PayPal\Pos\Sync\Product\DeletedUpdater;
use Swag\PayPal\Pos\Sync\Product\NewUpdater;
use Swag\PayPal\Pos\Sync\Product\OutdatedUpdater;
use Swag\PayPal\Pos\Sync\Product\UnsyncedChecker;
use Swag\PayPal\Pos\Sync\Product\Util\VariantInventoryCleaner;
use Swag\PayPal\Pos\Sync\ProductSelection;
use Swag\PayPal\Pos\Sync\ProductSyncer;
use Swag\PayPal\SwagPayPal;
use Swag\PayPal\Test\Integration\Pos\Mock\Client\_fixtures\GetProductsFixture;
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
class CompleteProductTest extends TestCase
{
    use DatabaseTransactionBehaviour;
    use KernelTestBehaviour;

    private const MEDIA_UPLOADED_URL = 'https://via.placeholder.com/500x500';
    private const MEDIA_A_ID = 'd7f9cc539a9c463ab95f15884872aad7';
    private const MEDIA_B_ID = '42e1a918149e4f599e16ca672e0f39e8';

    public function testProductSyncCreatesUpdatesAndRemovesProductsAndUploadsMedia(): void
    {
        $posClientFactory = new PosClientFactoryMock(static fn (RequestInterface $request): PromiseInterface => Create::promiseFor(
            $request->getMethod() === 'GET' ? new Response(200, [], \json_encode(GetProductsFixture::get(), \JSON_THROW_ON_ERROR)) : new Response()
        ));
        $productResource = new ProductResource($posClientFactory);
        /** @var EntityRepository<PosSalesChannelProductCollection> $posProductRepository */
        $posProductRepository = $this->getContainer()->get('swag_paypal_pos_sales_channel_product.repository');
        /** @var EntityRepository<PosSalesChannelMediaCollection> $posMediaRepository */
        $posMediaRepository = $this->getContainer()->get('swag_paypal_pos_sales_channel_media.repository');
        $posInventoryRepository = $this->getContainer()->get('swag_paypal_pos_sales_channel_inventory.repository');
        /** @var SalesChannelRepository<SalesChannelProductCollection> $salesChannelProductRepository */
        $salesChannelProductRepository = $this->getContainer()->get('sales_channel.product.repository');

        $salesChannelContextFactory = static::getContainer()->get('Shopware\Core\System\SalesChannel\Context\SalesChannelContextFactory');
        static::assertInstanceOf(AbstractSalesChannelContextFactory::class, $salesChannelContextFactory);

        $productConverter = new ProductConverter(
            new UuidConverter(),
            new CategoryConverter(new UuidConverter()),
            new VariantConverter(
                new UuidConverter(),
                new PriceConverter(),
                new PresentationConverter(),
                new NullLogger(),
            ),
            new OptionGroupConverter(),
            new PresentationConverter(),
            new MetadataGenerator(),
            new NullLogger(),
        );

        $messageBus = new MessageBusMock();
        $messageDispatcher = new MessageDispatcher($messageBus, static::createStub(Connection::class), new NativeClock());
        $messageHydrator = new MessageHydrator(static::createStub(SalesChannelContextService::class), new StaticEntityRepository([], new SalesChannelDefinition()));

        $runService = new RunServiceMock(
            $this->getContainer()->get('swag_paypal_pos_sales_channel_run.repository'),
            $this->getContainer()->get('swag_paypal_pos_sales_channel_run_log.repository'),
            static::createStub(Connection::class),
            new Logger('test'),
            new NativeClock()
        );

        $productSyncer = new ProductSyncer(
            $productConverter,
            new ProductContextFactory(
                $posProductRepository,
                $posMediaRepository
            ),
            new NewUpdater(
                $productResource,
                new NullLogger(),
                new VariantInventoryCleaner($posInventoryRepository)
            ),
            new OutdatedUpdater(
                $productResource,
                new NullLogger(),
                new VariantInventoryCleaner($posInventoryRepository)
            ),
            new DeletedUpdater(
                $productResource,
                new NullLogger(),
                new UuidConverter()
            ),
            new UnsyncedChecker(
                $productResource,
                new NullLogger(),
                new UuidConverter()
            )
        );

        $productSelection = new ProductSelection(
            $salesChannelProductRepository,
            static::createStub(ProductStreamBuilder::class),
            $salesChannelContextFactory
        );

        $productSyncManager = new ProductSyncManager(
            $messageDispatcher,
            $productSelection,
            $salesChannelProductRepository,
            new ImageSyncer(
                $posMediaRepository,
                new MediaConverter(),
                new ImageResource(new PosClientFactoryMock()),
                new NullLogger()
            )
        );

        $productVariantSyncHandler = new ProductVariantSyncHandler(
            $runService,
            new NullLogger(),
            $messageDispatcher,
            $messageHydrator,
            $productSelection,
            $salesChannelProductRepository,
            $productSyncer
        );

        $productSingleSyncHandler = new ProductSingleSyncHandler(
            $runService,
            new NullLogger(),
            $messageDispatcher,
            $messageHydrator,
            $productSelection,
            $salesChannelProductRepository,
            $productSyncer
        );

        $productCleanupSyncHandler = new ProductCleanupSyncHandler(
            $runService,
            new NullLogger(),
            $messageDispatcher,
            $messageHydrator,
            $productSelection,
            $salesChannelProductRepository,
            $productSyncer,
            $this->getContainer()->get('swag_paypal_pos_sales_channel.repository')
        );

        $context = Context::createDefaultContext();
        $salesChannel = PosSalesChannelFactory::create();
        $currency = $salesChannel->getCurrency();
        static::assertNotNull($currency);
        $mediaCId = Uuid::randomHex();
        $this->createMedia([self::MEDIA_A_ID, self::MEDIA_B_ID, $mediaCId]);

        /*
          * A - unchanged
          * B - new (with variants A, B)
          * C - new (simple), with non-uploaded media
          * D - updated (simple)
          * E - updated (with variants C, D), with uploaded media
          * F - removed
          * G - manually added to Zettle
          */
        $optionIds = [Uuid::randomHex(), Uuid::randomHex()];
        $this->getContainer()->get('property_group.repository')->create([[
            'name' => 'group',
            'options' => [
                ['id' => $optionIds[0], 'name' => 'option0'],
                ['id' => $optionIds[1], 'name' => 'option1'],
            ],
        ]], $context);
        $configuratorSettings = [['optionId' => $optionIds[0]], ['optionId' => $optionIds[1]]];

        $this->getContainer()->get('product.repository')->create([
            $this->createProductPayload(ConstantsForTesting::PRODUCT_A_ID, 'productA'),
            $this->createProductPayload(ConstantsForTesting::PRODUCT_B_ID, 'productB') + [
                'configuratorSettings' => $configuratorSettings,
                'children' => [
                    $this->createVariantPayload(ConstantsForTesting::VARIANT_A_ID, 'productB_variantA', $optionIds[0]),
                    $this->createVariantPayload(ConstantsForTesting::VARIANT_B_ID, 'productB_variantB', $optionIds[1]),
                ],
            ],
            $this->createProductPayload(ConstantsForTesting::PRODUCT_C_ID, 'productC') + $this->createCoverPayload(self::MEDIA_B_ID),
            $this->createProductPayload(ConstantsForTesting::PRODUCT_D_ID, 'productD'),
            $this->createProductPayload(ConstantsForTesting::PRODUCT_E_ID, 'productE') + [
                'configuratorSettings' => $configuratorSettings,
                'children' => [
                    $this->createVariantPayload(ConstantsForTesting::VARIANT_C_ID, 'productE_variantC', $optionIds[0]) + $this->createCoverPayload(self::MEDIA_A_ID),
                    $this->createVariantPayload(ConstantsForTesting::VARIANT_D_ID, 'productE_variantD', $optionIds[1]) + $this->createCoverPayload(self::MEDIA_A_ID),
                ],
            ],
        ], $context);

        $criteria = new Criteria();
        $productSelection->addAssociations($criteria);
        $products = $salesChannelProductRepository->search($criteria, $productSelection->getSalesChannelContext($salesChannel))->getEntities();
        static::assertCount(9, $products);
        $productA = $products->get(ConstantsForTesting::PRODUCT_A_ID);
        $productB = $products->get(ConstantsForTesting::PRODUCT_B_ID);
        $variantA = $products->get(ConstantsForTesting::VARIANT_A_ID);
        $variantB = $products->get(ConstantsForTesting::VARIANT_B_ID);
        $productC = $products->get(ConstantsForTesting::PRODUCT_C_ID);
        $productD = $products->get(ConstantsForTesting::PRODUCT_D_ID);
        $productE = $products->get(ConstantsForTesting::PRODUCT_E_ID);
        $variantC = $products->get(ConstantsForTesting::VARIANT_C_ID);
        $variantD = $products->get(ConstantsForTesting::VARIANT_D_ID);
        static::assertInstanceOf(SalesChannelProductEntity::class, $productA);
        static::assertInstanceOf(SalesChannelProductEntity::class, $productB);
        static::assertInstanceOf(SalesChannelProductEntity::class, $variantA);
        static::assertInstanceOf(SalesChannelProductEntity::class, $variantB);
        static::assertInstanceOf(SalesChannelProductEntity::class, $productC);
        static::assertInstanceOf(SalesChannelProductEntity::class, $productD);
        static::assertInstanceOf(SalesChannelProductEntity::class, $productE);
        static::assertInstanceOf(SalesChannelProductEntity::class, $variantC);
        static::assertInstanceOf(SalesChannelProductEntity::class, $variantD);

        // create current checksum for unchanged product A
        $convertedGroupingA = $productConverter->convertShopwareProducts(
            new ProductCollection([$productA]),
            $currency,
            new ProductContext($salesChannel, new PosSalesChannelProductCollection([]), new PosSalesChannelMediaCollection([]), $context)
        )->first();
        static::assertNotNull($convertedGroupingA);

        $posProductRepository->create([
            $this->createProductState(ConstantsForTesting::PRODUCT_A_ID, $convertedGroupingA->getProduct()),
            $this->createProductState(ConstantsForTesting::PRODUCT_D_ID, new Product()),
            $this->createProductState(ConstantsForTesting::PRODUCT_E_ID, new Product()),
            $this->createProductState(ConstantsForTesting::PRODUCT_F_ID, new Product()),
        ], $context);

        $posMediaRepository->create([
            [
                'salesChannelId' => TestDefaults::SALES_CHANNEL,
                'mediaId' => self::MEDIA_A_ID,
                'lookupKey' => 'lookupKey',
                'url' => self::MEDIA_UPLOADED_URL,
            ],
            [
                'salesChannelId' => TestDefaults::SALES_CHANNEL,
                'mediaId' => $mediaCId,
            ],
        ], $context);

        $runId = $runService->startRun(TestDefaults::SALES_CHANNEL, 'product', [], $context);
        $messages = $productSyncManager->createMessages($salesChannel, $context, $runId);

        $messageDispatcher->bulkDispatch($messages, $runId);
        $messageBus->execute([
            $productSingleSyncHandler,
            $productVariantSyncHandler,
            $productCleanupSyncHandler,
        ]);

        $salesChannelCriteria = new Criteria();
        $salesChannelCriteria->addFilter(new EqualsFilter('salesChannelId', TestDefaults::SALES_CHANNEL));

        $checksums = [];
        foreach ($posProductRepository->search($salesChannelCriteria, $context)->getEntities() as $productState) {
            $checksums[$productState->getProductId()] = $productState->getChecksum();
        }
        static::assertCount(5, $checksums);
        static::assertArrayNotHasKey(ConstantsForTesting::PRODUCT_F_ID, $checksums);
        static::assertSame($convertedGroupingA->getProduct()->generateChecksum(), $checksums[ConstantsForTesting::PRODUCT_A_ID]);
        static::assertNotSame((new Product())->generateChecksum(), $checksums[ConstantsForTesting::PRODUCT_D_ID]);
        static::assertNotSame((new Product())->generateChecksum(), $checksums[ConstantsForTesting::PRODUCT_E_ID]);

        $deletedUuids = [];
        foreach ($posClientFactory->getRequests('DELETE') as $request) {
            \array_push($deletedUuids, ...\explode('&', \str_replace('uuid=', '', $request->getUri()->getQuery())));
        }
        static::assertEqualsCanonicalizing(
            [ConstantsForTesting::PRODUCT_F_ID_CONVERTED, ConstantsForTesting::PRODUCT_G_ID_CONVERTED],
            $deletedUuids
        );

        $createdProducts = $posClientFactory->getJsonBodies('POST');
        $updatedProducts = $posClientFactory->getJsonBodies('PUT');

        static::assertEquals(
            self::sortLists(self::toJson($this->createConvertedProduct($productB, $variantA, $variantB))),
            self::sortLists($createdProducts[1])
        );
        $productC->assign(['cover' => null]);
        static::assertEquals(self::toJson($this->createConvertedProduct($productC, $productC)), $createdProducts[0]);
        static::assertEquals(self::toJson($this->createConvertedProduct($productD, $productD)), $updatedProducts[0]);
        static::assertEquals(
            self::sortLists(self::toJson($this->createConvertedProduct($productE, $variantC, $variantD))),
            self::sortLists($updatedProducts[1])
        );
        static::assertCount(2, $createdProducts);
        static::assertCount(2, $updatedProducts);

        $mediaIds = [];
        foreach ($posMediaRepository->search($salesChannelCriteria, $context)->getEntities() as $posMedia) {
            $mediaIds[] = $posMedia->getMediaId();
        }
        static::assertEqualsCanonicalizing([self::MEDIA_A_ID, self::MEDIA_B_ID], $mediaIds);
    }

    /**
     * @param list<string> $mediaIds
     */
    private function createMedia(array $mediaIds): void
    {
        Context::createDefaultContext()->scope(Context::SYSTEM_SCOPE, function (Context $context) use ($mediaIds): void {
            $this->getContainer()->get('media.repository')->create(\array_map(static fn (string $id) => [
                'id' => $id,
                'mimeType' => 'image/jpeg',
                'fileName' => 'image',
                'fileExtension' => 'jpg',
                'path' => 'image.jpg',
            ], $mediaIds), $context);
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function createProductPayload(string $id, string $name): array
    {
        return [
            'id' => $id,
            'productNumber' => $name,
            'name' => $name,
            'description' => ConstantsForTesting::PRODUCT_DESCRIPTION,
            'stock' => 1,
            'tax' => ['name' => 'tax', 'taxRate' => 19],
            'price' => [$this->createPrice(ConstantsForTesting::PRODUCT_PRICE)],
            'purchasePrices' => [$this->createPrice(ConstantsForTesting::PRODUCT_PRICE * 2)],
            'categories' => [['name' => 'category']],
            'visibilities' => [['salesChannelId' => TestDefaults::SALES_CHANNEL, 'visibility' => ProductVisibilityDefinition::VISIBILITY_ALL]],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function createVariantPayload(string $id, string $name, string $optionId): array
    {
        return [
            'id' => $id,
            'productNumber' => $name,
            'name' => $name,
            'description' => ConstantsForTesting::PRODUCT_DESCRIPTION,
            'stock' => 1,
            'options' => [['id' => $optionId]],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function createCoverPayload(string $mediaId): array
    {
        $productMediaId = Uuid::randomHex();

        return [
            'media' => [['id' => $productMediaId, 'mediaId' => $mediaId, 'position' => 0]],
            'coverId' => $productMediaId,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function createPrice(float $gross): array
    {
        return ['currencyId' => Defaults::CURRENCY, 'gross' => $gross, 'net' => $gross / 1.19, 'linked' => false];
    }

    /**
     * @return array<mixed>
     */
    private static function toJson(Product $product): array
    {
        return (array) \json_decode(\json_encode($product, \JSON_THROW_ON_ERROR), true, flags: \JSON_THROW_ON_ERROR);
    }

    /**
     * @param array<mixed> $data
     *
     * @return array<mixed>
     */
    private static function sortLists(array $data): array
    {
        foreach ($data as $key => $value) {
            if (\is_array($value)) {
                $data[$key] = self::sortLists($value);
            }
        }

        if (\array_is_list($data)) {
            \usort($data, static fn (mixed $a, mixed $b) => \json_encode($a) <=> \json_encode($b));
        }

        return $data;
    }

    /**
     * @return array<string, mixed>
     */
    private function createProductState(string $productId, Product $product): array
    {
        return [
            'salesChannelId' => TestDefaults::SALES_CHANNEL,
            'productId' => $productId,
            'productVersionId' => Defaults::LIVE_VERSION,
            'checksum' => $product->generateChecksum(),
        ];
    }

    private function createConvertedProduct(SalesChannelProductEntity $productEntity, SalesChannelProductEntity ...$variants): Product
    {
        $uuidConverter = new UuidConverter();
        $categories = $productEntity->getCategories();
        static::assertNotNull($categories);
        $category = $categories->first();
        static::assertNotNull($category);
        $presentation = new Presentation();
        $presentation->setImageUrl(self::MEDIA_UPLOADED_URL);

        $product = new Product();
        $product->assign([
            'uuid' => $uuidConverter->convertUuidToV1($productEntity->getId()),
            'name' => $productEntity->getName(),
            'description' => ConstantsForTesting::PRODUCT_DESCRIPTION,
            'category' => [
                'uuid' => $uuidConverter->convertUuidToV1($category->getId()),
                'name' => $category->getName(),
            ],
            'vatPercentage' => 19.0,
            'metadata' => [
                'inPos' => true,
                'source' => [
                    'external' => true,
                    'name' => SwagPayPal::POS_PARTNER_IDENTIFIER,
                ],
            ],
        ]);
        if ($productEntity->getCover() !== null) {
            $product->setPresentation($presentation);
        }

        $isWithoutVariants = \count($variants) === 1 && \current($variants) === $productEntity;
        if (!$isWithoutVariants) {
            $product->setVariantOptionDefinitions(new VariantOptionDefinitions());
            $product->getVariantOptionDefinitions()?->assign([
                'definitions' => [[
                    'name' => 'group',
                    'properties' => [
                        (new Property())->assign(['value' => 'option0']),
                        (new Property())->assign(['value' => 'option1']),
                    ],
                ]],
            ]);
        }

        foreach ($variants as $variantEntity) {
            $variant = new Variant();
            $variant->assign([
                'uuid' => $uuidConverter->convertUuidToV1($isWithoutVariants ? $uuidConverter->incrementUuid($variantEntity->getId()) : $variantEntity->getId()),
                'name' => $variantEntity->getName(),
                'description' => $variantEntity->getDescription(),
                'sku' => $variantEntity->getProductNumber(),
                'barcode' => $variantEntity->getEan(),
                'price' => [
                    'amount' => ConstantsForTesting::PRODUCT_PRICE_CONVERTED,
                    'currencyId' => 'EUR',
                ],
                'costPrice' => [
                    'amount' => ConstantsForTesting::PRODUCT_PRICE_CONVERTED * 2,
                    'currencyId' => 'EUR',
                ],
            ]);
            foreach ($variantEntity->getOptions() ?? [] as $shopwareOption) {
                $option = new Option();
                $option->setName((string) ($shopwareOption->getGroup()?->getTranslation('name') ?? $shopwareOption->getGroup()?->getName() ?? ''));
                $option->setValue((string) ($shopwareOption->getTranslation('name') ?? $shopwareOption->getName() ?? ''));
                $variant->addOption($option);
            }
            if ($variantEntity->getCover() !== null) {
                $variant->setPresentation($presentation);
            }
            $product->addVariant($variant);
        }

        return $product;
    }
}
