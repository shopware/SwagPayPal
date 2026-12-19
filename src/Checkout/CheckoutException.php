<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Checkout;

use Shopware\Core\Checkout\Cart\CartException;
use Shopware\Core\Checkout\Payment\Cart\PaymentHandler\AbstractPaymentHandler;
use Shopware\Core\Framework\HttpException;
use Shopware\Core\Framework\Log\Package;
use Symfony\Component\HttpFoundation\Response;

#[Package('checkout')]
class CheckoutException extends HttpException
{
    public const PREPARED_ORDER_REQUIRED = 'PREPARED_ORDER_REQUIRED';
    public const PAYPAL_ORDER_ALREADY_USED = 'PAYPAL_ORDER_ALREADY_USED';
    public const PAYPAL_ORDER_WRONG_STATE = 'PAYPAL_ORDER_WRONG_STATE';
    public const PAYPAL_ORDER_IN_PROGRESS = 'SWAG_PAYPAL__ORDER_IN_PROGRESS';

    /**
     * @param class-string<AbstractPaymentHandler> $paymentHandler
     */
    public static function preparedOrderRequired(string $paymentHandler): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::PREPARED_ORDER_REQUIRED,
            'PayPal Order ID does not exist in the request. The payment method {{ paymentHandler }} requires a prepared PayPal order.',
            ['paymentHandler' => $paymentHandler],
        );
    }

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

    /**
     * A cart exception, as the storefront only shows those as a message on the confirm page
     */
    public static function paypalOrderInProgress(): CartException
    {
        return new CartException(
            Response::HTTP_CONFLICT,
            self::PAYPAL_ORDER_IN_PROGRESS,
            'The PayPal order is already being processed, so no other order is placed for it.',
        );
    }
}
