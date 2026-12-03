<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Checkout\ExpressCheckout\Service;

use Shopware\Core\Framework\Log\Package;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Routing\RouterInterface;

/**
 * @internal
 */
#[Package('checkout')]
class ShippingCallbackUrlGenerator
{
    public const STOREFRONT_ROUTE = 'frontend.paypal.express.shipping_callback';

    public const STORE_API_ROUTE = 'store-api.paypal.express.shipping_callback';

    public function __construct(private readonly RouterInterface $router)
    {
    }

    public function generate(string $salesChannelId, string $token, bool $storefront): string
    {
        return $this->router->generate(
            $storefront ? self::STOREFRONT_ROUTE : self::STORE_API_ROUTE,
            ['salesChannelId' => $salesChannelId, 'token' => $token],
            UrlGeneratorInterface::ABSOLUTE_URL,
        );
    }

    /**
     * From the route, as generating the URL would add the Administration's base path.
     * Is null without the Storefront bundle, which defines the Storefront route.
     */
    public function getPath(string $salesChannelId, string $token, bool $storefront): ?string
    {
        $path = $this->router->getRouteCollection()->get($storefront ? self::STOREFRONT_ROUTE : self::STORE_API_ROUTE)?->getPath();
        if ($path === null) {
            return null;
        }

        return \strtr($path, ['{salesChannelId}' => $salesChannelId, '{token}' => $token]);
    }
}
