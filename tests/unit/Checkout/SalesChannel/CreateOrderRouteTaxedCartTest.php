<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Unit\Checkout\SalesChannel;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Shopware\Core\Checkout\Cart\AbstractCartPersister;
use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Checkout\Cart\CartCalculator;
use Shopware\Core\Checkout\Cart\CartFactory;
use Shopware\Core\Checkout\Cart\SalesChannel\AbstractCartDeleteRoute;
use Shopware\Core\Checkout\Cart\SalesChannel\AbstractCartItemAddRoute;
use Shopware\Core\Checkout\Cart\SalesChannel\AbstractCartItemRemoveRoute;
use Shopware\Core\Checkout\Cart\SalesChannel\AbstractCartItemUpdateRoute;
use Shopware\Core\Checkout\Cart\SalesChannel\AbstractCartLoadRoute;
use Shopware\Core\Checkout\Cart\SalesChannel\AbstractCartOrderRoute;
use Shopware\Core\Checkout\Cart\SalesChannel\CartResponse;
use Shopware\Core\Checkout\Cart\SalesChannel\CartService;
use Shopware\Core\Checkout\Customer\CustomerEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderCustomer\OrderCustomerEntity;
use Shopware\Core\Checkout\Order\OrderCollection;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Checkout\Order\OrderException;
use Shopware\Core\Checkout\Order\SalesChannel\AbstractSetPaymentOrderRoute;
use Shopware\Core\Checkout\Payment\Cart\AbstractPaymentTransactionStructFactory;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Validation\DataBag\RequestDataBag;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\Test\Generator;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;
use Shopware\PayPalSDK\Struct\V2\Order;
use Swag\PayPal\Checkout\Payment\Service\PendingCartOrderService;
use Swag\PayPal\Checkout\SalesChannel\CreateOrderRoute;
use Swag\PayPal\OrdersApi\Builder\AbstractOrderBuilder;
use Swag\PayPal\OrdersApi\Builder\ACDCOrderBuilder;
use Swag\PayPal\OrdersApi\Builder\ApplePayOrderBuilder;
use Swag\PayPal\OrdersApi\Builder\GooglePayOrderBuilder;
use Swag\PayPal\OrdersApi\Builder\PayPalOrderBuilder;
use Swag\PayPal\OrdersApi\Builder\VenmoOrderBuilder;
use Swag\PayPal\RestApi\PartnerAttributionId;
use Swag\PayPal\RestApi\V2\Resource\OrderResource;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(CreateOrderRoute::class)]
class CreateOrderRouteTaxedCartTest extends TestCase
{
    public function testCreatePaymentLoadsTaxedCartThroughCartLoadRoute(): void
    {
        $customer = new CustomerEntity();
        $customer->setId('customer-id');

        $salesChannelContext = $this->createMock(SalesChannelContext::class);
        $salesChannelContext
            ->method('getCustomer')
            ->willReturn($customer);
        $salesChannelContext
            ->method('getToken')
            ->willReturn('create-order-token');

        $cart = new Cart('create-order-token');

        $exception = new \RuntimeException('stop after taxed cart load');

        $payPalOrderBuilder = $this->createMock(PayPalOrderBuilder::class);
        $payPalOrderBuilder
            ->expects($this->once())
            ->method('getOrderFromCart')
            ->with(
                $cart,
                $salesChannelContext,
                static::callback(static function (RequestDataBag $requestDataBag): bool {
                    static::assertSame('Mozilla/5.0 Route App Switch Test', $requestDataBag->getString(CreateOrderRoute::PAYPAL_BUYER_USER_AGENT));

                    return true;
                }),
            )
            ->willThrowException($exception);

        $route = new CreateOrderRoute(
            $this->createTaxedCartService($cart, $salesChannelContext),
            $this->createMock(EntityRepository::class),
            $payPalOrderBuilder,
            $this->createMock(ACDCOrderBuilder::class),
            $this->createMock(ApplePayOrderBuilder::class),
            $this->createMock(GooglePayOrderBuilder::class),
            $this->createMock(VenmoOrderBuilder::class),
            $this->createMock(OrderResource::class),
            new NullLogger(),
            $this->createMock(AbstractPaymentTransactionStructFactory::class),
            $this->createMock(AbstractSetPaymentOrderRoute::class),
            $this->createMock(PendingCartOrderService::class),
        );

        static::expectExceptionObject($exception);

        $route->createPayPalOrder($salesChannelContext, new Request([], [], [], [], [], [
            'HTTP_USER_AGENT' => 'Mozilla/5.0 Route App Switch Test',
        ]));
    }

    #[DataProvider('productProvider')]
    public function testProductSelectsOrderBuilderAndPartnerAttribution(string $product, string $expectedBuilder, string $expectedAttributionId): void
    {
        $salesChannelContext = $this->createSalesChannelContextWithCustomer('customer-id');
        $orderResource = $this->createMock(OrderResource::class);
        $orderResource->expects($this->once())
            ->method('create')
            ->with(static::anything(), $salesChannelContext->getSalesChannelId(), $expectedAttributionId)
            ->willReturn((new Order())->assign(['id' => 'paypal-order-id']));

        $route = new CreateOrderRoute(
            $this->createTaxedCartService(new Cart($salesChannelContext->getToken()), $salesChannelContext),
            static::createStub(EntityRepository::class),
            $this->createOrderBuilder(PayPalOrderBuilder::class, $expectedBuilder === 'paypal'),
            $this->createOrderBuilder(ACDCOrderBuilder::class, $expectedBuilder === 'acdc'),
            $this->createOrderBuilder(ApplePayOrderBuilder::class, $expectedBuilder === 'applepay'),
            $this->createOrderBuilder(GooglePayOrderBuilder::class, $expectedBuilder === 'googlepay'),
            $this->createOrderBuilder(VenmoOrderBuilder::class, $expectedBuilder === 'venmo'),
            $orderResource,
            new NullLogger(),
            static::createStub(AbstractPaymentTransactionStructFactory::class),
            static::createStub(AbstractSetPaymentOrderRoute::class),
            static::createStub(PendingCartOrderService::class),
        );

        $response = $route->createPayPalOrder($salesChannelContext, new Request([], ['product' => $product]));

        static::assertSame('paypal-order-id', $response->getToken());
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function productProvider(): iterable
    {
        yield 'acdc' => ['acdc', 'acdc', PartnerAttributionId::PAYPAL_PPCP];
        yield 'applepay has no attribution of its own' => ['applepay', 'applepay', PartnerAttributionId::PAYPAL_PPCP];
        yield 'googlepay has no attribution of its own' => ['googlepay', 'googlepay', PartnerAttributionId::PAYPAL_PPCP];
        yield 'venmo has no attribution of its own' => ['venmo', 'venmo', PartnerAttributionId::PAYPAL_PPCP];
        yield 'ppcp' => ['ppcp', 'paypal', PartnerAttributionId::PAYPAL_PPCP];
        yield 'spb keeps its smart payment buttons attribution' => ['spb', 'paypal', PartnerAttributionId::SMART_PAYMENT_BUTTONS];
        yield 'unknown product falls back to the PayPal builder and PPCP attribution' => ['unknown', 'paypal', PartnerAttributionId::PAYPAL_PPCP];
        yield 'missing product falls back to the PayPal builder and PPCP attribution' => ['', 'paypal', PartnerAttributionId::PAYPAL_PPCP];
    }

    public function testCreatePaymentWithUnknownOrderThrowsOrderNotFound(): void
    {
        $orderRepository = $this->createOrderRepository(new OrderCollection());

        $this->expectExceptionObject(OrderException::orderNotFound('missingorder'));

        $this->createRouteForOrders($orderRepository)->createPayPalOrder(
            $this->createSalesChannelContextWithCustomer('customer-id'),
            new Request([], ['orderId' => 'missingorder']),
        );
    }

    public function testCreatePaymentWithOrderOfAnotherCustomerThrowsOrderNotFound(): void
    {
        $orderCustomer = new OrderCustomerEntity();
        $orderCustomer->setId('order-customer-id');
        $orderCustomer->setCustomerId('another-customer-id');
        $order = new OrderEntity();
        $order->setId('foreignorder');
        $order->setOrderCustomer($orderCustomer);

        $this->expectExceptionObject(OrderException::orderNotFound('foreignorder'));

        $this->createRouteForOrders($this->createOrderRepository(new OrderCollection([$order])))->createPayPalOrder(
            $this->createSalesChannelContextWithCustomer('customer-id'),
            new Request([], ['orderId' => 'foreignorder']),
        );
    }

    private function createTaxedCartService(
        Cart $cart,
        SalesChannelContext $salesChannelContext,
    ): CartService {
        $cartLoadRoute = $this->createMock(AbstractCartLoadRoute::class);
        $cartLoadRoute
            ->expects($this->once())
            ->method('load')
            ->with(
                static::callback(static function (Request $request) use ($cart): bool {
                    static::assertSame($cart->getToken(), $request->query->get('token'));
                    static::assertTrue($request->query->getBoolean('taxed'));

                    return true;
                }),
                $salesChannelContext,
            )
            ->willReturn(new CartResponse($cart));

        $cartService = new CartService(
            $this->createMock(AbstractCartPersister::class),
            $this->createMock(EventDispatcherInterface::class),
            $this->createMock(CartCalculator::class),
            $cartLoadRoute,
            $this->createMock(AbstractCartDeleteRoute::class),
            $this->createMock(AbstractCartItemAddRoute::class),
            $this->createMock(AbstractCartItemUpdateRoute::class),
            $this->createMock(AbstractCartItemRemoveRoute::class),
            $this->createMock(AbstractCartOrderRoute::class),
            $this->createMock(CartFactory::class),
        );

        // resolving the sales channel context already cached an untaxed cart for this token
        $cartService->setCart(new Cart($cart->getToken()));

        return $cartService;
    }

    private function createSalesChannelContextWithCustomer(string $customerId): SalesChannelContext
    {
        $customer = new CustomerEntity();
        $customer->setId($customerId);

        return Generator::generateSalesChannelContext(customer: $customer);
    }

    /**
     * @return StaticEntityRepository<OrderCollection>
     */
    private function createOrderRepository(OrderCollection $orders): StaticEntityRepository
    {
        /** @var StaticEntityRepository<OrderCollection> $repository */
        $repository = new StaticEntityRepository([$orders]);

        return $repository;
    }

    /**
     * @param StaticEntityRepository<OrderCollection> $orderRepository
     */
    private function createRouteForOrders(StaticEntityRepository $orderRepository): CreateOrderRoute
    {
        return new CreateOrderRoute(
            static::createStub(CartService::class),
            $orderRepository,
            static::createStub(PayPalOrderBuilder::class),
            static::createStub(ACDCOrderBuilder::class),
            static::createStub(ApplePayOrderBuilder::class),
            static::createStub(GooglePayOrderBuilder::class),
            static::createStub(VenmoOrderBuilder::class),
            static::createStub(OrderResource::class),
            new NullLogger(),
            static::createStub(AbstractPaymentTransactionStructFactory::class),
            static::createStub(AbstractSetPaymentOrderRoute::class),
            static::createStub(PendingCartOrderService::class),
        );
    }

    /**
     * @template T of AbstractOrderBuilder
     *
     * @param class-string<T> $class
     *
     * @return T&MockObject
     */
    private function createOrderBuilder(string $class, bool $isSelected): MockObject
    {
        $builder = $this->createMock($class);
        $builder->expects($isSelected ? $this->once() : $this->never())
            ->method('getOrderFromCart')
            ->willReturn(new Order());

        return $builder;
    }
}
