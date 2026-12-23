<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Integration\Migration;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\KernelLifecycleManager;
use Swag\PayPal\Migration\Migration1797690952PendingCartOrder;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(Migration1797690952PendingCartOrder::class)]
class Migration1797690952PendingCartOrderTest extends TestCase
{
    public function testCreatesTableIdempotently(): void
    {
        $connection = KernelLifecycleManager::getConnection();
        $connection->executeStatement('DROP TABLE IF EXISTS `swag_paypal_pending_cart_order`');

        $migration = new Migration1797690952PendingCartOrder();

        $migration->update($connection);
        $migration->update($connection);

        static::assertTrue($connection->createSchemaManager()->tablesExist(['swag_paypal_pending_cart_order']));

        $primaryKey = $connection->fetchAssociative('SHOW INDEX FROM `swag_paypal_pending_cart_order` WHERE `Key_name` = \'PRIMARY\'');
        static::assertIsArray($primaryKey);
        static::assertSame('paypal_order_id', $primaryKey['Column_name']);
    }
}
