<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Unit\Checkout\SalesChannel;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Checkout\Cart\SalesChannel\CartService;
use Shopware\Core\Checkout\Customer\CustomerEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionEntity;
use Shopware\Core\Checkout\Order\OrderCollection;
use Shopware\Core\Checkout\Order\SalesChannel\AbstractSetPaymentOrderRoute;
use Shopware\Core\Checkout\Payment\Cart\PaymentTransactionStructFactory;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Test\Generator;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;
use Shopware\Core\Test\TestDefaults;
use Shopware\PayPalSDK\Struct\V2\Order;
use Swag\PayPal\Checkout\SalesChannel\CreateOrderRoute;
use Swag\PayPal\Checkout\TestMode\TestModeScope;
use Swag\PayPal\OrdersApi\Builder\ACDCOrderBuilder;
use Swag\PayPal\OrdersApi\Builder\ApplePayOrderBuilder;
use Swag\PayPal\OrdersApi\Builder\GooglePayOrderBuilder;
use Swag\PayPal\OrdersApi\Builder\PayPalOrderBuilder;
use Swag\PayPal\OrdersApi\Builder\VenmoOrderBuilder;
use Swag\PayPal\RestApi\V2\Resource\OrderResource;
use Swag\PayPal\Test\Unit\_fixtures\TestOrderFactory;
use Symfony\Component\HttpFoundation\Request;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(CreateOrderRoute::class)]
class CreateOrderRouteTestModeTest extends TestCase
{
    private TestModeScope $testModeScope;

    protected function setUp(): void
    {
        $this->testModeScope = new TestModeScope();
    }

    public function testTestSessionCreatesThePayPalOrderInTestMode(): void
    {
        $context = Generator::generateSalesChannelContext(customer: $this->createCustomer());
        $context->addState(TestModeScope::CONTEXT_STATE);

        /** @var StaticEntityRepository<OrderCollection> $orderRepository */
        $orderRepository = new StaticEntityRepository([]);
        $route = $this->createRoute($orderRepository, expectedTestMode: true);

        static::assertSame('paypal-order-id', $route->createPayPalOrder($context, new Request())->getToken());
        static::assertFalse($this->testModeScope->isActive());
    }

    #[DataProvider('existingOrderProvider')]
    public function testExistingOrderDecidesInsteadOfTheSession(bool $testOrder, bool $testSession): void
    {
        $context = Generator::generateSalesChannelContext(customer: $this->createCustomer());
        if ($testSession) {
            $context->addState(TestModeScope::CONTEXT_STATE);
        }

        $transaction = new OrderTransactionEntity();
        $transaction->setId('transaction-id');
        $transaction->setPaymentMethodId('payment-method-id');
        $order = TestOrderFactory::createOrder($testOrder);
        $order->setId('order-id');
        $order->setSalesChannelId(TestDefaults::SALES_CHANNEL);
        $order->setTransactions(new OrderTransactionCollection([$transaction]));

        /** @var StaticEntityRepository<OrderCollection> $orderRepository */
        $orderRepository = new StaticEntityRepository([new OrderCollection([$order])]);
        $route = $this->createRoute($orderRepository, expectedTestMode: $testOrder);

        $route->createPayPalOrder($context, new Request(request: ['orderId' => 'order-id']));
    }

    public static function existingOrderProvider(): \Generator
    {
        yield 'live order in a test session' => [false, true];
        yield 'test order in a normal session' => [true, false];
    }

    /**
     * @param StaticEntityRepository<OrderCollection> $orderRepository
     */
    private function createRoute(StaticEntityRepository $orderRepository, bool $expectedTestMode): CreateOrderRoute
    {
        $cartService = static::createStub(CartService::class);
        $cartService->method('getCart')->willReturn(new Cart('token'));

        $payPalOrderBuilder = static::createStub(PayPalOrderBuilder::class);
        $payPalOrderBuilder->method('getOrderFromCart')->willReturn(new Order());
        $payPalOrderBuilder->method('getOrder')->willReturn(new Order());

        $testModeScope = $this->testModeScope;
        $orderResource = $this->createMock(OrderResource::class);
        $orderResource
            ->expects($this->once())
            ->method('create')
            ->willReturnCallback(static function () use ($testModeScope, $expectedTestMode): Order {
                static::assertSame($expectedTestMode, $testModeScope->isActive());

                return (new Order())->assign(['id' => 'paypal-order-id']);
            });

        return new CreateOrderRoute(
            $cartService,
            $orderRepository,
            $payPalOrderBuilder,
            static::createStub(ACDCOrderBuilder::class),
            static::createStub(ApplePayOrderBuilder::class),
            static::createStub(GooglePayOrderBuilder::class),
            static::createStub(VenmoOrderBuilder::class),
            $orderResource,
            new NullLogger(),
            new PaymentTransactionStructFactory(),
            static::createStub(AbstractSetPaymentOrderRoute::class),
            $this->testModeScope,
        );
    }

    private function createCustomer(): CustomerEntity
    {
        $customer = new CustomerEntity();
        $customer->setId('customer-id');

        return $customer;
    }
}
