<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Diagnostics\ExpressCallback;

use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\System\SalesChannel\SalesChannelEntity;
use Swag\PayPal\Diagnostics\ExpressCallback\Recording\CallbackRoute;
use Swag\PayPal\Diagnostics\ExpressCallback\Recording\ExpressCallbackStorage;
use Symfony\Component\Routing\RouterInterface;

/**
 * @internal
 */
#[Package('checkout')]
class CallbackUrlBuilder
{
    private const STOREFRONT_ROUTE = 'frontend.paypal.express.shipping_callback';

    private const STORE_API_ROUTE = 'store-api.paypal.express.shipping_callback';

    public function __construct(
        private readonly RouterInterface $router,
        private readonly ExpressCallbackStorage $callbackStorage,
        private readonly TrustedHosts $trustedHosts,
    ) {
    }

    /**
     * @return list<string>
     */
    public function getCallbackUrls(SalesChannelEntity $salesChannel, string $token, Context $context): array
    {
        $salesChannelId = $salesChannel->getId();
        $urls = [];

        // The recorded URL is the one sent to PayPal, which the domains don't tell when e.g. a proxy changes the scheme
        $storefrontPath = $this->getPath(self::STOREFRONT_ROUTE, $salesChannelId, $token);
        if ($storefrontPath !== null) {
            if ($salesChannel->getTypeId() === Defaults::SALES_CHANNEL_TYPE_STOREFRONT) {
                foreach ($salesChannel->getDomains() ?? [] as $domain) {
                    $urls[] = \rtrim($domain->getUrl(), '/') . $storefrontPath;
                }
            }

            $urls = [...$urls, ...$this->getRecordedUrls($salesChannelId, CallbackRoute::Storefront, $storefrontPath, $context)];
        }

        // Headless clients may use the Store API of a storefront Sales Channel, PayPal then gets that callback
        $storeApiPath = $this->getPath(self::STORE_API_ROUTE, $salesChannelId, $token);
        if ($storeApiPath !== null) {
            $urls = [...$urls, ...$this->getRecordedUrls($salesChannelId, CallbackRoute::StoreApi, $storeApiPath, $context)];
        }

        return \array_values(\array_unique($urls));
    }

    /**
     * @return list<string>
     */
    private function getRecordedUrls(string $salesChannelId, CallbackRoute $route, string $path, Context $context): array
    {
        $baseUrl = $this->callbackStorage->getUrl($salesChannelId, $route);

        return $baseUrl !== null && $this->trustedHosts->contains($baseUrl, $context) ? [$baseUrl . $path] : [];
    }

    /**
     * From the route, as generating the URL would add the Administration's base path.
     */
    private function getPath(string $route, string $salesChannelId, string $token): ?string
    {
        $path = $this->router->getRouteCollection()->get($route)?->getPath();
        if ($path === null) {
            return null;
        }

        return \strtr($path, ['{salesChannelId}' => $salesChannelId, '{token}' => $token]);
    }
}
