<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Integration\Pos\Sync\Product\Util;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Product\ProductCollection;
use Shopware\Core\Content\Product\SalesChannel\SalesChannelProductEntity;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\IntegrationTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Swag\PayPal\Pos\DataAbstractionLayer\Entity\PosSalesChannelInventoryCollection;
use Swag\PayPal\Pos\DataAbstractionLayer\Entity\PosSalesChannelInventoryEntity;
use Swag\PayPal\Pos\Sync\Product\Util\ProductGroupingCollection;
use Swag\PayPal\Pos\Sync\Product\Util\VariantInventoryCleaner;
use Swag\PayPal\Test\Integration\Pos\Helper\SalesChannelTrait;
use Swag\PayPal\Test\Integration\Pos\Mock\ProductContextMock;

/**
 * @internal
 */
#[Package('checkout')]
class VariantInventoryCleanerTest extends TestCase
{
    use IntegrationTestBehaviour;
    use SalesChannelTrait;

    public static function dataProviderSentVariants(): \Generator
    {
        yield 'one variant left out' => [['sent'], ['parent', 'sent']];
        yield 'all variants left out' => [[], ['parent']];
    }

    /**
     * @param list<string> $sentVariants
     * @param list<string> $expectedRemaining
     */
    #[DataProvider('dataProviderSentVariants')]
    public function testRemovesInventoryOfVariantsLeftOut(array $sentVariants, array $expectedRemaining): void
    {
        $context = Context::createDefaultContext();
        $ids = ['parent' => Uuid::randomHex(), 'sent' => Uuid::randomHex(), 'left-out' => Uuid::randomHex()];
        static::getContainer()->get('product.repository')->create([[
            'id' => $ids['parent'],
            'productNumber' => Uuid::randomHex(),
            'stock' => 10,
            'name' => 'Parent',
            'tax' => ['name' => 'test', 'taxRate' => 19],
            'price' => [['currencyId' => Defaults::CURRENCY, 'gross' => 10, 'net' => 10, 'linked' => false]],
            'children' => [
                ['id' => $ids['sent'], 'productNumber' => Uuid::randomHex(), 'stock' => 10],
                ['id' => $ids['left-out'], 'productNumber' => Uuid::randomHex(), 'stock' => 10],
            ],
        ]], $context);

        $salesChannel = $this->getSalesChannel($context);
        /** @var EntityRepository<PosSalesChannelInventoryCollection> $inventoryRepository */
        $inventoryRepository = static::getContainer()->get('swag_paypal_pos_sales_channel_inventory.repository');
        $inventoryRepository->create(\array_map(static fn (string $productId) => [
            'salesChannelId' => $salesChannel->getId(),
            'productId' => $productId,
            'productVersionId' => Defaults::LIVE_VERSION,
            'stock' => 10,
        ], \array_values($ids)), $context);

        $parent = new SalesChannelProductEntity();
        $parent->setId($ids['parent']);
        $products = new ProductCollection([$parent]);
        foreach ($sentVariants as $key) {
            $variant = new SalesChannelProductEntity();
            $variant->setId($ids[$key]);
            $variant->setParentId($ids['parent']);
            $products->add($variant);
        }
        $groupings = new ProductGroupingCollection();
        $groupings->addProducts($products);
        $grouping = $groupings->first();
        static::assertNotNull($grouping);

        (new VariantInventoryCleaner($inventoryRepository))->removeVariantsLeftOut($grouping, new ProductContextMock($salesChannel, $context));

        $criteria = new Criteria();
        $criteria->addFilter(new EqualsFilter('salesChannelId', $salesChannel->getId()));
        $remaining = $inventoryRepository->search($criteria, $context)->getEntities()->map(
            static fn (PosSalesChannelInventoryEntity $inventory) => $inventory->getProductId()
        );
        static::assertEqualsCanonicalizing(
            \array_values(\array_intersect_key($ids, \array_flip($expectedRemaining))),
            \array_values($remaining)
        );
    }
}
