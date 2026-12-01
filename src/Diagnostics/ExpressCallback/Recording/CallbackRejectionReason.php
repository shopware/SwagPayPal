<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Diagnostics\ExpressCallback\Recording;

use Shopware\Core\Framework\Log\Package;
use Swag\PayPal\Checkout\ExpressCheckout\ExpressShippingCallbackException;

/**
 * @internal
 */
#[Package('checkout')]
enum CallbackRejectionReason: string
{
    case CountryError = 'country_error';
    case AddressError = 'address_error';
    case MethodUnavailable = 'method_unavailable';

    public static function of(ExpressShippingCallbackException $exception): ?self
    {
        return self::tryFrom(\strtolower($exception->getIssue()));
    }
}
