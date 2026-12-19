<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Integration\Pos\Mock\Client\_fixtures;

use Shopware\Core\Framework\Log\Package;
use Swag\PayPal\Test\Unit\Pos\_fixtures\ConstantsForTesting;

/**
 * @internal
 */
#[Package('checkout')]
class ChangeBulkInventoryFixture
{
    /**
     * @return array<string, mixed>
     */
    public static function get(): array
    {
        return [
            'locationUuid' => ConstantsForTesting::LOCATION_STORE,
            'variants' => [
                [
                    'locationUuid' => ConstantsForTesting::LOCATION_STORE,
                    'locationType' => 'STORE',
                    'productUuid' => ConstantsForTesting::PRODUCT_B_ID_CONVERTED,
                    'variantUuid' => ConstantsForTesting::PRODUCT_B_ID_VARIANT,
                    'balance' => '2',
                ],
                [
                    'locationUuid' => ConstantsForTesting::LOCATION_STORE,
                    'locationType' => 'STORE',
                    'productUuid' => ConstantsForTesting::PRODUCT_D_ID_CONVERTED,
                    'variantUuid' => ConstantsForTesting::PRODUCT_D_ID_VARIANT,
                    'balance' => '2',
                ],
                [
                    'locationUuid' => ConstantsForTesting::LOCATION_STORE,
                    'locationType' => 'STORE',
                    'productUuid' => ConstantsForTesting::PRODUCT_E_ID_CONVERTED,
                    'variantUuid' => ConstantsForTesting::PRODUCT_E_ID_VARIANT,
                    'balance' => '2',
                ],
                [
                    'locationUuid' => ConstantsForTesting::LOCATION_STORE,
                    'locationType' => 'STORE',
                    'productUuid' => ConstantsForTesting::PRODUCT_G_ID_CONVERTED,
                    'variantUuid' => ConstantsForTesting::PRODUCT_G_ID_VARIANT,
                    'balance' => '3',
                ],
            ],
        ];
    }
}
