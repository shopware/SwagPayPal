<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Pos\Sync\Product\Util;

use Shopware\Core\Content\Product\SalesChannel\SalesChannelProductEntity;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsAnyFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\NotFilter;
use Shopware\Core\Framework\Log\Package;
use Swag\PayPal\Pos\DataAbstractionLayer\Entity\PosSalesChannelInventoryCollection;
use Swag\PayPal\Pos\Sync\Context\ProductContext;

#[Package('checkout')]
class VariantInventoryCleaner
{
    /**
     * @internal
     *
     * @param EntityRepository<PosSalesChannelInventoryCollection> $inventoryRepository
     */
    public function __construct(
        private readonly EntityRepository $inventoryRepository,
    ) {
    }

    public function removeVariantsLeftOut(ProductGrouping $productGrouping, ProductContext $productContext): void
    {
        /** @var Criteria<array<string, string>> $criteria */
        $criteria = new Criteria();
        $criteria->addFilter(
            new EqualsFilter('salesChannelId', $productContext->getSalesChannel()->getId()),
            new EqualsFilter('product.parentId', $productGrouping->getIdentifyingId()),
        );

        $sentVariantIds = \array_map(static fn (SalesChannelProductEntity $variant) => $variant->getId(), $productGrouping->getVariantEntities());
        if ($sentVariantIds !== []) {
            $criteria->addFilter(new NotFilter(NotFilter::CONNECTION_OR, [new EqualsAnyFilter('productId', $sentVariantIds)]));
        }

        $ids = $this->inventoryRepository->searchIds($criteria, $productContext->getContext())->getIds();
        if ($ids !== []) {
            $this->inventoryRepository->delete(\array_values($ids), $productContext->getContext());
        }
    }
}
