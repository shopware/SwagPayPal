<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Unit\Pos\Sync;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Shopware\Core\Content\Media\MediaEntity;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;
use Swag\PayPal\Pos\Api\Image\BulkImageUploadResponse;
use Swag\PayPal\Pos\Api\Service\MediaConverter;
use Swag\PayPal\Pos\DataAbstractionLayer\Entity\PosSalesChannelMediaCollection;
use Swag\PayPal\Pos\DataAbstractionLayer\Entity\PosSalesChannelMediaEntity;
use Swag\PayPal\Pos\Resource\ImageResource;
use Swag\PayPal\Pos\Sync\ImageSyncer;
use Swag\PayPal\Test\Unit\Pos\Helper\PosSalesChannelFactory;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(ImageSyncer::class)]
class ImageSyncerTest extends TestCase
{
    #[DataProvider('dataProviderMediaUrl')]
    public function testUploadedImageIsAssignedToItsMedia(string $path, string $mediaUrl): void
    {
        $media = new MediaEntity();
        $media->setId('media-id');
        $media->setMimeType('image/jpeg');
        $media->setPath($path);
        $media->setUrl($mediaUrl);

        $otherMedia = new MediaEntity();
        $otherMedia->setId('other-media-id');
        $otherMedia->setMimeType('image/jpeg');
        $otherMedia->setPath('media/other.jpg');
        $otherMedia->setUrl('https://shop.example/media/other.jpg?ts=1');

        $response = new BulkImageUploadResponse();
        $response->assign(['invalid' => [], 'uploaded' => [[
            'imageLookupKey' => 'lookup-key',
            'imageUrls' => ['https://image.izettle.com/product/lookup-key.jpeg'],
            'source' => 'https://shop.example/' . \implode('/', \array_map('rawurlencode', \explode('/', $path))),
        ]]]);
        $imageResource = static::createStub(ImageResource::class);
        $imageResource->method('bulkUploadPictures')->willReturn($response);

        /** @var StaticEntityRepository<PosSalesChannelMediaCollection> $posMediaRepository */
        $posMediaRepository = new StaticEntityRepository([]);
        $salesChannel = PosSalesChannelFactory::create();

        (new ImageSyncer($posMediaRepository, new MediaConverter(), $imageResource, new NullLogger()))->sync(
            new PosSalesChannelMediaCollection([$this->createPosMedia($otherMedia), $this->createPosMedia($media)]),
            $salesChannel,
            Context::createDefaultContext(),
        );

        static::assertSame([[[
            'salesChannelId' => $salesChannel->getId(),
            'mediaId' => 'media-id',
            'lookupKey' => 'lookup-key',
            'url' => 'https://image.izettle.com/product/lookup-key.jpeg',
        ]]], $posMediaRepository->upserts);
    }

    public static function dataProviderMediaUrl(): \Generator
    {
        yield 'plain file name' => ['media/ab/image.jpg', 'https://shop.example/media/ab/image.jpg?ts=1'];
        yield 'special characters, media URL as stored' => ['media/ab/an image,1.jpg', 'https://shop.example/media/ab/an image,1.jpg?ts=1'];
        yield 'special characters, media URL encoded' => ['media/ab/an image,1.jpg', 'https://shop.example/media/ab/an%20image%2C1.jpg?ts=1'];
    }

    private function createPosMedia(MediaEntity $media): PosSalesChannelMediaEntity
    {
        $posMedia = new PosSalesChannelMediaEntity();
        $posMedia->setUniqueIdentifier($media->getId());
        $posMedia->setMediaId($media->getId());
        $posMedia->setMedia($media);

        return $posMedia;
    }
}
