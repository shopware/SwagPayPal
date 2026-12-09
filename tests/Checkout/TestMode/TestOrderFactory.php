<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Checkout\TestMode;

use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Framework\Log\Package;

/**
 * Builds orders with or without the test flag, on core versions with and without test orders
 *
 * @internal
 */
#[Package('checkout')]
final class TestOrderFactory
{
    public static function createOrder(bool $isTest = true): OrderEntity
    {
        if (\property_exists(OrderEntity::class, 'isTest')) {
            return (new OrderEntity())->assign(['isTest' => $isTest]);
        }

        if (!$isTest) {
            return new OrderEntity();
        }

        // before core has test orders, only a stub carries the flag
        return new class extends OrderEntity {
            protected bool $isTest = true;
        };
    }
}
