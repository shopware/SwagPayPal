<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Diagnostics\Reachability;

use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Routing\KernelListenerPriorities;
use Swag\PayPal\Checkout\ExpressCheckout\Service\ShippingCallbackUrlGenerator;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * @internal
 */
#[Package('checkout')]
class ReachabilityProbeSubscriber implements EventSubscriberInterface
{
    private const PROBED_ROUTES = [
        'api.action.paypal.webhook.execute',
        ShippingCallbackUrlGenerator::STOREFRONT_ROUTE,
        ShippingCallbackUrlGenerator::STORE_API_ROUTE,
    ];

    public static function getSubscribedEvents(): array
    {
        return [
            // after Shopware's checks of the request, so the probe fails where PayPal's calls would
            KernelEvents::CONTROLLER => ['answerProbe', KernelListenerPriorities::KERNEL_CONTROLLER_EVENT_SCOPE_VALIDATE_POST],
        ];
    }

    public function answerProbe(ControllerEvent $event): void
    {
        $request = $event->getRequest();
        if (!$request->headers->has(ReachabilityProbe::HEADER) || !\in_array($request->attributes->get('_route'), self::PROBED_ROUTES, true)) {
            return;
        }

        $event->setController(static fn () => new Response(status: Response::HTTP_NO_CONTENT, headers: [ReachabilityProbe::HEADER => '1']));
    }
}
