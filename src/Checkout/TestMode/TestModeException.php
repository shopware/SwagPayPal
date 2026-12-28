<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Checkout\TestMode;

use Shopware\Core\Framework\HttpException;
use Shopware\Core\Framework\Log\Package;
use Symfony\Component\HttpFoundation\Response;

#[Package('checkout')]
class TestModeException extends HttpException
{
    public const LIVE_ENVIRONMENT_REFUSED = 'SWAG_PAYPAL__TEST_MODE_LIVE_ENVIRONMENT_REFUSED';

    public static function liveEnvironmentRefused(?string $salesChannelId): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::LIVE_ENVIRONMENT_REFUSED,
            'A test order or test session must not use the live PayPal environment of sales channel "{{ salesChannelId }}".',
            ['salesChannelId' => $salesChannelId ?? 'null'],
        );
    }
}
