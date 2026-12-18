<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Unit\Diagnostics\Log\Retention;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Swag\PayPal\Diagnostics\Log\Retention\LogCleanupTask;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(LogCleanupTask::class)]
class LogCleanupTaskTest extends TestCase
{
    public function testTaskConfiguration(): void
    {
        static::assertSame('swag_paypal.log_cleanup', LogCleanupTask::getTaskName());
        static::assertSame(86400, LogCleanupTask::getDefaultInterval());
        static::assertTrue(LogCleanupTask::shouldRescheduleOnFailure());
    }
}
