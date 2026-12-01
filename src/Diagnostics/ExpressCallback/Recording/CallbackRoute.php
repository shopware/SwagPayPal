<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Diagnostics\ExpressCallback\Recording;

use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 */
#[Package('checkout')]
enum CallbackRoute: string
{
    case Storefront = 'storefront';
    case StoreApi = 'store_api';

    /**
     * The last occurrence, a base path may contain the segment too. What follows holds the customer's context token.
     */
    public function baseUrl(string $callbackUrl): ?string
    {
        $segment = match ($this) {
            self::Storefront => '/paypal/express/shipping-callback/',
            self::StoreApi => '/store-api/',
        };

        $position = \strrpos($callbackUrl, $segment);

        return $position === false ? null : \substr($callbackUrl, 0, $position);
    }
}
