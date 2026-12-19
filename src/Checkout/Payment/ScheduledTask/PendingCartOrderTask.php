<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Checkout\Payment\ScheduledTask;

use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\MessageQueue\ScheduledTask\ScheduledTask;

#[Package('checkout')]
class PendingCartOrderTask extends ScheduledTask
{
    private const TIME_INTERVAL = 300;

    public static function getTaskName(): string
    {
        return 'swag_paypal.pending_cart_order';
    }

    public static function getDefaultInterval(): int
    {
        return self::TIME_INTERVAL;
    }

    public static function shouldRescheduleOnFailure(): bool
    {
        return true;
    }
}
