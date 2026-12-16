<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Pos\Sync\Product;

use Psr\Log\LoggerInterface;
use Shopware\Core\Framework\Log\Package;
use Swag\PayPal\Pos\Api\Error\PosApiError;
use Swag\PayPal\Pos\Api\Exception\PosApiException;
use Swag\PayPal\Pos\Resource\ProductResource;
use Swag\PayPal\Pos\Sync\Context\ProductContext;
use Swag\PayPal\Pos\Sync\Product\Util\ProductGroupingCollection;
use Swag\PayPal\Pos\Sync\Product\Util\VariantInventoryCleaner;
use Swag\PayPal\Util\Log\Log;

#[Package('checkout')]
class NewUpdater
{
    private ProductResource $productResource;

    private LoggerInterface $logger;

    private VariantInventoryCleaner $inventoryCleaner;

    /**
     * @internal
     */
    public function __construct(
        ProductResource $productResource,
        LoggerInterface $logger,
        VariantInventoryCleaner $inventoryCleaner,
    ) {
        $this->productResource = $productResource;
        $this->logger = $logger;
        $this->inventoryCleaner = $inventoryCleaner;
    }

    public function update(ProductGroupingCollection $productGroupings, ProductContext $productContext): void
    {
        foreach ($productGroupings as $productGrouping) {
            $product = $productGrouping->getProduct();
            $shopwareProduct = $productGrouping->getIdentifyingEntity();

            $updateStatus = $productContext->checkForUpdate($shopwareProduct, $product);

            if ($updateStatus === ProductContext::PRODUCT_NEW) {
                try {
                    $this->productResource->createProduct($productContext->getPosSalesChannel(), $product);
                    $productContext->changeProduct($shopwareProduct, $product);
                    $this->inventoryCleaner->removeVariantsLeftOut($productGrouping, $productContext);
                    $this->logger->info('Product created', ['product' => $shopwareProduct]);
                } catch (PosApiException $e) {
                    if ($e->getApiError()->getErrorType() === PosApiError::ERROR_TYPE_ITEM_ALREADY_EXISTS) {
                        $productContext->changeProduct($shopwareProduct);
                        $this->logger->notice('The product wasn\'t marked as synced but exists at PayPal POS, overwriting it', ['product' => $shopwareProduct]);
                    } else {
                        $this->logger->error('Could not create the product at PayPal POS', ['product' => $shopwareProduct, Log::EXCEPTION => $e]);
                    }
                }
            }
        }
    }
}
