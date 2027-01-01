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
use Shopware\Core\Framework\Routing\RoutingException;
use Shopware\Core\Framework\Validation\DataBag\RequestDataBag;
use Shopware\Core\System\SalesChannel\Context\AbstractSalesChannelContextFactory;
use Shopware\Core\System\SalesChannel\ContextTokenResponse;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\PayPalSDK\Struct\ConstantsV2;
use Swag\PayPal\Checkout\Cart\Service\CartPriceService;
use Swag\PayPal\Checkout\CheckoutException;
use Swag\PayPal\Checkout\ExpressCheckout\ExpressCheckoutData;
use Swag\PayPal\Checkout\ExpressCheckout\Service\ExpressCustomerService;
use Swag\PayPal\Checkout\Payment\Service\OrderTransactionService;
use Swag\PayPal\Checkout\TestMode\TestModeScope;
use Swag\PayPal\RestApi\V2\Resource\OrderResource;
use Swag\PayPal\Util\Log\FailureClassifier;
use Swag\PayPal\Util\Log\Log;
use Swag\PayPal\Util\Log\LogCode;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

#[Package('checkout')]
#[Route(defaults: ['_routeScope' => ['store-api']])]
class ExpressPrepareCheckoutRoute extends AbstractExpressPrepareCheckoutRoute
{
    public const PAYPAL_EXPRESS_CHECKOUT_CART_EXTENSION_ID = 'payPalEcsCartData';
    public const PAYPAL_REQUEST_PARAMETER_TOKEN = 'token';

    /**
     * @internal
     */
    public function __construct(
        private readonly ExpressCustomerService $expressCustomerService,
        private readonly OrderTransactionService $orderTransactionService,
        private readonly AbstractSalesChannelContextFactory $salesChannelContextFactory,
        private readonly OrderResource $orderResource,
        private readonly CartService $cartService,
        private readonly CartPriceService $cartPriceService,
        private readonly LoggerInterface $logger,
        private readonly TestModeScope $testModeScope,
    ) {
    }

    public function getDecorated(): AbstractExpressPrepareCheckoutRoute
    {
        throw new DecorationPatternException(self::class);
    }

    #[OA\Post(
        path: '/paypal/express/prepare-checkout',
        operationId: 'preparePayPalExpressCheckout',
        description: 'Logs in a guest customer, with the data of a paypal order',
        requestBody: new OA\RequestBody(content: new OA\JsonContent(properties: [new OA\Property(
            property: 'token',
            description: 'ID of the paypal order',
            type: 'string'
        )])),
        tags: ['Store API', 'PayPal'],
        responses: [new OA\Response(
            response: Response::HTTP_OK,
            description: 'The url to redirect to',
            content: new OA\JsonContent(properties: [new OA\Property(
                property: 'redirectUrl',
                type: 'string'
            )])
        )],
    )]
    #[Route(path: '/store-api/paypal/express/prepare-checkout', name: 'store-api.paypal.express.prepare_checkout', methods: ['POST'])]
    public function prepareCheckout(SalesChannelContext $salesChannelContext, Request $request): ContextTokenResponse
    {
        $paypalOrderId = null;

        try {
            $paypalOrderId = $request->request->get(self::PAYPAL_REQUEST_PARAMETER_TOKEN);

            if (!\is_string($paypalOrderId)) {
                throw RoutingException::missingRequestParameter(self::PAYPAL_REQUEST_PARAMETER_TOKEN);
            }

            // the PayPal order of a test session is in the sandbox
            $paypalOrder = $this->testModeScope->runForContext($salesChannelContext, fn () => $this->orderResource->get($paypalOrderId, $salesChannelContext->getSalesChannel()->getId()));

            if ($paypalOrder->getStatus() !== ConstantsV2::ORDER_APPROVED) {
                throw CheckoutException::wrongOrderState(ConstantsV2::ORDER_APPROVED, $paypalOrder->getStatus());
            }

            if ($this->orderTransactionService->isReserved($paypalOrder->getId())) {
                throw CheckoutException::paypalOrderAlreadyUsed();
            }

            $newContextToken = $this->expressCustomerService->loginCustomer($paypalOrder, $salesChannelContext, new RequestDataBag($request->request->all()));

            // Since a new customer was logged in, the context changed in the system,
            // but this doesn't effect the current context given as parameter.
            // Because of that a new context for the following operations is created
            $newSalesChannelContext = $this->salesChannelContextFactory->create(
                $newContextToken,
                $salesChannelContext->getSalesChannel()->getId()
            );

            $cart = $this->cartService->getCart($newSalesChannelContext->getToken(), $salesChannelContext, taxed: true);

            $this->cartPriceService->validateProcessable($cart, $newSalesChannelContext);

            $expressCheckoutData = new ExpressCheckoutData($paypalOrderId);
            $cart->addExtension(self::PAYPAL_EXPRESS_CHECKOUT_CART_EXTENSION_ID, $expressCheckoutData);

            // The cart needs to be saved.
            $this->cartService->recalculate($cart, $newSalesChannelContext);

            return new ContextTokenResponse($cart->getToken());
        } catch (\Throwable $e) {
            $paypalOrderId = \is_string($paypalOrderId) ? $paypalOrderId : null;

            if (FailureClassifier::isCausedByBuyer($e)) {
                $this->logger->notice('Could not continue the Express Checkout: {errorCode}', Log::context(code: LogCode::EXPRESS_PREPARATION_DECLINED, paypalOrderId: $paypalOrderId, exception: $e));
            } else {
                $this->logger->error('Could not continue the Express Checkout: {errorCode}, the buyer sees an error', Log::context(code: LogCode::EXPRESS_PREPARATION_FAILED, paypalOrderId: $paypalOrderId, exception: $e));
            }

            throw $e;
        }
    }
}
