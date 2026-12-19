<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Unit\Checkout\SalesChannel;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Checkout\Cart\SalesChannel\CartService;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionEntity;
use Shopware\Core\Checkout\Order\OrderCollection;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Checkout\Order\SalesChannel\AbstractSetPaymentOrderRoute;
use Shopware\Core\Checkout\Payment\Cart\PaymentTransactionStructFactory;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Framework\Validation\DataBag\DataBag;
use Shopware\Core\Test\Generator;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;
use Shopware\PayPalSDK\Struct\V2\Order;
use Swag\PayPal\Checkout\Payment\Service\PendingCartOrderService;
use Swag\PayPal\Checkout\SalesChannel\CreateOrderRoute;
use Swag\PayPal\OrdersApi\Builder\ACDCOrderBuilder;
use Swag\PayPal\OrdersApi\Builder\ApplePayOrderBuilder;
use Swag\PayPal\OrdersApi\Builder\GooglePayOrderBuilder;
use Swag\PayPal\OrdersApi\Builder\PayPalOrderBuilder;
use Swag\PayPal\OrdersApi\Builder\VenmoOrderBuilder;
use Swag\PayPal\RestApi\V2\Resource\OrderResource;
use Swag\PayPal\Test\Unit\Mock\Setting\Service\SystemConfigServiceMock;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpFoundation\Request;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(CreateOrderRoute::class)]
class CreateOrderRoutePendingCartOrderTest extends TestCase
{
    private const PAYPAL_ORDER_ID = 'PAYPALORDERID';

    #[DataProvider('rememberedProductProvider')]
    public function testRemembersPayPalOrderOfTheCart(string $product): void
    {
        $context = Generator::generateSalesChannelContext();

        $pendingCartOrderService = $this->createMock(PendingCartOrderService::class);
        $pendingCartOrderService
            ->expects($this->once())
            ->method('remember')
            ->with(
                self::PAYPAL_ORDER_ID,
                static::callback(static fn (Cart $cart): bool => $cart->getHash() === 'cart-hash'),
                static::callback(static fn (DataBag $confirmForm): bool => $confirmForm->get('customerComment') === 'Please ring twice'),
                $context,
            );

        $response = $this->createRoute($pendingCartOrderService)->createPayPalOrder($context, new Request(request: ['product' => $product, 'customerComment' => 'Please ring twice']));

        static::assertSame(self::PAYPAL_ORDER_ID, $response->getToken());
    }

    public static function rememberedProductProvider(): \Generator
    {
        yield 'smart payment buttons' => ['spb'];
        yield 'default' => [''];
    }

    /**
     * @param array<string, string> $parameters
     * @param array<string, bool> $attributes
     */
    #[DataProvider('notRememberedProvider')]
    public function testDoesNotRememberOtherPayPalOrders(array $parameters, array $attributes = []): void
    {
        $pendingCartOrderService = $this->createMock(PendingCartOrderService::class);
        $pendingCartOrderService->expects($this->never())->method('remember');

        $response = $this->createRoute($pendingCartOrderService)->createPayPalOrder(
            Generator::generateSalesChannelContext(),
            new Request(request: $parameters, attributes: $attributes),
        );

        static::assertSame(self::PAYPAL_ORDER_ID, $response->getToken());
    }

    public static function notRememberedProvider(): \Generator
    {
        yield 'card' => [['product' => 'acdc']];
        yield 'Apple Pay' => [['product' => 'applepay']];
        yield 'Google Pay' => [['product' => 'googlepay']];
        yield 'Venmo' => [['product' => 'venmo']];
        yield 'existing order' => [['product' => 'spb', 'orderId' => 'orderid']];
        yield 'subscription cart' => [['product' => 'spb'], ['_subscriptionCart' => true]];
    }

    public function testFailedRememberingDoesNotFailTheCheckout(): void
    {
        $context = Generator::generateSalesChannelContext(domainId: Uuid::randomHex());

        $connection = $this->createMock(Connection::class);
        $connection
            ->expects($this->once())
            ->method('insert')
            ->willThrowException(new \RuntimeException('table is missing'));

        $response = $this->createRoute(new PendingCartOrderService($connection, new MockClock(), new NullLogger(), SystemConfigServiceMock::createWithoutCredentials()))
            ->createPayPalOrder($context, new Request(request: ['product' => 'spb']));

        static::assertSame(self::PAYPAL_ORDER_ID, $response->getToken());
    }

    private function createRoute(PendingCartOrderService $pendingCartOrderService): CreateOrderRoute
    {
        $transaction = (new OrderTransactionEntity())->assign(['id' => 'transaction-id', 'paymentMethodId' => 'payment-method-id']);
        $order = (new OrderEntity())->assign(['id' => 'orderid', 'transactions' => new OrderTransactionCollection([$transaction])]);
        /** @var StaticEntityRepository<OrderCollection> $orderRepository */
        $orderRepository = new StaticEntityRepository([new OrderCollection([$order])]);

        $orderResource = static::createStub(OrderResource::class);
        $orderResource->method('create')->willReturn((new Order())->assign(['id' => self::PAYPAL_ORDER_ID]));

        $cart = new Cart('token');
        $cart->setHash('cart-hash');
        $cartService = static::createStub(CartService::class);
        $cartService->method('getCart')->willReturn($cart);

        return new CreateOrderRoute(
            $cartService,
            $orderRepository,
            static::createStub(PayPalOrderBuilder::class),
            static::createStub(ACDCOrderBuilder::class),
            static::createStub(ApplePayOrderBuilder::class),
            static::createStub(GooglePayOrderBuilder::class),
            static::createStub(VenmoOrderBuilder::class),
            $orderResource,
            new NullLogger(),
            new PaymentTransactionStructFactory(),
            static::createStub(AbstractSetPaymentOrderRoute::class),
            $pendingCartOrderService,
        );
    }
}
