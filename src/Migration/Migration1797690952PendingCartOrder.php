<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Migration;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Migration\MigrationStep;

/**
 * @internal
 */
#[Package('checkout')]
class Migration1797690952PendingCartOrder extends MigrationStep
{
    public function getCreationTimestamp(): int
    {
        return 1797690952;
    }

    public function update(Connection $connection): void
    {
        // no foreign keys, rows live for hours only and are dropped if their context can't be restored
        $connection->executeStatement(<<<'SQL'
            CREATE TABLE IF NOT EXISTS `swag_paypal_pending_cart_order` (
                `paypal_order_id`   VARCHAR(255) NOT NULL,
                `context_token`     VARCHAR(255) NOT NULL,
                `sales_channel_id`  BINARY(16)   NOT NULL,
                `customer_id`       BINARY(16)   NOT NULL,
                `language_id`       BINARY(16)   NOT NULL,
                `currency_id`       BINARY(16)   NOT NULL,
                `domain_id`         BINARY(16)   NULL,
                `payment_method_id` BINARY(16)   NOT NULL,
                `cart_hash`         VARCHAR(255) NOT NULL,
                `address_hash`      VARCHAR(255) NOT NULL,
                `order_data`        JSON         NOT NULL,
                `next_check_at`     DATETIME(3)  NULL,
                `approved_at`       DATETIME(3)  NULL,
                `claimed_at`        DATETIME(3)  NULL,
                `created_at`        DATETIME(3)  NOT NULL,
                `updated_at`        DATETIME(3)  NULL,
                PRIMARY KEY (`paypal_order_id`),
                KEY `idx.swag_paypal_pending_cart_order.next_check_at` (`next_check_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
            SQL);
    }

    public function updateDestructive(Connection $connection): void
    {
    }
}
