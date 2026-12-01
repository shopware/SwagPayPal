<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Checkout\ExpressCheckout\SalesChannel;

use OpenApi\Attributes as OA;
use Psr\Log\LoggerInterface;
use Shopware\Core\Checkout\Cart\SalesChannel\CartService;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Plugin\Exception\DecorationPatternException;
use Shopware\Core\Framework\Validation\DataBag\RequestDataBag;
use Shopware\Core\PlatformRequest;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Shopware\PayPalSDK\Struct\V2\Order\ApplicationContext;
use Shopware\PayPalSDK\Struct\V2\Order\PaymentSource\Common\Attributes\OrderUpdateCallbackConfig;
use Shopware\Storefront\Framework\Routing\StorefrontRouteScope;
use Swag\PayPal\Checkout\Cart\Service\CartPriceService;
use Swag\PayPal\Checkout\ExpressCheckout\Service\DigitalGoodsCategoryRemover;
use Swag\PayPal\Checkout\SalesChannel\AbstractCreateOrderRoute;
use Swag\PayPal\Checkout\TokenResponse;
use Swag\PayPal\Diagnostics\ExpressCallback\Recording\CallbackRoute;
use Swag\PayPal\Diagnostics\ExpressCallback\Recording\ExpressCallbackStorage;
use Swag\PayPal\OrdersApi\Builder\PayPalOrderBuilder;
use Swag\PayPal\RestApi\PartnerAttributionId;
use Swag\PayPal\RestApi\V2\Resource\OrderResource;
use Swag\PayPal\Setting\Settings;
use Swag\PayPal\Util\Log\FailureClassifier;
use Swag\PayPal\Util\Log\Log;
use Swag\PayPal\Util\Log\LogCode;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Routing\RouterInterface;

#[Package('checkout')]
#[Route(defaults: ['_routeScope' => ['store-api']])]
class ExpressCreateOrderRoute extends AbstractExpressCreateOrderRoute
{
    /**
     * @internal
     */
    public function __construct(
        private readonly CartService $cartService,
        private readonly PayPalOrderBuilder $paypalOrderBuilder,
        private readonly OrderResource $orderResource,
        private readonly CartPriceService $cartPriceService,
        private readonly SystemConfigService $systemConfigService,
        private readonly RouterInterface $router,
        private readonly LoggerInterface $logger,
        private readonly ExpressCallbackStorage $callbackStorage,
    ) {
    }

    public function getDecorated(): AbstractExpressCreateOrderRoute
    {
        throw new DecorationPatternException(self::class);
    }

    #[OA\Post(
        path: '/paypal/express/create-order',
        operationId: 'createPayPalExpressOrder',
        description: 'Creates a PayPal order from the existing cart',
        requestBody: new OA\RequestBody(content: new OA\JsonContent(properties: [
            new OA\Property(
                property: AbstractCreateOrderRoute::RETURN_URL,
                description: 'Return URL for the order experience context. Must be sent together with `cancelUrl`, otherwise both are ignored',
                type: 'string',
            ),
            new OA\Property(
                property: AbstractCreateOrderRoute::CANCEL_URL,
                description: 'Cancel URL for the order experience context. Must be sent together with `returnUrl`, otherwise both are ignored',
                type: 'string',
            ),
        ])),
        tags: ['Store API', 'PayPal'],
        responses: [new OA\Response(
            response: Response::HTTP_OK,
            description: 'The new token of the order'
        )]
    )]
    #[Route(path: '/store-api/paypal/express/create-order', name: 'store-api.paypal.express.create_order', methods: ['POST'])]
    public function createPayPalOrder(Request $request, SalesChannelContext $salesChannelContext): TokenResponse
    {
        try {
            $cart = $this->cartService->getCart($salesChannelContext->getToken(), $salesChannelContext, caching: false, taxed: true);

            $this->cartPriceService->validateProcessable($cart, $salesChannelContext);

            $order = $this->paypalOrderBuilder->getOrderFromCart($cart, $salesChannelContext, new RequestDataBag($request->request->all()));
            DigitalGoodsCategoryRemover::remove($order);
            $experienceContext = $order->getPaymentSource()?->getPaypal()?->getExperienceContext();

            if ($experienceContext !== null) {
                $experienceContext->setShippingPreference(ApplicationContext::SHIPPING_PREFERENCE_GET_FROM_FILE);
                $experienceContext->setUserAction(ApplicationContext::USER_ACTION_CONTINUE);

                // Configure shipping callback for dynamic price recalculation
                if (!$this->systemConfigService->getBool(Settings::IS_LOCAL_ENVIRONMENT, $salesChannelContext->getSalesChannelId()) && $this->systemConfigService->getBool(Settings::ECS_SHIPPING_CALLBACK_ENABLED, $salesChannelContext->getSalesChannelId())) {
                    $isStorefront = \in_array(
                        StorefrontRouteScope::ID,
                        $request->attributes->get(PlatformRequest::ATTRIBUTE_ROUTE_SCOPE, []),
                        true,
                    );

                    $callbackConfig = new OrderUpdateCallbackConfig();
                    $callbackUrl = $this->router->generate(
                        $isStorefront ? 'frontend.paypal.express.shipping_callback' : 'store-api.paypal.express.shipping_callback',
                        ['salesChannelId' => $salesChannelContext->getSalesChannelId(), 'token' => $salesChannelContext->getToken()],
                        UrlGeneratorInterface::ABSOLUTE_URL,
                    );
                    $this->callbackStorage->recordUrl(
                        $salesChannelContext->getSalesChannelId(),
                        $isStorefront ? CallbackRoute::Storefront : CallbackRoute::StoreApi,
                        $callbackUrl,
                    );

                    $callbackConfig->setCallbackUrl($callbackUrl);
                    $callbackConfig->setCallbackEvents([OrderUpdateCallbackConfig::CALLBACK_EVENT_SHIPPING_OPTIONS]);
                    $experienceContext->setOrderUpdateCallbackConfig($callbackConfig);

                    $this->logger->debug('Requested shipping callbacks from PayPal', Log::context(callbackHost: \parse_url($callbackUrl, \PHP_URL_HOST) ?: null));
                } else {
                    $this->logger->debug('Did not request shipping callbacks, because they are disabled in the settings');
                }
            }

            $orderResponse = $this->orderResource->create(
                $order,
                $salesChannelContext->getSalesChannel()->getId(),
                PartnerAttributionId::PAYPAL_EXPRESS_CHECKOUT
            );

            return new TokenResponse($orderResponse->getId());
        } catch (\Throwable $e) {
            if (FailureClassifier::isCausedByBuyer($e)) {
                $this->logger->notice('Could not create the PayPal order: {errorCode}', Log::context(code: LogCode::CHECKOUT_ORDER_CREATION_DECLINED, exception: $e));
            } else {
                $this->logger->error('Could not create the PayPal order: {errorCode}, the buyer sees an error in the checkout', Log::context(code: LogCode::CHECKOUT_ORDER_CREATION_FAILED, exception: $e));
            }

            throw $e;
        }
    }
}
