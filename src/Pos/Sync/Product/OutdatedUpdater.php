<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Pos\Sync\Product;

use Psr\Log\LoggerInterface;
use Shopware\Core\Content\Product\SalesChannel\SalesChannelProductEntity;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsAnyFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\NotFilter;
use Shopware\Core\Framework\Log\Package;
use Swag\PayPal\Pos\Api\Error\PosApiError;
use Swag\PayPal\Pos\Api\Exception\PosApiException;
use Swag\PayPal\Pos\DataAbstractionLayer\Entity\PosSalesChannelInventoryCollection;
use Swag\PayPal\Pos\Resource\ProductResource;
use Swag\PayPal\Pos\Sync\Context\ProductContext;
use Swag\PayPal\Pos\Sync\Product\Util\ProductGrouping;
use Swag\PayPal\Pos\Sync\Product\Util\ProductGroupingCollection;
use Swag\PayPal\Util\Log\Log;

#[Package('checkout')]
class OutdatedUpdater
{
    private ProductResource $productResource;

    private LoggerInterface $logger;

    /**
     * @var EntityRepository<PosSalesChannelInventoryCollection>
     */
    private EntityRepository $inventoryRepository;

    /**
     * @internal
     *
     * @param EntityRepository<PosSalesChannelInventoryCollection> $inventoryRepository
     */
    public function __construct(
        ProductResource $productResource,
        LoggerInterface $logger,
        EntityRepository $inventoryRepository,
    ) {
        $this->productResource = $productResource;
        $this->logger = $logger;
        $this->inventoryRepository = $inventoryRepository;
    }

    public function update(ProductGroupingCollection $productGroupings, ProductContext $productContext): void
    {
        foreach ($productGroupings as $productGrouping) {
            $product = $productGrouping->getProduct();
            $shopwareProduct = $productGrouping->getIdentifyingEntity();

            $updateStatus = $productContext->checkForUpdate($shopwareProduct, $product);

            if ($updateStatus === ProductContext::PRODUCT_OUTDATED) {
                try {
                    $this->productResource->updateProduct($productContext->getPosSalesChannel(), $product);
                    $productContext->changeProduct($shopwareProduct, $product);
                    $this->removeInventoryOfVariantsLeftOut($productGrouping, $productContext);
                    $this->logger->info('Product updated', ['product' => $shopwareProduct]);
                } catch (PosApiException $e) {
                    if ($e->getApiError()->getErrorType() === PosApiError::ERROR_TYPE_ENTITY_NOT_FOUND) {
                        $productContext->removeProduct($shopwareProduct);
                        $this->logger->notice('The product was marked as synced but is missing at PayPal POS, the next sync recreates it', ['product' => $shopwareProduct]);
                    } else {
                        $this->logger->error('Could not update the product at PayPal POS', ['product' => $shopwareProduct, Log::EXCEPTION => $e]);
                    }
                }
            }
        }
    }

    private function removeInventoryOfVariantsLeftOut(ProductGrouping $productGrouping, ProductContext $productContext): void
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
