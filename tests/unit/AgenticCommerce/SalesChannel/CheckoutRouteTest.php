<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Unit\AgenticCommerce\SalesChannel;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Checkout\Cart\SalesChannel\AbstractCartOrderRoute;
use Shopware\Core\Checkout\Cart\SalesChannel\CartOrderRouteResponse;
use Shopware\Core\Checkout\Cart\SalesChannel\CartService;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionEntity;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Checkout\Payment\Cart\PaymentTransactionStruct;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Test\Generator;
use Shopware\PayPalSDK\Struct\AgenticCommerce\V1\PayPalCart;
use Shopware\PayPalSDK\Struct\V2\Order;
use Swag\PayPal\AgenticCommerce\Exception\AgentException;
use Swag\PayPal\AgenticCommerce\SalesChannel\CheckoutRoute;
use Swag\PayPal\AgenticCommerce\Util\PayPalCartTransformer;
use Swag\PayPal\Checkout\Payment\PayPalPaymentHandler;
use Swag\PayPal\Checkout\TestMode\TestModeScope;
use Swag\PayPal\RestApi\V2\Resource\OrderResource;
use Swag\PayPal\Test\Unit\_fixtures\TestOrderFactory;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * @internal
 */
#[CoversClass(CheckoutRoute::class)]
#[Package('checkout')]
class CheckoutRouteTest extends TestCase
{
    public function testCheckoutWithInvalidCartToken(): void
    {
        $route = new CheckoutRoute(
            static::createStub(AbstractCartOrderRoute::class),
            static::createStub(CartService::class),
            static::createStub(OrderResource::class),
            static::createStub(PayPalPaymentHandler::class),
            static::createStub(PayPalCartTransformer::class),
            new TestModeScope(),
        );

        $this->expectExceptionObject(AgentException::invalidCartId());

        $route->checkout('invalid-token', new Request(), Generator::generateSalesChannelContext());
    }

    public function testCheckoutWithEmptyCart(): void
    {
        $token = 'CART-TOKEN';

        $cartService = $this->createMock(CartService::class);
        $cartService
            ->expects($this->once())
            ->method('getCart')
            ->with('TOKEN')
            ->willReturn(new Cart('TOKEN'));

        $route = new CheckoutRoute(
            static::createStub(AbstractCartOrderRoute::class),
            $cartService,
            static::createStub(OrderResource::class),
            static::createStub(PayPalPaymentHandler::class),
            static::createStub(PayPalCartTransformer::class),
            new TestModeScope(),
        );

        $this->expectExceptionObject(AgentException::cartNotFound($token));

        $route->checkout($token, new Request(), Generator::generateSalesChannelContext());
    }

    public function testCheckoutWithoutTransaction(): void
    {
        $token = 'CART-TOKEN';

        $cartService = $this->createMock(CartService::class);
        $cartService
            ->expects($this->once())
            ->method('getCart')
            ->with('TOKEN')
            ->willReturn(Generator::createCart());

        $order = new OrderEntity();
        $order->setTransactions(new OrderTransactionCollection([]));

        $orderResponse = new CartOrderRouteResponse($order);

        $orderRoute = $this->createMock(AbstractCartOrderRoute::class);
        $orderRoute
            ->expects($this->once())
            ->method('order')
            ->willReturn($orderResponse);

        $route = new CheckoutRoute(
            $orderRoute,
            $cartService,
            static::createStub(OrderResource::class),
            static::createStub(PayPalPaymentHandler::class),
            static::createStub(PayPalCartTransformer::class),
            new TestModeScope(),
        );

        $this->expectExceptionObject(AgentException::orderSystemError());

        $route->checkout($token, new Request(), Generator::generateSalesChannelContext());
    }

    public function testCheckoutCompletesTheCartWhenPaymentNeedsNoRedirect(): void
    {
        $token = 'CART-TOKEN';

        $context = Generator::generateSalesChannelContext();
        $cart = Generator::createCart();

        $request = new Request(content: \json_encode(['payment_method' => ['token' => 'PAYPAL-ORDER-ID']], \JSON_THROW_ON_ERROR));

        $cartService = $this->createMock(CartService::class);
        $cartService
            ->expects($this->once())
            ->method('getCart')
            ->with('TOKEN')
            ->willReturn($cart);

        $transaction = new OrderTransactionEntity();
        $transaction->setId('primary-order-transaction-id');

        $order = new OrderEntity();
        $order->setTransactions(new OrderTransactionCollection([$transaction]));

        // @deprecated tag:v11.0.0 - remove if condition with min-version of 6.7.1.0, keep content
        // @phpstan-ignore function.alreadyNarrowedType
        if (\method_exists($order, 'setPrimaryOrderTransactionId')) {
            $order->setPrimaryOrderTransactionId($transaction->getId());
        }

        $orderResponse = new CartOrderRouteResponse($order);

        $orderRoute = $this->createMock(AbstractCartOrderRoute::class);
        $orderRoute
            ->expects($this->once())
            ->method('order')
            ->willReturn($orderResponse);

        $payPalOrder = new Order();
        $payPalOrder->setId('PAYPAL-ORDER-ID');

        $orderResource = $this->createMock(OrderResource::class);
        $orderResource
            ->expects($this->once())
            ->method('get')
            ->with('PAYPAL-ORDER-ID', $context->getSalesChannelId())
            ->willReturn($payPalOrder);

        $payPalCart = new PayPalCart();
        $payPalCart->setId('PAYPAL-ORDER-ID');

        $transformer = $this->createMock(PayPalCartTransformer::class);
        $transformer
            ->expects($this->once())
            ->method('convertToPayPalCart')
            ->with($cart, $context)
            ->willReturn($payPalCart);

        $paymentHandler = $this->createMock(PayPalPaymentHandler::class);
        $paymentHandler
            ->expects($this->once())
            ->method('pay')
            ->with($request, static::equalTo(new PaymentTransactionStruct('primary-order-transaction-id')), $context->getContext(), null)
            ->willReturn(null);

        $route = new CheckoutRoute(
            $orderRoute,
            $cartService,
            $orderResource,
            $paymentHandler,
            $transformer,
            new TestModeScope(),
        );

        $response = $route->checkout($token, $request, $context);
        $cart = $response->getCart();

        static::assertSame(PayPalCart::STATUS__COMPLETE, $cart->getStatus());

        static::assertNotNull($cart->getPaymentMethod());
        static::assertSame('PAYPAL-ORDER-ID', $cart->getPaymentMethod()->getToken());
    }

    public function testCheckoutOfATestOrderFetchesThePayPalOrderInTestMode(): void
    {
        $context = Generator::generateSalesChannelContext();
        $request = new Request(content: \json_encode(['payment_method' => ['token' => 'PAYPAL-ORDER-ID']], \JSON_THROW_ON_ERROR));

        $cartService = static::createStub(CartService::class);
        $cartService->method('getCart')->willReturn(Generator::createCart());

        $transaction = new OrderTransactionEntity();
        $transaction->setId('primary-order-transaction-id');

        $order = TestOrderFactory::createOrder();
        $order->setTransactions(new OrderTransactionCollection([$transaction]));

        // @deprecated tag:v11.0.0 - remove if condition with min-version of 6.7.1.0, keep content
        // @phpstan-ignore function.alreadyNarrowedType
        if (\method_exists($order, 'setPrimaryOrderTransactionId')) {
            $order->setPrimaryOrderTransactionId($transaction->getId());
        }

        $orderRoute = static::createStub(AbstractCartOrderRoute::class);
        $orderRoute->method('order')->willReturn(new CartOrderRouteResponse($order));

        $testModeScope = new TestModeScope();
        $payPalOrder = new Order();
        $payPalOrder->setId('PAYPAL-ORDER-ID');

        $orderResource = $this->createMock(OrderResource::class);
        $orderResource
            ->expects($this->once())
            ->method('get')
            ->willReturnCallback(static function () use ($testModeScope, $payPalOrder): Order {
                static::assertTrue($testModeScope->isActive(), 'The PayPal order of a test order must be fetched from the sandbox');

                return $payPalOrder;
            });

        $transformer = static::createStub(PayPalCartTransformer::class);
        $transformer->method('convertToPayPalCart')->willReturn(new PayPalCart());

        $route = new CheckoutRoute(
            $orderRoute,
            $cartService,
            $orderResource,
            static::createStub(PayPalPaymentHandler::class),
            $transformer,
            $testModeScope,
        );

        $route->checkout('CART-TOKEN', $request, $context);

        static::assertFalse($testModeScope->isActive());
    }

    public function testCheckoutWithRedirect(): void
    {
        $token = 'CART-TOKEN';

        $context = Generator::generateSalesChannelContext();
        $cart = Generator::createCart();

        $request = new Request(content: \json_encode(['payment_method' => ['token' => 'PAYPAL-ORDER-ID']], \JSON_THROW_ON_ERROR));

        $cartService = $this->createMock(CartService::class);
        $cartService
            ->expects($this->once())
            ->method('getCart')
            ->with('TOKEN')
            ->willReturn($cart);

        $transaction = new OrderTransactionEntity();
        $transaction->setId('primary-order-transaction-id');

        $order = new OrderEntity();
        $order->setTransactions(new OrderTransactionCollection([$transaction]));

        // @deprecated tag:v11.0.0 - remove if condition with min-version of 6.7.1.0, keep content
        // @phpstan-ignore function.alreadyNarrowedType
        if (\method_exists($order, 'setPrimaryOrderTransactionId')) {
            $order->setPrimaryOrderTransactionId($transaction->getId());
        }

        $orderResponse = new CartOrderRouteResponse($order);

        $orderRoute = $this->createMock(AbstractCartOrderRoute::class);
        $orderRoute
            ->expects($this->once())
            ->method('order')
            ->willReturn($orderResponse);

        $payPalOrder = new Order();
        $payPalOrder->setId('PAYPAL-ORDER-ID');

        $orderResource = $this->createMock(OrderResource::class);
        $orderResource
            ->expects($this->once())
            ->method('get')
            ->with('PAYPAL-ORDER-ID', $context->getSalesChannelId())
            ->willReturn($payPalOrder);

        $payPalCart = new PayPalCart();
        $payPalCart->setId('PAYPAL-ORDER-ID');

        $transformer = $this->createMock(PayPalCartTransformer::class);
        $transformer
            ->expects($this->once())
            ->method('convertToPayPalCart')
            ->with($cart, $context)
            ->willReturn($payPalCart);

        $redirect = new RedirectResponse('https://example.com/redirect-url');

        $paymentHandler = $this->createMock(PayPalPaymentHandler::class);
        $paymentHandler
            ->expects($this->once())
            ->method('pay')
            ->with($request, static::equalTo(new PaymentTransactionStruct('primary-order-transaction-id')), $context->getContext(), null)
            ->willReturn($redirect);

        $route = new CheckoutRoute(
            $orderRoute,
            $cartService,
            $orderResource,
            $paymentHandler,
            $transformer,
            new TestModeScope(),
        );

        $response = $route->checkout($token, $request, $context);
        $cart = $response->getCart();

        static::assertSame(PayPalCart::STATUS__INCOMPLETE, $cart->getStatus());
        static::assertSame(PayPalCart::VALIDATION_STATUS__INVALID, $cart->getValidationStatus());

        static::assertNotNull($cart->getPaymentMethod());
        static::assertSame('PAYPAL-ORDER-ID', $cart->getPaymentMethod()->getToken());
        static::assertSame('https://example.com/redirect-url', $cart->getPaymentMethod()->getApprovalUrl());
    }
}
