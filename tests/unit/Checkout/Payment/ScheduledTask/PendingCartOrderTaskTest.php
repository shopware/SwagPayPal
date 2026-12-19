<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Unit\Checkout\Payment\ScheduledTask;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Swag\PayPal\Checkout\Payment\ScheduledTask\PendingCartOrderTask;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(PendingCartOrderTask::class)]
class PendingCartOrderTaskTest extends TestCase
{
    public function testTaskConfiguration(): void
    {
        static::assertSame('swag_paypal.pending_cart_order', PendingCartOrderTask::getTaskName());
        static::assertSame(300, PendingCartOrderTask::getDefaultInterval());
        static::assertTrue(PendingCartOrderTask::shouldRescheduleOnFailure());
    }
}
