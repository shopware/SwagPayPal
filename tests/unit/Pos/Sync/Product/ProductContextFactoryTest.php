<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Unit\Pos\Sync\Product;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Media\MediaEntity;
use Shopware\Core\Content\Product\SalesChannel\SalesChannelProductEntity;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;
use Shopware\Core\Test\TestDefaults;
use Swag\PayPal\Pos\Api\Product;
use Swag\PayPal\Pos\DataAbstractionLayer\Entity\PosSalesChannelMediaCollection;
use Swag\PayPal\Pos\DataAbstractionLayer\Entity\PosSalesChannelMediaDefinition;
use Swag\PayPal\Pos\DataAbstractionLayer\Entity\PosSalesChannelMediaEntity;
use Swag\PayPal\Pos\DataAbstractionLayer\Entity\PosSalesChannelProductCollection;
use Swag\PayPal\Pos\DataAbstractionLayer\Entity\PosSalesChannelProductDefinition;
use Swag\PayPal\Pos\DataAbstractionLayer\Entity\PosSalesChannelProductEntity;
use Swag\PayPal\Pos\Sync\Context\ProductContext;
use Swag\PayPal\Pos\Sync\Context\ProductContextFactory;
use Swag\PayPal\Test\Unit\Pos\Helper\PosSalesChannelFactory;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(ProductContextFactory::class)]
class ProductContextFactoryTest extends TestCase
{
    private const IMAGE_MEDIA_ID_EXISTING = 'existingMediaId';
    private const IMAGE_MEDIA_ID_NEW = 'newMediaId';
    private const IMAGE_URL = 'https://image.izettle.com/product/BJfd5OBOEemBrw-6zpwgaA-F1EGGBqgEeq0Zcced6LHlQ.jpeg';
    private const IMAGE_LOOKUP_KEY = 'BJfd5OBOEemBrw-6zpwgaA-F1EGGBqgEeq0Zcced6LHlQ';

    public static function dataProviderCheckForUpdate(): array
    {
        return [
            ['The name', 'The name', ProductContext::PRODUCT_CURRENT],
            ['The old name', 'The new name', ProductContext::PRODUCT_OUTDATED],
            [null, 'No name', ProductContext::PRODUCT_NEW],
        ];
    }

    #[DataProvider('dataProviderCheckForUpdate')]
    public function testCheckForUpdate(?string $oldName, string $newName, int $status): void
    {
        $context = Context::createDefaultContext();

        $productEntity = $this->createProductEntity();
        $posProductCollection = new PosSalesChannelProductCollection();
        if ($oldName !== null) {
            $product = new Product();
            $product->setName($oldName);

            $entity = new PosSalesChannelProductEntity();
            $entity->setSalesChannelId(TestDefaults::SALES_CHANNEL);
            $entity->setProductId($productEntity->getId());
            $versionId = $productEntity->getVersionId();
            if ($versionId !== null) {
                $entity->setProductVersionId($versionId);
            }
            $entity->setUniqueIdentifier(Uuid::randomHex());
            $entity->setChecksum($product->generateChecksum());
            $posProductCollection->add($entity);
        }

        $productContext = new ProductContext(PosSalesChannelFactory::create(), $posProductCollection, new PosSalesChannelMediaCollection(), $context);

        $product = new Product();
        $product->setName($newName);
        static::assertSame($status, $productContext->checkForUpdate($productEntity, $product));
    }

    public function testCheckForDefectiveMedia(): void
    {
        $productContext = $this->createContextForMedia();

        $defectiveMedia = new MediaEntity();
        $defectiveMedia->setId(self::IMAGE_MEDIA_ID_EXISTING);
        static::assertNull($productContext->checkForMediaUrl($defectiveMedia));
        static::assertCount(0, $productContext->getMediaRequests());
    }

    public function testCheckForUploadedMedia(): void
    {
        $productContext = $this->createContextForMedia();

        $existingMedia = new MediaEntity();
        $existingMedia->setId(self::IMAGE_MEDIA_ID_EXISTING);
        $existingMedia->setMimeType('image/jpeg');
        $existingMedia->setFileExtension('jpg');
        $existingMedia->setFileName('filename');
        static::assertSame(self::IMAGE_URL, $productContext->checkForMediaUrl($existingMedia));
        static::assertCount(0, $productContext->getMediaRequests());
    }

    public function testCheckForNewMedia(): void
    {
        $productContext = $this->createContextForMedia();

        $newMedia = new MediaEntity();
        $newMedia->setId(self::IMAGE_MEDIA_ID_NEW);
        $newMedia->setMimeType('image/jpeg');
        $newMedia->setFileExtension('jpg');
        $newMedia->setFileName('filename');
        static::assertNull($productContext->checkForMediaUrl($newMedia));
        static::assertContains(
            [
                'salesChannelId' => TestDefaults::SALES_CHANNEL,
                'mediaId' => self::IMAGE_MEDIA_ID_NEW,
            ],
            $productContext->getMediaRequests()
        );
    }

    public function testCommitStoresChangedProductsAndNewMediaAndDeletesRemovedProducts(): void
    {
        $context = Context::createDefaultContext();

        $posProductRepository = new StaticEntityRepository([
            new PosSalesChannelProductCollection(),
            new PosSalesChannelProductCollection(),
        ], new PosSalesChannelProductDefinition());
        $posMediaRepository = new StaticEntityRepository([], new PosSalesChannelMediaDefinition());
        $productContextFactory = new ProductContextFactory($posProductRepository, $posMediaRepository);

        $productContext = new ProductContext(PosSalesChannelFactory::create(), new PosSalesChannelProductCollection(), new PosSalesChannelMediaCollection(), $context);

        $productEntity = $this->createProductEntity();
        $convertedProductOriginal = new Product();
        $convertedProductOriginal->setName('test');
        $convertedProductChanged = new Product();
        $productContext->changeProduct($productEntity, $convertedProductChanged);

        $newMedia = new MediaEntity();
        $newMedia->setId(self::IMAGE_MEDIA_ID_NEW);
        $newMedia->setMimeType('image/jpeg');
        $newMedia->setFileExtension('jpg');
        $newMedia->setFileName('filename');
        $productContext->checkForMediaUrl($newMedia);

        $productContextFactory->commit($productContext);

        static::assertCount(1, $posMediaRepository->creates);
        static::assertCount(1, $posMediaRepository->creates[0]);
        static::assertCount(1, $posProductRepository->upserts);
        static::assertSame($convertedProductChanged->generateChecksum(), $posProductRepository->upserts[0][0]['checksum']);
        static::assertNotSame($convertedProductOriginal->generateChecksum(), $posProductRepository->upserts[0][0]['checksum']);

        $productContext->removeProduct($productEntity);
        $productContextFactory->commit($productContext);

        static::assertSame([[[
            'salesChannelId' => TestDefaults::SALES_CHANNEL,
            'productId' => $productEntity->getId(),
            'productVersionId' => $productEntity->getVersionId(),
        ]]], $posProductRepository->deletes);
    }

    private function createProductEntity(): SalesChannelProductEntity
    {
        $productEntity = new SalesChannelProductEntity();
        $productEntity->setId(Uuid::randomHex());
        $productEntity->setVersionId(Uuid::randomHex());

        return $productEntity;
    }

    private function createContextForMedia(): ProductContext
    {
        $context = Context::createDefaultContext();
        $posMedia = new PosSalesChannelMediaEntity();
        $posMedia->setUrl(self::IMAGE_URL);
        $posMedia->setLookupKey(self::IMAGE_LOOKUP_KEY);
        $posMedia->setMediaId(self::IMAGE_MEDIA_ID_EXISTING);
        $posMedia->setSalesChannelId(TestDefaults::SALES_CHANNEL);
        $posMedia->setUniqueIdentifier(Uuid::randomHex());
        $posMediaCollection = new PosSalesChannelMediaCollection([$posMedia]);
        $productContext = new ProductContext(PosSalesChannelFactory::create(), new PosSalesChannelProductCollection(), $posMediaCollection, $context);

        return $productContext;
    }
}
