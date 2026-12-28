<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Checkout\SalesChannel;

use OpenApi\Attributes as OA;
use Psr\Log\LoggerInterface;
use Shopware\Core\Checkout\Cart\CartException;
use Shopware\Core\Checkout\Cart\Exception\CustomerNotLoggedInException;
use Shopware\Core\Checkout\Cart\SalesChannel\CartService;
use Shopware\Core\Checkout\Customer\CustomerEntity;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Checkout\Order\OrderException;
use Shopware\Core\Checkout\Order\SalesChannel\AbstractSetPaymentOrderRoute;
use Shopware\Core\Checkout\Payment\Cart\AbstractPaymentTransactionStructFactory;
use Shopware\Core\Checkout\Payment\PaymentException;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Sorting\FieldSorting;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Plugin\Exception\DecorationPatternException;
use Shopware\Core\Framework\Validation\DataBag\RequestDataBag;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\PayPalSDK\Struct\V2\Order;
use Swag\PayPal\Checkout\TestMode\TestModeScope;
use Swag\PayPal\Checkout\TokenResponse;
use Swag\PayPal\OrdersApi\Builder\AbstractOrderBuilder;
use Swag\PayPal\OrdersApi\Builder\ACDCOrderBuilder;
use Swag\PayPal\OrdersApi\Builder\ApplePayOrderBuilder;
use Swag\PayPal\OrdersApi\Builder\GooglePayOrderBuilder;
use Swag\PayPal\OrdersApi\Builder\PayPalOrderBuilder;
use Swag\PayPal\OrdersApi\Builder\VenmoOrderBuilder;
use Swag\PayPal\RestApi\PartnerAttributionId;
use Swag\PayPal\RestApi\V2\Resource\OrderResource;
use Swag\PayPal\Util\Log\FailureClassifier;
use Swag\PayPal\Util\Log\Log;
use Swag\PayPal\Util\Log\LogCode;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

#[Package('checkout')]
#[Route(defaults: ['_routeScope' => ['store-api']])]
class CreateOrderRoute extends AbstractCreateOrderRoute
{
    public const FAKE_URL = 'https://www.example.com/';

    /**
     * @internal
     */
    public function __construct(
        private readonly CartService $cartService,
        private readonly EntityRepository $orderRepository,
        private readonly PayPalOrderBuilder $payPalOrderBuilder,
        private readonly ACDCOrderBuilder $acdcOrderBuilder,
        private readonly ApplePayOrderBuilder $applePayOrderBuilder,
        private readonly GooglePayOrderBuilder $googlePayOrderBuilder,
        private readonly VenmoOrderBuilder $venmoOrderBuilder,
        private readonly OrderResource $orderResource,
        private readonly LoggerInterface $logger,
        private readonly AbstractPaymentTransactionStructFactory $paymentTransactionStructFactory,
        private readonly AbstractSetPaymentOrderRoute $paymentOrderRoute,
        private readonly TestModeScope $testModeScope,
    ) {
    }

    public function getDecorated(): AbstractCreateOrderRoute
    {
        throw new DecorationPatternException(self::class);
    }

    /**
     * @throws CustomerNotLoggedInException
     */
    #[OA\Post(
        path: '/paypal/create-order',
        operationId: 'createPayPalOrder',
        description: 'Creates a PayPal order from the existing cart or an order',
        requestBody: new OA\RequestBody(content: new OA\JsonContent(properties: [
            new OA\Property(
                property: 'product',
                description: 'Use an existing order id to create PayPal order',
                type: 'string',
                default: 'ppcp',
            ),
            new OA\Property(
                property: 'orderId',
                description: 'Use an existing order id to create PayPal order',
                type: 'string',
            ),
            new OA\Property(
                property: self::RETURN_URL,
                description: 'Return URL for the order experience context. Must be sent together with `cancelUrl`, otherwise both are ignored',
                type: 'string',
            ),
            new OA\Property(
                property: self::CANCEL_URL,
                description: 'Cancel URL for the order experience context. Must be sent together with `returnUrl`, otherwise both are ignored',
                type: 'string',
            ),
        ])),
        tags: ['Store API', 'PayPal'],
        responses: [new OA\Response(
            response: 200,
            description: 'Returns the created PayPal order id',
            content: new OA\JsonContent(properties: [new OA\Property(
                property: 'token',
                type: 'string',
            )])
        )]
    )]
    #[Route(path: '/store-api/paypal/create-order', name: 'store-api.paypal.create_order', defaults: [AbstractOrderBuilder::PRELIMINARY_ATTRIBUTE => true], methods: ['POST'])]
    #[Route(path: '/store-api/subscription/paypal/create-order', name: 'store-api.subscription.paypal.create_order', defaults: ['_subscriptionCart' => true, '_subscriptionContext' => true, AbstractOrderBuilder::PRELIMINARY_ATTRIBUTE => true], methods: ['POST'])]
    public function createPayPalOrder(SalesChannelContext $salesChannelContext, Request $request): TokenResponse
    {
        try {
            $requestDataBag = $this->createRequestDataBag($request);
            $request->request->replace($requestDataBag->all());

            $customer = $salesChannelContext->getCustomer();
            if ($customer === null) {
                throw CartException::customerNotLoggedIn();
            }

            $orderId = $requestDataBag->getAlnum('orderId');
            $product = $requestDataBag->getString('product');

            $orderBuilder = match ($product) {
                'acdc' => $this->acdcOrderBuilder,
                'applepay' => $this->applePayOrderBuilder,
                'googlepay' => $this->googlePayOrderBuilder,
                'venmo' => $this->venmoOrderBuilder,
                default => $this->payPalOrderBuilder,
            };

            $order = null;
            if ($orderId) {
                $this->paymentOrderRoute->setPayment($request, $salesChannelContext);
                $order = $this->loadOrder($orderId, $customer, $salesChannelContext);
            }

            // a test order or a test session pays in the sandbox, an existing order decides itself
            $response = $this->testModeScope->runForOrderOrContext($order, $salesChannelContext, function () use ($orderBuilder, $orderId, $order, $request, $salesChannelContext, $requestDataBag, $product): Order {
                $paypalOrder = $order !== null
                    ? $this->getOrderFromOrder($orderBuilder, $orderId, $order, $request, $salesChannelContext)
                    : $this->getOrderFromCart($orderBuilder, $salesChannelContext, $requestDataBag);

                return $this->orderResource->create($paypalOrder, $salesChannelContext->getSalesChannelId(), $this->getPartnerAttributionId($product));
            });

            return new TokenResponse($response->getId());
        } catch (\Throwable $e) {
            if (FailureClassifier::isCausedByBuyer($e)) {
                $this->logger->notice('Could not create the PayPal order: {errorCode}', Log::context(code: LogCode::CHECKOUT_ORDER_CREATION_DECLINED, exception: $e));
            } else {
                $this->logger->error('Could not create the PayPal order: {errorCode}, the buyer sees an error in the checkout', Log::context(code: LogCode::CHECKOUT_ORDER_CREATION_FAILED, exception: $e));
            }

            throw $e;
        }
    }

    private function getOrderFromCart(
        AbstractOrderBuilder $orderBuilder,
        SalesChannelContext $salesChannelContext,
        RequestDataBag $requestDataBag,
    ): Order {
        $cart = $this->cartService->getCart($salesChannelContext->getToken(), $salesChannelContext, caching: false, taxed: true);

        return $orderBuilder->getOrderFromCart($cart, $salesChannelContext, $requestDataBag);
    }

    private function loadOrder(string $orderId, CustomerEntity $customer, SalesChannelContext $salesChannelContext): OrderEntity
    {
        $criteria = new Criteria([$orderId]);
        $criteria->addFilter(new EqualsFilter('salesChannelId', $salesChannelContext->getSalesChannelId()));
        $criteria->addAssociation('transactions');
        $criteria->addAssociation('lineItems');
        $criteria->addAssociation('billingAddress.country');
        $criteria->addAssociation('billingAddress.countryState');
        $criteria->addAssociation('orderCustomer');
        $criteria->addAssociation('deliveries.shippingOrderAddress.country');
        $criteria->addAssociation('deliveries.shippingOrderAddress.countryState');
        $criteria->addAssociation('subscription');
        $criteria->addAssociation('currency');
        $criteria->addAssociation('salesChannel.domains');
        $criteria->getAssociation('transactions')->addSorting(new FieldSorting('createdAt'));
        /** @var OrderEntity|null $order */
        $order = $this->orderRepository->search($criteria, $salesChannelContext->getContext())->getEntities()->first();

        if ($order === null) {
            throw OrderException::orderNotFound($orderId);
        }

        $orderCustomer = $order->getOrderCustomer();
        if ($orderCustomer !== null && $orderCustomer->getCustomerId() !== null && $orderCustomer->getCustomerId() !== $customer->getId()) {
            throw OrderException::orderNotFound($orderId);
        }

        return $order;
    }

    private function getOrderFromOrder(
        AbstractOrderBuilder $orderBuilder,
        string $orderId,
        OrderEntity $order,
        Request $request,
        SalesChannelContext $salesChannelContext,
    ): Order {
        $transactionCollection = $order->getTransactions();
        if ($transactionCollection === null) {
            throw PaymentException::invalidOrder($orderId);
        }

        $transaction = $transactionCollection->last();
        if ($transaction === null) {
            throw PaymentException::invalidOrder($orderId);
        }

        return $orderBuilder->getOrder(
            $this->paymentTransactionStructFactory->build($transaction->getPaymentMethodId(), $salesChannelContext->getContext()),
            $transaction,
            $order,
            $salesChannelContext->getContext(),
            $request,
        );
    }

    private function getPartnerAttributionId(string $product): string
    {
        if ($product === '') {
            return PartnerAttributionId::PAYPAL_PPCP;
        }

        if (!isset(PartnerAttributionId::PRODUCT_ATTRIBUTION[$product])) {
            return PartnerAttributionId::PAYPAL_PPCP;
        }

        return PartnerAttributionId::PRODUCT_ATTRIBUTION[$product];
    }

    private function createRequestDataBag(Request $request): RequestDataBag
    {
        $requestDataBag = new RequestDataBag($request->request->all());

        $buyerUserAgent = $request->headers->get('user-agent');
        if ($buyerUserAgent !== null && $buyerUserAgent !== '') {
            $requestDataBag->set(self::PAYPAL_BUYER_USER_AGENT, $buyerUserAgent);
        }

        return $requestDataBag;
    }
}
