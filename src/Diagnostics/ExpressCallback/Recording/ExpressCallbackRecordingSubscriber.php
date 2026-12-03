<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Diagnostics\ExpressCallback\Recording;

use Shopware\Core\Framework\Log\Package;
use Shopware\Core\PlatformRequest;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Swag\PayPal\Checkout\ExpressCheckout\Service\ShippingCallbackUrlGenerator;
use Swag\PayPal\Diagnostics\Reachability\ReachabilityProbe;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * @internal
 */
#[Package('checkout')]
class ExpressCallbackRecordingSubscriber implements EventSubscriberInterface
{
    private const CREATE_ORDER_ROUTE = 'store-api.paypal.express.create_order';

    private const CALLBACK_ROUTES = [
        ShippingCallbackUrlGenerator::STOREFRONT_ROUTE,
        ShippingCallbackUrlGenerator::STORE_API_ROUTE,
    ];

    public function __construct(private readonly ExpressCallbackStorage $callbackStorage)
    {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::RESPONSE => 'record',
        ];
    }

    public function record(ResponseEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $request = $event->getRequest();
        $route = $request->attributes->get('_route');
        $salesChannelContext = $request->attributes->get(PlatformRequest::ATTRIBUTE_SALES_CHANNEL_CONTEXT_OBJECT);
        if (!$salesChannelContext instanceof SalesChannelContext) {
            return;
        }

        $salesChannelId = $salesChannelContext->getSalesChannelId();
        $response = $event->getResponse();

        if ($route === self::CREATE_ORDER_ROUTE && $response->isSuccessful()) {
            $this->callbackStorage->recordStoreApiUrl($salesChannelId, $request->getSchemeAndHttpHost() . $request->getBaseUrl());

            return;
        }

        // 400 is the answer to an invalid payload, which PayPal never sends
        if (\in_array($route, self::CALLBACK_ROUTES, true)
            && !$request->headers->has(ReachabilityProbe::HEADER)
            && $response->getStatusCode() !== Response::HTTP_BAD_REQUEST
        ) {
            $this->callbackStorage->recordCallback($salesChannelId, $request->getSchemeAndHttpHost());
        }
    }
}
