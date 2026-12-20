<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Unit\Pos\Sync\Inventory;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProviderExternal;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Shopware\Core\Content\Product\ProductCollection;
use Shopware\Core\Content\Product\ProductDefinition;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;
use Swag\PayPal\Pos\Sync\Inventory\Calculator\LocalCalculator;
use Swag\PayPal\Pos\Sync\Inventory\LocalUpdater;
use Swag\PayPal\Test\Unit\Pos\Sync\Inventory\_fixtures\InventoryFixture;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(LocalUpdater::class)]
class LocalUpdaterTest extends TestCase
{
    /**
     * @var StaticEntityRepository<ProductCollection>
     */
    private StaticEntityRepository $productRepository;

    private MockObject $logger;

    private LocalUpdater $localUpdater;

    protected function setUp(): void
    {
        $this->productRepository = new StaticEntityRepository([], new ProductDefinition());

        $this->logger = $this->createMock(LoggerInterface::class);

        $this->localUpdater = new LocalUpdater(
            $this->productRepository,
            new LocalCalculator(),
            $this->logger
        );
    }

    #[DataProviderExternal(InventoryFixture::class, 'dataProviderInventoryUpdate')]
    public function testUpdateLocalInventory(int $localInventory, int $posInventory, int $change): void
    {
        $product = InventoryFixture::getVariantProduct();

        $inventoryContext = InventoryFixture::createInventoryContext($product, $localInventory, $posInventory);

        $this->logger->expects($change === 0 ? $this->never() : $this->once())
            ->method('info');

        $this->localUpdater->updateLocal(new ProductCollection([$product]), $inventoryContext);

        static::assertSame($change === 0 ? [] : [[[
            'id' => $product->getId(),
            'versionId' => $product->getVersionId(),
            'stock' => $product->getStock() + $change,
        ]]], $this->productRepository->updates);
    }

    public function testUpdateLocalInventoryWithParentProduct(): void
    {
        $product = InventoryFixture::getParentProduct();

        $inventoryContext = InventoryFixture::createInventoryContext($product, 1, 2);

        $this->localUpdater->updateLocal(new ProductCollection([$product]), $inventoryContext);

        static::assertSame([], $this->productRepository->updates);
    }
}
