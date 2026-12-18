<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Unit\Pos\Sync\Inventory;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Product\ProductCollection;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;
use Swag\PayPal\Pos\Api\Inventory\Status;
use Swag\PayPal\Pos\Api\Service\Converter\UuidConverter;
use Swag\PayPal\Pos\DataAbstractionLayer\Entity\PosSalesChannelInventoryCollection;
use Swag\PayPal\Pos\DataAbstractionLayer\Entity\PosSalesChannelInventoryDefinition;
use Swag\PayPal\Pos\Sync\Context\InventoryContext;
use Swag\PayPal\Pos\Sync\Context\InventoryContextFactory;
use Swag\PayPal\Pos\Sync\Inventory\LocalUpdater;
use Swag\PayPal\Pos\Sync\Inventory\RemoteUpdater;
use Swag\PayPal\Pos\Sync\InventorySyncer;
use Swag\PayPal\Test\Unit\Pos\Helper\PosSalesChannelFactory;
use Swag\PayPal\Test\Unit\Pos\Sync\Inventory\_fixtures\InventoryFixture;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(InventorySyncer::class)]
class InventorySyncerTest extends TestCase
{
    private InventorySyncer $inventorySyncer;

    /**
     * @var StaticEntityRepository<PosSalesChannelInventoryCollection>
     */
    private StaticEntityRepository $inventoryRepository;

    private MockObject $localUpdater;

    private MockObject $remoteUpdater;

    private InventoryContext $inventoryContext;

    protected function setUp(): void
    {
        $salesChannel = PosSalesChannelFactory::create();

        $this->inventoryRepository = new StaticEntityRepository([], new PosSalesChannelInventoryDefinition());
        $this->localUpdater = $this->createMock(LocalUpdater::class);
        $this->remoteUpdater = $this->createMock(RemoteUpdater::class);

        $uuidConverter = new UuidConverter();

        $this->inventoryContext = new InventoryContext(
            $uuidConverter->convertUuidToV1(Uuid::randomHex()),
            $uuidConverter->convertUuidToV1(Uuid::randomHex()),
            $uuidConverter->convertUuidToV1(Uuid::randomHex()),
            $uuidConverter->convertUuidToV1(Uuid::randomHex()),
            new Status(),
        );
        $this->inventoryContext->setSalesChannel($salesChannel);

        $this->inventorySyncer = new InventorySyncer(
            static::createStub(InventoryContextFactory::class),
            $this->localUpdater,
            $this->remoteUpdater,
            $this->inventoryRepository
        );
    }

    public function testInventorySyncLocal(): void
    {
        $product = InventoryFixture::getSingleProduct();
        $this->localUpdater->method('updateLocal')->willReturn(new ProductCollection([$product]));
        $this->remoteUpdater->method('updateRemote')->willReturn(new ProductCollection());

        $this->inventorySyncer->sync(
            new ProductCollection([$product]),
            $this->inventoryContext
        );

        static::assertCount(1, $this->inventoryRepository->upserts);
    }

    public function testInventorySyncRemote(): void
    {
        $product = InventoryFixture::getSingleProduct();
        $this->localUpdater->method('updateLocal')->willReturn(new ProductCollection());
        $this->remoteUpdater->method('updateRemote')->willReturn(new ProductCollection([$product]));

        $this->inventorySyncer->sync(
            new ProductCollection([$product]),
            $this->inventoryContext
        );

        static::assertCount(1, $this->inventoryRepository->upserts);
    }

    public function testInventorySyncBoth(): void
    {
        $product = InventoryFixture::getSingleProduct();
        $this->localUpdater->method('updateLocal')->willReturn(new ProductCollection([$product]));
        $this->remoteUpdater->method('updateRemote')->willReturn(new ProductCollection([$product]));

        $this->inventorySyncer->sync(
            new ProductCollection([$product]),
            $this->inventoryContext
        );

        static::assertCount(2, $this->inventoryRepository->upserts);
    }

    public function testInventorySyncNone(): void
    {
        $product = InventoryFixture::getSingleProduct();
        $this->localUpdater->method('updateLocal')->willReturn(new ProductCollection());
        $this->remoteUpdater->method('updateRemote')->willReturn(new ProductCollection());

        $this->inventorySyncer->sync(
            new ProductCollection([$product]),
            $this->inventoryContext
        );

        static::assertCount(0, $this->inventoryRepository->upserts);
    }
}
