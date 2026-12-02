<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Checkout;

use Shopware\Core\Framework\HttpException;
use Shopware\Core\Framework\Log\Package;
use Symfony\Component\HttpFoundation\Response;

#[Package('checkout')]
class CheckoutException extends HttpException
{
    public const PAYPAL_ORDER_ALREADY_USED = 'PAYPAL_ORDER_ALREADY_USED';
    public const PAYPAL_ORDER_WRONG_STATE = 'PAYPAL_ORDER_WRONG_STATE';

    public static function wrongOrderState(string $expected, string $actual): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::PAYPAL_ORDER_WRONG_STATE,
            'PayPal Order is not in a workable state, expected {{ expected }} but got {{ actual }}.',
            ['expected' => $expected, 'actual' => $actual],
        );
    }

    public static function paypalOrderAlreadyUsed(): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::PAYPAL_ORDER_ALREADY_USED,
            'The PayPal Order ID has already been used for another order.',
        );
    }
}
