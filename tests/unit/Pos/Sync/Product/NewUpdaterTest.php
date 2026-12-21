<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Unit\Pos\Sync\Product;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Shopware\Core\Content\Product\ProductCollection;
use Shopware\Core\Content\Product\SalesChannel\SalesChannelProductEntity;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Swag\PayPal\Pos\Api\Error\PosApiError;
use Swag\PayPal\Pos\Api\Exception\PosApiException;
use Swag\PayPal\Pos\Api\Product;
use Swag\PayPal\Pos\Resource\ProductResource;
use Swag\PayPal\Pos\Sync\Context\ProductContext;
use Swag\PayPal\Pos\Sync\Product\NewUpdater;
use Swag\PayPal\Pos\Sync\Product\Util\ProductGroupingCollection;
use Swag\PayPal\Pos\Sync\Product\Util\VariantInventoryCleaner;
use Swag\PayPal\Test\Integration\Pos\Mock\ProductContextMock;
use Swag\PayPal\Test\Unit\Pos\Helper\PosSalesChannelFactory;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(NewUpdater::class)]
class NewUpdaterTest extends TestCase
{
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
     * @var MockObject&VariantInventoryCleaner
     */
    private VariantInventoryCleaner $inventoryCleaner;

    protected function setUp(): void
    {
        $context = Context::createDefaultContext();
        $salesChannel = PosSalesChannelFactory::create();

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
        $this->inventoryCleaner = $this->createMock(VariantInventoryCleaner::class);
    }

    public function testNewProductIsCreatedAtPos(): void
    {
        $updater = new NewUpdater($this->productResource, $this->logger, $this->inventoryCleaner);
        $this->productContext->setUpdateStatus(ProductContext::PRODUCT_NEW);

        $this->productResource->expects($this->once())->method('createProduct');
        $this->productResource->expects($this->never())->method('updateProduct');
        $this->productResource->expects($this->never())->method('deleteProducts');
        $this->logger->expects($this->once())->method('info');

        $this->inventoryCleaner->expects($this->once())->method('removeVariantsLeftOut');
        $updater->update($this->productGroupingCollection, $this->productContext);

        static::assertCount(1, $this->productContext->getProductChanges());
        static::assertCount(0, $this->productContext->getProductRemovals());
    }

    public function testNewProductButExistsAtPos(): void
    {
        $updater = new NewUpdater($this->productResource, $this->logger, $this->inventoryCleaner);
        $this->productContext->setUpdateStatus(ProductContext::PRODUCT_NEW);

        $error = new PosApiError();
        $error->assign([
            'errorType' => PosApiError::ERROR_TYPE_ITEM_ALREADY_EXISTS,
            'developerMessage' => PosApiError::ERROR_TYPE_ITEM_ALREADY_EXISTS,
            'violations' => [], ]);
        $this->productResource->method('createProduct')->willThrowException(
            new PosApiException($error)
        );

        $this->productResource->expects($this->once())->method('createProduct');
        $this->productResource->expects($this->never())->method('updateProduct');
        $this->productResource->expects($this->never())->method('deleteProducts');
        $this->logger->expects($this->once())->method('notice');

        $this->inventoryCleaner->expects($this->never())->method('removeVariantsLeftOut');
        $updater->update($this->productGroupingCollection, $this->productContext);

        static::assertCount(1, $this->productContext->getProductChanges());
        static::assertSame('0', $this->productContext->getProductChanges()[0]['checksum']);
        static::assertCount(0, $this->productContext->getProductRemovals());
    }

    public function testNewProductCreationError(): void
    {
        $updater = new NewUpdater($this->productResource, $this->logger, $this->inventoryCleaner);
        $this->productContext->setUpdateStatus(ProductContext::PRODUCT_NEW);

        $error = new PosApiError();
        $error->assign([
            'developerMessage' => 'anyError',
            'violations' => [], ]);
        $this->productResource->method('createProduct')->willThrowException(
            new PosApiException($error)
        );

        $this->logger->expects($this->once())->method('error');
        $this->inventoryCleaner->expects($this->never())->method('removeVariantsLeftOut');
        $updater->update($this->productGroupingCollection, $this->productContext);
    }

    public static function dataProviderUnwantedStatus(): array
    {
        return [
            [ProductContext::PRODUCT_OUTDATED],
            [ProductContext::PRODUCT_CURRENT],
        ];
    }

    #[DataProvider('dataProviderUnwantedStatus')]
    public function testAnyOtherProduct(int $unwantedStatus): void
    {
        $updater = new NewUpdater($this->productResource, $this->logger, $this->inventoryCleaner);
        $this->productContext->setUpdateStatus($unwantedStatus);

        $this->productResource->expects($this->never())->method('createProduct');
        $this->productResource->expects($this->never())->method('updateProduct');
        $this->productResource->expects($this->never())->method('deleteProducts');

        $updater->update($this->productGroupingCollection, $this->productContext);

        static::assertCount(0, $this->productContext->getProductChanges());
        static::assertCount(0, $this->productContext->getProductRemovals());
    }
}
