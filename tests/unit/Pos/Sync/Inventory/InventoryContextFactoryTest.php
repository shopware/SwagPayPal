<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Unit\Pos\Sync\Inventory;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Product\SalesChannel\SalesChannelProductEntity;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\System\SalesChannel\SalesChannelEntity;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;
use Shopware\Core\Test\TestDefaults;
use Swag\PayPal\Pos\Api\Inventory\Location;
use Swag\PayPal\Pos\Api\Inventory\Status;
use Swag\PayPal\Pos\Api\Inventory\Status\Variant;
use Swag\PayPal\Pos\Api\Service\Converter\UuidConverter;
use Swag\PayPal\Pos\DataAbstractionLayer\Entity\PosSalesChannelInventoryCollection;
use Swag\PayPal\Pos\DataAbstractionLayer\Entity\PosSalesChannelInventoryDefinition;
use Swag\PayPal\Pos\DataAbstractionLayer\Entity\PosSalesChannelInventoryEntity;
use Swag\PayPal\Pos\Resource\InventoryResource;
use Swag\PayPal\Pos\Sync\Context\InventoryContextFactory;
use Swag\PayPal\Test\Unit\Pos\Helper\PosSalesChannelFactory;
use Swag\PayPal\Test\Unit\Pos\Sync\Inventory\_fixtures\InventoryFixture;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(InventoryContextFactory::class)]
class InventoryContextFactoryTest extends TestCase
{
    private InventoryContextFactory $inventoryContextFactory;

    /**
     * @var StaticEntityRepository<PosSalesChannelInventoryCollection>
     */
    private StaticEntityRepository $inventoryRepository;

    private Stub $inventoryResource;

    private SalesChannelEntity $salesChannel;

    protected function setUp(): void
    {
        $this->salesChannel = PosSalesChannelFactory::create();

        $this->inventoryRepository = new StaticEntityRepository([], new PosSalesChannelInventoryDefinition());

        $this->inventoryResource = static::createStub(InventoryResource::class);
        $this->inventoryResource->method('getLocations')->willReturn($this->getPosLocations());

        $this->inventoryContextFactory = new InventoryContextFactory(
            $this->inventoryResource,
            new UuidConverter(),
            $this->inventoryRepository
        );
    }

    public function testContextProvidesTheConfiguredLocationUuids(): void
    {
        $inventoryContext = $this->inventoryContextFactory->getContext($this->salesChannel);

        static::assertSame(InventoryFixture::LOCATIONS['STORE'], $inventoryContext->getStoreUuid());
        static::assertSame(InventoryFixture::LOCATIONS['BIN'], $inventoryContext->getBinUuid());
        static::assertSame(InventoryFixture::LOCATIONS['SUPPLIER'], $inventoryContext->getSupplierUuid());
        static::assertSame(InventoryFixture::LOCATIONS['SOLD'], $inventoryContext->getSoldUuid());
    }

    public function testPosInventoryVariant(): void
    {
        $uuidConverter = new UuidConverter();
        $status = new Status();
        $product = InventoryFixture::getVariantProduct();
        $variant = new Variant();
        $variant->assign([
            'productUuid' => $uuidConverter->convertUuidToV1((string) $product->getParentId()),
            'variantUuid' => $uuidConverter->convertUuidToV1($product->getId()),
            'balance' => (string) $product->getAvailableStock(),
        ]);
        $status->addVariant($variant);
        $status->assign(['trackedProducts' => [$uuidConverter->convertUuidToV1((string) $product->getParentId())]]);

        $this->inventoryResource->method('getInventory')->willReturn($status);

        $inventoryContext = $this->inventoryContextFactory->getContext($this->salesChannel);

        static::assertSame($product->getAvailableStock(), $inventoryContext->getSingleRemoteInventory($product));
    }

    public function testPosInventorySingle(): void
    {
        $uuidConverter = new UuidConverter();
        $status = new Status();
        $product = InventoryFixture::getSingleProduct();
        $variant = new Variant();
        $variant->assign([
            'productUuid' => $uuidConverter->convertUuidToV1($product->getId()),
            'variantUuid' => $uuidConverter->convertUuidToV1($uuidConverter->incrementUuid($product->getId())),
            'balance' => (string) $product->getAvailableStock(),
        ]);
        $status->addVariant($variant);
        $status->assign(['trackedProducts' => [$uuidConverter->convertUuidToV1($product->getId())]]);

        $this->inventoryResource->method('getInventory')->willReturn($status);

        $inventoryContext = $this->inventoryContextFactory->getContext($this->salesChannel);

        static::assertSame($product->getAvailableStock(), $inventoryContext->getSingleRemoteInventory($product));
    }

    public function testPosInventoryUntracked(): void
    {
        $uuidConverter = new UuidConverter();
        $status = new Status();
        $product = InventoryFixture::getVariantProduct();
        $status->assign(['trackedProducts' => [], 'variants' => [
            [
                'productUuid' => $uuidConverter->convertUuidToV1((string) $product->getParentId()),
                'variantUuid' => $uuidConverter->convertUuidToV1($product->getId()),
                'balance' => (string) $product->getAvailableStock(),
            ],
        ]]);

        $this->inventoryResource->method('getInventory')->willReturn($status);

        $inventoryContext = $this->inventoryContextFactory->getContext($this->salesChannel);

        static::assertNull($inventoryContext->getSingleRemoteInventory($product));
    }

    public function testUpdateLocalLoadsTheStoredStockOfSingleAndVariantProducts(): void
    {
        $singleProduct = InventoryFixture::getSingleProduct();
        $variantProduct = InventoryFixture::getVariantProduct();
        $this->inventoryRepository->addSearch(new PosSalesChannelInventoryCollection([
            $this->createInventory($singleProduct, (int) $singleProduct->getAvailableStock()),
            $this->createInventory($variantProduct, (int) $variantProduct->getAvailableStock() + 2),
        ]));

        $inventoryContext = $this->inventoryContextFactory->getContext($this->salesChannel);
        $this->inventoryContextFactory->updateLocal($inventoryContext);

        static::assertSame($singleProduct->getAvailableStock(), $inventoryContext->getLocalInventory($singleProduct));
        static::assertSame((int) $variantProduct->getAvailableStock() + 2, $inventoryContext->getLocalInventory($variantProduct));
    }

    public function testLocalInventoryEmpty(): void
    {
        $singleProduct = InventoryFixture::getSingleProduct();

        $inventoryContext = $this->inventoryContextFactory->getContext($this->salesChannel);

        static::assertNull($inventoryContext->getLocalInventory($singleProduct));
    }

    public function testLocalInventoryRefresh(): void
    {
        $singleProduct = InventoryFixture::getSingleProduct();
        $inventoryContext = $this->inventoryContextFactory->getContext($this->salesChannel);
        static::assertNull($inventoryContext->getLocalInventory($singleProduct));

        $this->inventoryRepository->addSearch(new PosSalesChannelInventoryCollection([
            $this->createInventory($singleProduct, (int) $singleProduct->getAvailableStock()),
        ]));
        $this->inventoryContextFactory->updateLocal($inventoryContext);
        static::assertSame($singleProduct->getAvailableStock(), $inventoryContext->getLocalInventory($singleProduct));
    }

    private function createInventory(SalesChannelProductEntity $product, int $stock): PosSalesChannelInventoryEntity
    {
        $inventory = new PosSalesChannelInventoryEntity();
        $inventory->setSalesChannelId(TestDefaults::SALES_CHANNEL);
        $inventory->setProductId($product->getId());
        $inventory->setProductVersionId((string) $product->getVersionId());
        $inventory->setStock($stock);
        $inventory->setUniqueIdentifier(TestDefaults::SALES_CHANNEL . '-' . $product->getId());

        return $inventory;
    }

    private function getPosLocations(): array
    {
        $locations = [];
        foreach (InventoryFixture::LOCATIONS as $name => $uuid) {
            $location = new Location();
            $location->assign([
                'name' => $name,
                'type' => $name,
                'uuid' => $uuid,
            ]);
            $locations[] = $location;
        }

        return $locations;
    }
}
