<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Unit\Pos\Sync\Product;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Swag\PayPal\Pos\Api\Error\PosApiError;
use Swag\PayPal\Pos\Api\Exception\PosApiException;
use Swag\PayPal\Pos\Api\Product;
use Swag\PayPal\Pos\Api\Service\Converter\UuidConverter;
use Swag\PayPal\Pos\DataAbstractionLayer\Entity\PosSalesChannelEntity;
use Swag\PayPal\Pos\DataAbstractionLayer\Entity\PosSalesChannelProductEntity;
use Swag\PayPal\Pos\Resource\ProductResource;
use Swag\PayPal\Pos\Sync\Product\UnsyncedChecker;
use Swag\PayPal\Test\Integration\Pos\Mock\ProductContextMock;
use Swag\PayPal\Test\Unit\Pos\Helper\PosSalesChannelFactory;
use Swag\PayPal\Util\Log\Log;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(UnsyncedChecker::class)]
class UnsyncedCheckerTest extends TestCase
{
    private ProductContextMock $productContext;

    private PosSalesChannelProductEntity $posProductEntity;

    private Product $posProduct;

    /**
     * @var MockObject&ProductResource
     */
    private ProductResource $productResource;

    /**
     * @var MockObject&LoggerInterface
     */
    private LoggerInterface $logger;

    protected function setUp(): void
    {
        $context = Context::createDefaultContext();
        $salesChannel = PosSalesChannelFactory::create();

        $this->posProductEntity = new PosSalesChannelProductEntity();
        $this->posProductEntity->setSalesChannelId($salesChannel->getId());
        $this->posProductEntity->setProductId(Uuid::randomHex());
        $this->posProductEntity->setProductVersionId(Uuid::randomHex());
        $this->posProductEntity->setUniqueIdentifier(Uuid::randomHex());
        $this->posProductEntity->setChecksum('aChecksum');

        $this->posProduct = new Product();
        $this->posProduct->setUuid((new UuidConverter())->convertUuidToV1($this->posProductEntity->getProductId()));

        $this->productContext = new ProductContextMock($salesChannel, $context, null);
        $this->productContext->getPosSalesChannel()->setReplace(PosSalesChannelEntity::REPLACE_ONE_TIME);

        $this->productResource = $this->createMock(ProductResource::class);
        $this->logger = $this->createMock(LoggerInterface::class);
    }

    public function testUnsyncedProductAtPosIsDeleted(): void
    {
        $this->productResource->method('getProducts')->willReturn([$this->posProduct]);

        $updater = new UnsyncedChecker($this->productResource, $this->logger, new UuidConverter());

        $this->productResource->expects($this->once())->method('deleteProducts')->with(
            $this->productContext->getPosSalesChannel(),
            [$this->posProduct->getUuid()],
        );
        $this->logger->expects($this->once())->method('info')->with(
            static::anything(),
            ['productIds' => $this->posProduct->getUuid()],
        );
        $updater->checkForUnsynced([], $this->productContext);
    }

    public function testOnlyTheUnsyncedProductsAreDeleted(): void
    {
        $syncedProductId = Uuid::randomHex();
        $firstUnsynced = $this->createPosProduct(Uuid::randomHex());
        $secondUnsynced = $this->createPosProduct(Uuid::randomHex());
        $this->productContext->getPosProductCollection()->add($this->posProductEntity);
        $this->productResource->method('getProducts')->willReturn([
            $this->createPosProduct($syncedProductId),
            $firstUnsynced,
            $this->posProduct,
            $secondUnsynced,
        ]);

        $updater = new UnsyncedChecker($this->productResource, $this->logger, new UuidConverter());

        $this->productResource->expects($this->once())->method('deleteProducts')->with(
            $this->productContext->getPosSalesChannel(),
            [$firstUnsynced->getUuid(), $secondUnsynced->getUuid()],
        );
        $this->logger->expects($this->once())->method('info')->with(
            static::anything(),
            ['productIds' => $firstUnsynced->getUuid() . ', ' . $secondUnsynced->getUuid()],
        );
        $updater->checkForUnsynced([$syncedProductId], $this->productContext);
    }

    public function testSyncedProductInSalesChannel(): void
    {
        $this->productResource->method('getProducts')->willReturn([$this->posProduct]);

        $updater = new UnsyncedChecker($this->productResource, $this->logger, new UuidConverter());

        $this->productResource->expects($this->never())->method('deleteProducts');
        $updater->checkForUnsynced([$this->posProductEntity->getProductId()], $this->productContext);
    }

    public function testSyncedProductInLog(): void
    {
        $this->productResource->method('getProducts')->willReturn([$this->posProduct]);
        $this->productContext->getPosProductCollection()->add($this->posProductEntity);

        $updater = new UnsyncedChecker($this->productResource, $this->logger, new UuidConverter());

        $this->productResource->expects($this->never())->method('deleteProducts');
        $updater->checkForUnsynced([], $this->productContext);
    }

    public function testUnsyncedProductWithReplaceDisabled(): void
    {
        $this->productResource->method('getProducts')->willReturn([$this->posProduct]);
        $this->productContext->getPosSalesChannel()->setReplace(PosSalesChannelEntity::REPLACE_OFF);

        $updater = new UnsyncedChecker($this->productResource, $this->logger, new UuidConverter());

        $this->productResource->expects($this->never())->method('deleteProducts');
        $updater->checkForUnsynced([], $this->productContext);
    }

    public function testUnsyncedProductDeletionError(): void
    {
        $this->productResource->method('getProducts')->willReturn([$this->posProduct]);

        $updater = new UnsyncedChecker($this->productResource, $this->logger, new UuidConverter());

        $error = new PosApiError();
        $error->assign([
            'developerMessage' => 'anyError',
            'violations' => [], ]);
        $exception = new PosApiException($error);
        $this->productResource->method('deleteProducts')->willThrowException($exception);

        $this->logger->expects($this->once())->method('warning')->with(static::anything(), [Log::EXCEPTION => $exception]);
        $updater->checkForUnsynced([], $this->productContext);
    }

    private function createPosProduct(string $productId): Product
    {
        $posProduct = new Product();
        $posProduct->setUuid((new UuidConverter())->convertUuidToV1($productId));

        return $posProduct;
    }
}
