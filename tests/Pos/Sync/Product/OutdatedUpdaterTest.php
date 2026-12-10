<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Pos\Sync\Product;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Shopware\Core\Content\Product\ProductCollection;
use Shopware\Core\Content\Product\SalesChannel\SalesChannelProductEntity;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\DatabaseTransactionBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Swag\PayPal\Pos\Api\Error\PosApiError;
use Swag\PayPal\Pos\Api\Exception\PosApiException;
use Swag\PayPal\Pos\Api\Product;
use Swag\PayPal\Pos\DataAbstractionLayer\Entity\PosSalesChannelInventoryCollection;
use Swag\PayPal\Pos\Resource\ProductResource;
use Swag\PayPal\Pos\Sync\Context\ProductContext;
use Swag\PayPal\Pos\Sync\Product\OutdatedUpdater;
use Swag\PayPal\Pos\Sync\Product\Util\ProductGroupingCollection;
use Swag\PayPal\Test\Pos\Mock\ProductContextMock;

/**
 * @internal
 */
#[Package('checkout')]
class OutdatedUpdaterTest extends AbstractTestProductSync
{
    use DatabaseTransactionBehaviour;

    private ProductContextMock $productContext;

    private ProductGroupingCollection $productGroupingCollection;

    /**
     * @var MockObject&ProductResource
     */
    private ProductResource $productResource;

    /**
     * @var MockObject&LoggerInterface
     */
    private LoggerInterface $logger;

    /**
     * @var EntityRepository<PosSalesChannelInventoryCollection>
     */
    private EntityRepository $inventoryRepository;

    protected function setUp(): void
    {
        $context = Context::createDefaultContext();
        $salesChannel = $this->getSalesChannel($context);

        $this->productContext = new ProductContextMock($salesChannel, $context);

        $productEntity = new SalesChannelProductEntity();
        $productEntity->setId(Uuid::randomHex());
        $productEntity->setVersionId(Uuid::randomHex());

        $this->productGroupingCollection = new ProductGroupingCollection();
        $this->productGroupingCollection->addProducts(new ProductCollection([$productEntity]));
        $grouping = $this->productGroupingCollection->first();
        if ($grouping !== null) {
            $grouping->setProduct(new Product());
        }

        $this->productResource = $this->createMock(ProductResource::class);
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->inventoryRepository = static::getContainer()->get('swag_paypal_pos_sales_channel_inventory.repository');
    }

    public function testOutdatedProduct(): void
    {
        $updater = new OutdatedUpdater($this->productResource, $this->logger, $this->inventoryRepository);
        $this->productContext->setUpdateStatus(ProductContext::PRODUCT_OUTDATED);

        $this->productResource->expects($this->never())->method('createProduct');
        $this->productResource->expects($this->once())->method('updateProduct');
        $this->productResource->expects($this->never())->method('deleteProducts');
        $this->logger->expects($this->once())->method('info');

        $updater->update($this->productGroupingCollection, $this->productContext);

        static::assertCount(1, $this->productContext->getProductChanges());
        static::assertCount(0, $this->productContext->getProductRemovals());
    }

    public function testOutdatedProductButNotExistsAtPos(): void
    {
        $updater = new OutdatedUpdater($this->productResource, $this->logger, $this->inventoryRepository);
        $this->productContext->setUpdateStatus(ProductContext::PRODUCT_OUTDATED);

        $error = new PosApiError();
        $error->assign([
            'errorType' => PosApiError::ERROR_TYPE_ENTITY_NOT_FOUND,
            'developerMessage' => PosApiError::ERROR_TYPE_ENTITY_NOT_FOUND,
            'violations' => [], ]);
        $this->productResource->method('updateProduct')->willThrowException(
            new PosApiException($error)
        );

        $this->productResource->expects($this->never())->method('createProduct');
        $this->productResource->expects($this->once())->method('updateProduct');
        $this->productResource->expects($this->never())->method('deleteProducts');
        $this->logger->expects($this->once())->method('notice');

        $updater->update($this->productGroupingCollection, $this->productContext);

        static::assertCount(0, $this->productContext->getProductChanges());
        static::assertCount(1, $this->productContext->getProductRemovals());
    }

    public function testOutdatedProductUpdateError(): void
    {
        $updater = new OutdatedUpdater($this->productResource, $this->logger, $this->inventoryRepository);
        $this->productContext->setUpdateStatus(ProductContext::PRODUCT_OUTDATED);

        $error = new PosApiError();
        $error->assign([
            'developerMessage' => 'anyError',
            'violations' => [], ]);
        $this->productResource->method('updateProduct')->willThrowException(
            new PosApiException($error)
        );

        $this->logger->expects($this->once())->method('error');
        $updater->update($this->productGroupingCollection, $this->productContext);
    }

    public function testOutdatedProductRemovesInventoryOfVariantsLeftOut(): void
    {
        $context = Context::createDefaultContext();
        $parentId = Uuid::randomHex();
        $sentId = Uuid::randomHex();
        $leftOutId = Uuid::randomHex();
        static::getContainer()->get('product.repository')->create([[
            'id' => $parentId,
            'productNumber' => Uuid::randomHex(),
            'stock' => 10,
            'name' => 'Parent',
            'tax' => ['name' => 'test', 'taxRate' => 19],
            'price' => [['currencyId' => Defaults::CURRENCY, 'gross' => 10, 'net' => 10, 'linked' => false]],
            'children' => [
                ['id' => $sentId, 'productNumber' => Uuid::randomHex(), 'stock' => 10],
                ['id' => $leftOutId, 'productNumber' => Uuid::randomHex(), 'stock' => 10],
            ],
        ]], $context);

        $salesChannelId = $this->productContext->getSalesChannel()->getId();
        $this->inventoryRepository->create(\array_map(static fn (string $productId) => [
            'salesChannelId' => $salesChannelId,
            'productId' => $productId,
            'productVersionId' => Defaults::LIVE_VERSION,
            'stock' => 10,
        ], [$parentId, $sentId, $leftOutId]), $context);

        $sentVariant = new SalesChannelProductEntity();
        $sentVariant->setId($sentId);
        $sentVariant->setVersionId(Defaults::LIVE_VERSION);
        $sentVariant->setParentId($parentId);
        $productGroupingCollection = new ProductGroupingCollection();
        $productGroupingCollection->addProducts(new ProductCollection([$sentVariant]));
        $productGroupingCollection->first()?->setProduct(new Product());

        $this->productContext->setUpdateStatus(ProductContext::PRODUCT_OUTDATED);
        $updater = new OutdatedUpdater($this->productResource, $this->logger, $this->inventoryRepository);
        $updater->update($productGroupingCollection, $this->productContext);

        $criteria = new Criteria();
        $criteria->addFilter(new EqualsFilter('salesChannelId', $salesChannelId));
        $remaining = $this->inventoryRepository->search($criteria, $context)->getEntities()->map(
            static fn ($inventory) => $inventory->getProductId()
        );
        static::assertEqualsCanonicalizing([$parentId, $sentId], \array_values($remaining));
    }

    public static function dataProviderUnwantedStatus(): array
    {
        return [
            [ProductContext::PRODUCT_NEW],
            [ProductContext::PRODUCT_CURRENT],
        ];
    }

    #[DataProvider('dataProviderUnwantedStatus')]
    public function testAnyOtherProduct(int $unwantedStatus): void
    {
        $updater = new OutdatedUpdater($this->productResource, $this->logger, $this->inventoryRepository);
        $this->productContext->setUpdateStatus($unwantedStatus);

        $this->productResource->expects($this->never())->method('createProduct');
        $this->productResource->expects($this->never())->method('updateProduct');
        $this->productResource->expects($this->never())->method('deleteProducts');

        $updater->update($this->productGroupingCollection, $this->productContext);

        static::assertCount(0, $this->productContext->getProductChanges());
        static::assertCount(0, $this->productContext->getProductRemovals());
    }
}
