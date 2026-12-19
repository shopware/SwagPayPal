<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Unit\Pos\Sync\Inventory\_fixtures;

use Shopware\Core\Content\Product\SalesChannel\SalesChannelProductEntity;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Test\TestDefaults;
use Swag\PayPal\Pos\Api\Inventory\Status;
use Swag\PayPal\Pos\Api\Inventory\Status\Variant;
use Swag\PayPal\Pos\Api\Service\Converter\UuidConverter;
use Swag\PayPal\Pos\DataAbstractionLayer\Entity\PosSalesChannelInventoryCollection;
use Swag\PayPal\Pos\DataAbstractionLayer\Entity\PosSalesChannelInventoryEntity;
use Swag\PayPal\Pos\Sync\Context\InventoryContext;
use Swag\PayPal\Test\Unit\Pos\Helper\PosSalesChannelFactory;

/**
 * @internal
 */
#[Package('checkout')]
final class InventoryFixture
{
    public const LOCATIONS = [
        'STORE' => 'storeUuid',
        'BIN' => 'binUuid',
        'SUPPLIER' => 'supplierUuid',
        'SOLD' => 'soldUuid',
    ];

    /**
     * @return list<array{int, int, int}>
     */
    public static function dataProviderInventoryUpdate(): array
    {
        return [
            [1, 2, 1],  // more
            [3, 1, -2], // less
            [2, 2, 0],  // equal
            [1, -3, -4], // negative
        ];
    }

    public static function getVariantProduct(): SalesChannelProductEntity
    {
        $product = new SalesChannelProductEntity();
        $product->setId('4191c1b4c6af4f5782a7604aa9ae3222');
        $product->setVersionId('7c1da595-2b4c-4c25-afa7-8dcf5d3adca0');
        $product->setParentId('3f5fa7e700714b2082e6c63ab14206da');
        $product->setStock(1);
        $product->setAvailableStock(1);

        return $product;
    }

    public static function getSingleProduct(): SalesChannelProductEntity
    {
        $product = new SalesChannelProductEntity();
        $product->setId('1846c887e4174fde9009d9d7d6eae238');
        $product->setVersionId('7c1da595-2b4c-4c25-afa7-8dcf5d3adca0');
        $product->setStock(3);
        $product->setAvailableStock(2);

        return $product;
    }

    public static function getParentProduct(): SalesChannelProductEntity
    {
        $product = new SalesChannelProductEntity();
        $product->setId('4191c1b4c6af4f5782a7604aa9ae3222');
        $product->setVersionId('7c1da595-2b4c-4c25-afa7-8dcf5d3adca0');
        $product->setChildCount(2);
        $product->setStock(1);
        $product->setAvailableStock(1);

        return $product;
    }

    public static function createInventoryContext(SalesChannelProductEntity $product, int $localStock, int $posStock): InventoryContext
    {
        $localInventory = new PosSalesChannelInventoryEntity();
        $localInventory->setSalesChannelId(TestDefaults::SALES_CHANNEL);
        $localInventory->setProductId($product->getId());
        $localInventory->setProductVersionId((string) $product->getVersionId());
        $localInventory->setUniqueIdentifier(Uuid::randomHex());
        $localInventory->setStock($localStock);

        $status = new Status();
        $uuidConverter = new UuidConverter();

        $status->addVariant();
        $status->assign(['trackedProducts' => [
            $uuidConverter->convertUuidToV1($product->getParentId() ?? $product->getId()),
        ]]);
        $variant = new Variant();
        $variant->assign([
            'productUuid' => $product->getParentId() ? $uuidConverter->convertUuidToV1($product->getParentId()) : '',
            'variantUuid' => $uuidConverter->convertUuidToV1($product->getId()),
            'balance' => (string) $posStock,
        ]);
        $status->addVariant($variant);

        $context = new InventoryContext(
            self::LOCATIONS['STORE'],
            self::LOCATIONS['SUPPLIER'],
            self::LOCATIONS['BIN'],
            self::LOCATIONS['SOLD'],
            $status,
        );
        $context->setSalesChannel(PosSalesChannelFactory::create());
        $context->addLocalInventory(new PosSalesChannelInventoryCollection([$localInventory]));

        return $context;
    }
}
