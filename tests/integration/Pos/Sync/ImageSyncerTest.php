<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Integration\Pos\Sync;

use Doctrine\DBAL\Connection;
use Monolog\Logger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\IdSearchResult;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\DatabaseTransactionBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextService;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;
use Shopware\Core\Test\Stub\Framework\IdsCollection;
use Shopware\Core\Test\TestDefaults;
use Swag\PayPal\Pos\Api\Image\BulkImageUpload;
use Swag\PayPal\Pos\Api\PosRequestUri;
use Swag\PayPal\Pos\Api\Service\MediaConverter;
use Swag\PayPal\Pos\Client\PosClient;
use Swag\PayPal\Pos\Client\PosClientFactory;
use Swag\PayPal\Pos\DataAbstractionLayer\Entity\PosSalesChannelEntity;
use Swag\PayPal\Pos\DataAbstractionLayer\Entity\PosSalesChannelMediaCollection;
use Swag\PayPal\Pos\DataAbstractionLayer\Entity\PosSalesChannelRunDefinition;
use Swag\PayPal\Pos\Exception\MediaDomainNotSetException;
use Swag\PayPal\Pos\MessageQueue\Handler\Sync\ImageSyncHandler;
use Swag\PayPal\Pos\MessageQueue\Handler\SyncManagerHandler;
use Swag\PayPal\Pos\MessageQueue\Manager\ImageSyncManager;
use Swag\PayPal\Pos\MessageQueue\MessageDispatcher;
use Swag\PayPal\Pos\MessageQueue\MessageHydrator;
use Swag\PayPal\Pos\Resource\ImageResource;
use Swag\PayPal\Pos\Sync\ImageSyncer;
use Swag\PayPal\SwagPayPal;
use Swag\PayPal\Test\Integration\Pos\Mock\Client\PosClientFactoryMock;
use Swag\PayPal\Test\Integration\Pos\Mock\MessageBusMock;
use Swag\PayPal\Test\Integration\Pos\Mock\RunServiceMock;
use Swag\PayPal\Test\Unit\Pos\Helper\PosSalesChannelFactory;
use Symfony\Component\Clock\NativeClock;

/**
 * @internal
 */
#[Package('checkout')]
class ImageSyncerTest extends TestCase
{
    use DatabaseTransactionBehaviour;
    use KernelTestBehaviour;

    private const DOMAIN_URL = 'https://some.shopware.domain';
    private const INVALID_MIME_TYPE = 'video/mp4';
    private const LOCAL_FILE_NAME = 'file';
    private const LOCAL_FILE_EXTENSION = 'jpg';
    private const MEDIA_URL_VALID = 'valid,Url.jpg';
    private const MEDIA_URL_INVALID = 'test/invalidUrl.jpg';
    private const MEDIA_URL_UNSUPPORTED = 'unsupported.mp4';
    private const MEDIA_URL_EXISTING = 'existingUrl.jpg';
    private const POS_IMAGE_URL = 'https://image.izettle.com/product/BJfd5OBOEemBrw-6zpwgaA-F1EGGBqgEeq0Zcced6LHlQ.jpeg';
    private const POS_IMAGE_URL_EXISTING = 'https://image.izettle.com/product/CJfd5OBOEemBrw-6zpwgaA-F1EGGBqgEeq0Zcced6LHlQ.jpeg';
    private const POS_IMAGE_URL_INVALID = 'https://image.izettle.com/product/AJfd5OBOEemBrw-6zpwgaA-F1EGGBqgEeq0Zcced6LHlQ.jpeg';
    private const POS_IMAGE_LOOKUP_KEY = 'BJfd5OBOEemBrw-6zpwgaA-F1EGGBqgEeq0Zcced6LHlQ';
    private const POS_IMAGE_LOOKUP_KEY_EXISTING = 'CJfd5OBOEemBrw-6zpwgaA-F1EGGBqgEeq0Zcced6LHlQ';
    private const POS_IMAGE_LOOKUP_KEY_INVALID = 'AJfd5OBOEemBrw-6zpwgaA-F1EGGBqgEeq0Zcced6LHlQ';
    private const INVALID_SOURCE_URL = 'https://media3.giphy.com/media/3oeSAF90T9N04MyefS/giphy.gif';

    #[DataProvider('dataProviderImageSync')]
    public function testImageSyncUploadsValidImagesAndSkipsInvalidAndUnsupportedOnes(string $mediaDomain): void
    {
        $context = Context::createDefaultContext();
        $imageResource = $this->createImageResource();
        $logger = $this->createLogger();

        /** @var EntityRepository<PosSalesChannelMediaCollection> $mediaRepository */
        $mediaRepository = $this->getContainer()->get('swag_paypal_pos_sales_channel_media.repository');
        $ids = new IdsCollection();
        $this->createMedia($ids->create('mediaA'), self::MEDIA_URL_VALID);
        $this->createMedia($ids->create('mediaB'), self::MEDIA_URL_INVALID);
        $this->createMedia($ids->create('mediaC'), self::MEDIA_URL_UNSUPPORTED, null, false);
        $this->createMedia($ids->create('mediaD'), self::MEDIA_URL_EXISTING, self::POS_IMAGE_LOOKUP_KEY_EXISTING);

        $imageSyncer = new ImageSyncer(
            $mediaRepository,
            new MediaConverter(),
            $imageResource,
            $logger
        );

        $messageBus = new MessageBusMock();
        $messageDispatcher = new MessageDispatcher($messageBus, static::createStub(Connection::class), new NativeClock());
        $messageHydrator = new MessageHydrator(static::createStub(SalesChannelContextService::class), static::createStub(EntityRepository::class));
        $runService = new RunServiceMock(
            $this->getContainer()->get('swag_paypal_pos_sales_channel_run.repository'),
            $this->getContainer()->get('swag_paypal_pos_sales_channel_run_log.repository'),
            static::createStub(Connection::class),
            new Logger('test'),
            new NativeClock()
        );

        $imageSyncHandler = new ImageSyncHandler(
            $runService,
            $logger,
            $messageDispatcher,
            $messageHydrator,
            $mediaRepository,
            $imageSyncer
        );

        $imageSyncManager = new ImageSyncManager($messageDispatcher, $mediaRepository, $imageSyncer);

        $salesChannel = PosSalesChannelFactory::create();
        $posSalesChannel = $salesChannel->getExtensionOfType(SwagPayPal::SALES_CHANNEL_POS_EXTENSION, PosSalesChannelEntity::class);
        static::assertNotNull($posSalesChannel);
        $posSalesChannel->setMediaDomain($mediaDomain);

        $runId = $runService->startRun(TestDefaults::SALES_CHANNEL, 'image', [SyncManagerHandler::SYNC_IMAGE], $context);

        $messages = $imageSyncManager->createMessages($salesChannel, $context, $runId);
        $messageDispatcher->bulkDispatch($messages, $runId);
        $messageBus->execute([$imageSyncHandler]);

        $criteria = new Criteria();
        $criteria->addFilter(new EqualsFilter('salesChannelId', TestDefaults::SALES_CHANNEL));
        $posMedia = [];
        foreach ($mediaRepository->search($criteria, $context)->getEntities() as $entity) {
            $posMedia[$entity->getMediaId()] = [$entity->getUrl(), $entity->getLookupKey()];
        }

        static::assertEquals([
            $ids->get('mediaA') => [self::POS_IMAGE_URL, self::POS_IMAGE_LOOKUP_KEY],
            $ids->get('mediaB') => [null, null],
            $ids->get('mediaC') => [null, null],
            $ids->get('mediaD') => [self::POS_IMAGE_URL_EXISTING, self::POS_IMAGE_LOOKUP_KEY_EXISTING],
        ], $posMedia);
    }

    public static function dataProviderImageSync(): array
    {
        return [
            [self::DOMAIN_URL],
            [self::DOMAIN_URL . '/'],
        ];
    }

    public function testNoMediaUrl(): void
    {
        $context = Context::createDefaultContext();

        $imageSyncer = new ImageSyncer(
            new StaticEntityRepository([]),
            new MediaConverter(),
            new ImageResource(new PosClientFactoryMock()),
            new NullLogger()
        );

        $messageDispatcher = new MessageDispatcher(new MessageBusMock(), static::createStub(Connection::class), new NativeClock());
        $runService = new RunServiceMock(
            new StaticEntityRepository([], new PosSalesChannelRunDefinition()),
            new StaticEntityRepository([]),
            static::createStub(Connection::class),
            new Logger('test'),
            new NativeClock()
        );

        $imageSyncManager = new ImageSyncManager($messageDispatcher, new StaticEntityRepository([]), $imageSyncer);

        $salesChannel = PosSalesChannelFactory::create();
        $posSalesChannel = $salesChannel->getExtensionOfType(SwagPayPal::SALES_CHANNEL_POS_EXTENSION, PosSalesChannelEntity::class);
        static::assertNotNull($posSalesChannel);
        $posSalesChannel->setMediaDomain(null);

        $runId = $runService->startRun(TestDefaults::SALES_CHANNEL, 'image', [SyncManagerHandler::SYNC_IMAGE], $context);

        $this->expectException(MediaDomainNotSetException::class);
        $imageSyncManager->createMessages($salesChannel, $context, $runId);
    }

    public function testCleanUpDeletesTheMediaOfTheSalesChannel(): void
    {
        $mediaRepo = $this->createMock(EntityRepository::class);
        $imageSyncer = new ImageSyncer(
            $mediaRepo,
            static::createStub(MediaConverter::class),
            static::createStub(ImageResource::class),
            new NullLogger()
        );
        $context = Context::createDefaultContext();
        $salesChannelId = Uuid::randomHex();
        $mediaId = Uuid::randomHex();

        $mediaRepo->method('searchIds')->willReturn(
            new IdSearchResult(
                1,
                [
                    "{$salesChannelId}-{$mediaId}" => [
                        'primaryKey' => ['salesChannelId' => $salesChannelId, 'mediaId' => $mediaId],
                        'data' => [],
                    ],
                ],
                new Criteria(),
                $context
            ),
        );
        $mediaRepo->expects($this->once())->method('delete')->with(
            [
                ['salesChannelId' => $salesChannelId, 'mediaId' => $mediaId],
            ],
            $context
        );

        $imageSyncer->cleanUp($salesChannelId, $context);
    }

    private function createMedia(string $id, string $path, ?string $lookupKey = null, bool $validMime = true): void
    {
        $context = Context::createDefaultContext();
        $context->scope(Context::SYSTEM_SCOPE, function (Context $context) use ($id, $path, $validMime): void {
            $this->getContainer()->get('media.repository')->create([[
                'id' => $id,
                'path' => $path,
                'fileName' => self::LOCAL_FILE_NAME,
                'fileExtension' => self::LOCAL_FILE_EXTENSION,
                'mimeType' => $validMime ? 'image/jpeg' : self::INVALID_MIME_TYPE,
            ]], $context);
        });

        $this->getContainer()->get('swag_paypal_pos_sales_channel_media.repository')->create([[
            'salesChannelId' => TestDefaults::SALES_CHANNEL,
            'mediaId' => $id,
            'lookupKey' => $lookupKey,
        ]], $context);
    }

    private function createLogger(): LoggerInterface
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('info')->with(
            'Uploaded {count} images to PayPal POS',
            ['count' => 2]
        );
        $matcher = $this->exactly(3);
        $logger->expects($matcher)->method('warning')->willReturnCallback(static function (string $message, array $context) use ($matcher): void {
            switch ($matcher->numberOfInvocations()) {
                case 1:
                    static::assertSame('PayPal POS doesn\'t support media type {mimeType}, skipped image {fileName}', $message);
                    static::assertSame(self::INVALID_MIME_TYPE, $context['mimeType']);
                    static::assertSame(self::LOCAL_FILE_NAME . '.' . self::LOCAL_FILE_EXTENSION, $context['fileName']);

                    break;
                case 2:
                    static::assertSame('Could not match uploaded image to local media: {posUrl}', $message);
                    static::assertSame(self::POS_IMAGE_URL_INVALID, $context['posUrl']);

                    break;
                case 3:
                    static::assertSame('PayPal POS didn\'t accept image {imageUrl}', $message);
                    static::assertSame(self::DOMAIN_URL . self::MEDIA_URL_INVALID, $context['imageUrl']);

                    break;
                default:
                    static::fail('Unexpected call to logger');
            }
        });

        return $logger;
    }

    private function createImageResource(): ImageResource
    {
        $client = $this->createMock(PosClient::class);
        $expectedUpload = (new BulkImageUpload())->assign(['imageUploads' => [
            [
                'imageFormat' => 'JPEG',
                'imageUrl' => self::DOMAIN_URL . '/' . rawurlencode(self::MEDIA_URL_VALID),
            ],
            [
                'imageFormat' => 'JPEG',
                'imageUrl' => self::DOMAIN_URL . '/' . self::MEDIA_URL_INVALID,
            ],
            [
                'imageFormat' => 'JPEG',
                'imageUrl' => self::DOMAIN_URL . '/' . self::MEDIA_URL_EXISTING,
                'imageLookupKey' => self::POS_IMAGE_LOOKUP_KEY_EXISTING,
            ],
        ]]);
        $client->expects($this->once())->method('sendPostRequest')->with(
            PosRequestUri::IMAGE_RESOURCE_BULK,
            static::callback(static function (BulkImageUpload $upload) use ($expectedUpload): bool {
                static::assertEqualsCanonicalizing(\array_values($expectedUpload->getImageUploads()), \array_values($upload->getImageUploads()));

                return true;
            })
        )->willReturn([
            'invalid' => [self::DOMAIN_URL . self::MEDIA_URL_INVALID],
            'uploaded' => [
                [
                    'imageLookupKey' => self::POS_IMAGE_LOOKUP_KEY,
                    'imageUrls' => [self::POS_IMAGE_URL],
                    'source' => self::DOMAIN_URL . '/' . self::MEDIA_URL_VALID,
                ],
                [
                    'imageLookupKey' => self::POS_IMAGE_LOOKUP_KEY_INVALID,
                    'imageUrls' => [self::POS_IMAGE_URL_INVALID],
                    'source' => self::INVALID_SOURCE_URL,
                ],
                [
                    'imageLookupKey' => self::POS_IMAGE_LOOKUP_KEY_EXISTING,
                    'imageUrls' => [self::POS_IMAGE_URL_EXISTING],
                    'source' => self::DOMAIN_URL . '/' . self::MEDIA_URL_EXISTING,
                ],
            ],
        ]);

        $clientFactory = static::createStub(PosClientFactory::class);
        $clientFactory->method('getPosClient')->willReturn($client);

        return new ImageResource($clientFactory);
    }
}
