<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Integration\Checkout\Payment\ScheduledTask;

use Doctrine\DBAL\Connection;
use Monolog\Level;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Checkout\Cart\CartException;
use Shopware\Core\Checkout\Cart\Event\CheckoutOrderPlacedEvent;
use Shopware\Core\Checkout\Cart\SalesChannel\CartOrderRoute;
use Shopware\Core\Checkout\Cart\SalesChannel\CartService;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionStateHandler;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionStates;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Checkout\Order\SalesChannel\OrderService;
use Shopware\Core\Checkout\Payment\Cart\PaymentTransactionStruct;
use Shopware\Core\Checkout\Payment\PaymentProcessor;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\IntegrationTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Framework\Validation\DataBag\DataBag;
use Shopware\Core\Framework\Validation\DataBag\RequestDataBag;
use Shopware\Core\Framework\Validation\Exception\ConstraintViolationException;
use Shopware\Core\PlatformRequest;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextPersister;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextService;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextServiceParameters;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\System\StateMachine\StateMachineRegistry;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Shopware\Core\Test\TestDefaults;
use Shopware\PayPalSDK\Struct\ConstantsV2;
use Shopware\PayPalSDK\Struct\V2\Order;
use Swag\PayPal\Checkout\CheckoutException;
use Swag\PayPal\Checkout\Payment\PayPalPaymentHandler;
use Swag\PayPal\Checkout\Payment\ScheduledTask\PendingCartOrderTaskHandler;
use Swag\PayPal\Checkout\Payment\Service\CartOrderCompletionService;
use Swag\PayPal\Checkout\Payment\Service\OrderExecuteService;
use Swag\PayPal\Checkout\Payment\Service\OrderPatchService;
use Swag\PayPal\Checkout\Payment\Service\OrderTransactionService;
use Swag\PayPal\Checkout\Payment\Service\PendingCartOrderService;
use Swag\PayPal\Checkout\Payment\Service\TransactionDataService;
use Swag\PayPal\Checkout\Payment\Service\VaultTokenService;
use Swag\PayPal\Checkout\SalesChannel\PendingCartOrderRoute;
use Swag\PayPal\OrdersApi\Builder\PayPalOrderBuilder;
use Swag\PayPal\OrdersApi\Patch\OrderNumberPatchBuilder;
use Swag\PayPal\OrdersApi\Patch\PurchaseUnitPatchBuilder;
use Swag\PayPal\RestApi\V2\Resource\OrderResource;
use Swag\PayPal\Setting\Service\SettingsValidationService;
use Swag\PayPal\Test\Integration\Helper\FullCheckoutTrait;
use Swag\PayPal\Test\Integration\Helper\PaymentMethodTrait;
use Swag\PayPal\Test\Integration\Helper\ServicesTrait;
use Swag\PayPal\Test\Unit\_fixtures\RestApi\V2\CaptureOrderCapture;
use Swag\PayPal\Test\Unit\Util\Log\PayPalLogTrait;
use Swag\PayPal\Util\Log\Log;
use Swag\PayPal\Util\Log\LogCode;
use Swag\PayPal\Util\PaymentMethodUtil;
use Swag\PayPal\Util\PriceFormatter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Validator\ConstraintViolationList;

/**
 * @internal
 */
#[Package('checkout')]
class PendingCartOrderTest extends TestCase
{
    use FullCheckoutTrait;
    use IntegrationTestBehaviour;
    use PaymentMethodTrait;
    use PayPalLogTrait;
    use ServicesTrait;

    private const PAYPAL_ORDER_ID = 'PAYPALORDERID';
    private const NEWER_PAYPAL_ORDER_ID = 'NEWERPAYPALORDERID';

    private MockClock $clock;

    private PaymentProcessor&MockObject $paymentProcessor;

    private PendingCartOrderService $pendingCartOrderService;

    private SystemConfigService $systemConfig;

    /**
     * @var array<string, string> the status of the orders at PayPal
     */
    private array $paypalOrders = [self::PAYPAL_ORDER_ID => ConstantsV2::ORDER_APPROVED];

    protected function setUp(): void
    {
        $this->clock = new MockClock();
        $this->paymentProcessor = $this->createMock(PaymentProcessor::class);
        $this->systemConfig = $this->getContainer()->get(SystemConfigService::class);
        $this->pendingCartOrderService = new PendingCartOrderService(
            $this->getContainer()->get(Connection::class),
            $this->clock,
            $this->createPayPalLogger(),
            $this->systemConfig,
        );

        foreach (static::getDefaultConfigData() as $key => $value) {
            $this->systemConfig->set($key, $value);
        }
    }

    public function testPlacesOneOrderForAnApprovedPayPalOrder(): void
    {
        $context = $this->createPayPalContext();
        $cart = $this->addToCart($this->createProduct(), $context);
        $handler = $this->createHandler($cart->getPrice()->getTotalPrice());
        $this->pendingCartOrderService->remember(self::PAYPAL_ORDER_ID, $cart, new DataBag(['tos' => 'on', 'customerComment' => 'Please ring twice']), $context);

        $paidOrderIds = [];
        $this->paymentProcessor->method('pay')->willReturnCallback(static function (string $orderId) use (&$paidOrderIds): null {
            $paidOrderIds[] = $orderId;

            return null;
        });

        $handler->run();
        static::assertTrue($this->isRemembered(), 'too early for the first check');

        $this->clock->sleep(120);
        $handler->run();
        static::assertTrue($this->isRemembered(), 'approval seen for the first time');
        static::assertSame([], $this->getOrderIds($context));

        $this->clock->sleep(300);
        $handler->run();
        $handler->run();

        static::assertFalse($this->isRemembered());
        static::assertCount(1, $paidOrderIds);
        static::assertSame($paidOrderIds, $this->getOrderIds($context));

        $order = $this->getContainer()->get('order.repository')->search(new Criteria($paidOrderIds), Context::createDefaultContext())->getEntities()->first();
        static::assertInstanceOf(OrderEntity::class, $order);
        static::assertSame($cart->getPrice()->getTotalPrice(), $order->getAmountTotal());
        static::assertSame('Please ring twice', $order->getCustomerComment());
        static::assertCount(0, $this->getContainer()->get(CartService::class)->getCart($context->getToken(), $context, false)->getLineItems());
        $this->assertPayPalNotLogged(LogCode::CART_ORDER_CHECK_FAILED);
    }

    public function testBrowserGetsTheOrderTheTaskPlaced(): void
    {
        $context = $this->createPayPalContext();
        $cart = $this->addToCart($this->createProduct(), $context);
        $this->pendingCartOrderService->remember(self::PAYPAL_ORDER_ID, $cart, new DataBag(['tos' => 'on']), $context);
        $this->paymentProcessor->method('pay')->willReturnCallback(function (string $orderId) use ($context): null {
            $this->reserve($orderId, $context);

            return null;
        });
        $this->runTaskUntilCompletion($this->createHandler($cart->getPrice()->getTotalPrice()));
        $orderIds = $this->getOrderIds($context);
        static::assertCount(1, $orderIds);

        // the confirm page is still open, but the cart is gone
        $this->getContainer()->get(CartService::class)->reset();
        $data = ['tos' => 'on', 'paypalOrderId' => self::PAYPAL_ORDER_ID];
        $orderId = $this->getContainer()->get(OrderService::class)->createOrder(new RequestDataBag($data), $context);

        static::assertSame($orderIds, [$orderId]);
        static::assertSame($orderIds, $this->getOrderIds($context));
        // the storefront shows the finish page then
        static::assertNull($this->getContainer()->get(PaymentProcessor::class)->pay($orderId, new Request(request: $data), $context, '/finish', '/error'));
    }

    public function testPaysTheOrderWithThePaymentHandler(): void
    {
        $context = $this->createPayPalContext();
        $cart = $this->addToCart($this->createProduct(), $context);
        $this->pendingCartOrderService->remember(self::PAYPAL_ORDER_ID, $cart, new DataBag(['tos' => 'on']), $context);
        $this->payWithPaymentHandler($cart);

        $this->runTaskUntilCompletion($this->createHandler($cart->getPrice()->getTotalPrice()));

        static::assertFalse($this->isRemembered());
        $orderIds = $this->getOrderIds($context);
        static::assertCount(1, $orderIds);
        static::assertSame(OrderTransactionStates::STATE_PAID, $this->getTransactionState($orderIds[0]));
        static::assertNotNull($this->getContainer()->get(OrderTransactionService::class)->getTransactionId(self::PAYPAL_ORDER_ID));
        $this->assertPayPalLogged(LogCode::CART_ORDER_COMPLETED, Level::Info, [Log::ORDER_ID => $orderIds[0]]);
    }

    #[DataProvider('failureAfterStoringProvider')]
    public function testBrowserPlacesNoSecondOrderIfTheTaskFailedRightAfterStoringTheOrder(\Throwable $exception): void
    {
        $context = $this->createPayPalContext();
        $cart = $this->addToCart($this->createProduct(), $context);
        $this->pendingCartOrderService->remember(self::PAYPAL_ORDER_ID, $cart, new DataBag(['tos' => 'on']), $context);
        $this->paymentProcessor->expects($this->never())->method('pay');
        $this->addEventListener($this->getContainer()->get('event_dispatcher'), CheckoutOrderPlacedEvent::class, static function () use ($exception): never {
            throw $exception;
        });

        $this->runTaskUntilCompletion($this->createHandler($cart->getPrice()->getTotalPrice()));

        $this->assertLateBrowserPlacesNoSecondOrder($cart, $context);
    }

    public static function failureAfterStoringProvider(): \Generator
    {
        yield 'any failure' => [new \RuntimeException('listener failed')];
        // core refuses to place an order with the same exceptions, but before it stores the order
        yield 'validation of another plugin' => [new ConstraintViolationException(new ConstraintViolationList(), [])];
        yield 'cart another plugin misses' => [CartException::tokenNotFound('token')];
    }

    public function testBrowserPlacesNoSecondOrderIfThePaymentFailedBeforeItStarted(): void
    {
        $context = $this->createPayPalContext();
        $cart = $this->addToCart($this->createProduct(), $context);
        $this->pendingCartOrderService->remember(self::PAYPAL_ORDER_ID, $cart, new DataBag(['tos' => 'on']), $context);
        $this->paymentProcessor->expects($this->once())->method('pay')->willThrowException(new \RuntimeException('no PayPal order reserved yet'));

        $this->runTaskUntilCompletion($this->createHandler($cart->getPrice()->getTotalPrice()));

        // the browser loaded its cart before the task placed the order
        $this->assertLateBrowserPlacesNoSecondOrder($cart, $context);
    }

    public function testNewerPayPalOrderTheBuyerAbandonedDoesNotBlockTheApprovedOne(): void
    {
        [$context, $handler] = $this->prepareTwoPayPalOrders(ConstantsV2::ORDER_CREATED);

        $this->runTaskUntilCompletion($handler);

        static::assertCount(1, $this->getOrderIds($context));
        static::assertFalse($this->isRemembered());
        static::assertTrue($this->isRemembered(self::NEWER_PAYPAL_ORDER_ID));
        $this->assertPayPalLogged(LogCode::CART_ORDER_COMPLETED, Level::Info, [Log::PAYPAL_ORDER_ID => self::PAYPAL_ORDER_ID]);
    }

    public function testWaitsForANewPaymentOfTheSameCart(): void
    {
        [$context, $handler] = $this->prepareTwoPayPalOrders(ConstantsV2::ORDER_CREATED, 400);

        $this->clock->sleep(20);
        $handler->run();
        static::assertSame([], $this->getOrderIds($context));
        static::assertTrue($this->isRemembered());

        $this->clock->sleep(300);
        $handler->run();
        static::assertCount(1, $this->getOrderIds($context));
        $this->assertPayPalLogged(LogCode::CART_ORDER_COMPLETED, Level::Info, [Log::PAYPAL_ORDER_ID => self::PAYPAL_ORDER_ID]);
    }

    public function testCompletesOnlyTheNewestOfTwoApprovedPayPalOrders(): void
    {
        // the approval of the older one is seen first, so it is due first
        [$context, $handler] = $this->prepareTwoPayPalOrders(ConstantsV2::ORDER_APPROVED, 121);

        $this->runTaskUntilCompletion($handler);
        static::assertTrue($this->isRemembered());
        static::assertFalse($this->isRemembered(self::NEWER_PAYPAL_ORDER_ID));
        $this->assertPayPalLogged(LogCode::CART_ORDER_COMPLETED, Level::Info, [Log::PAYPAL_ORDER_ID => self::NEWER_PAYPAL_ORDER_ID]);

        $this->clock->sleep(300);
        $handler->run();
        static::assertFalse($this->isRemembered());
        static::assertCount(1, $this->getOrderIds($context));
        $this->assertPayPalLogged(LogCode::CART_ORDER_COMPLETION_REFUSED, Level::Warning, [Log::PAYPAL_ORDER_ID => self::PAYPAL_ORDER_ID]);
    }

    /**
     * With the admin worker the current request is the one of a user of the administration
     */
    public function testTokenOfTheBuyerDoesNotGetIntoTheCurrentRequest(): void
    {
        $context = $this->createPayPalContext();
        $cart = $this->addToCart($this->createProduct(), $context);
        $this->pendingCartOrderService->remember(self::PAYPAL_ORDER_ID, $cart, new DataBag(['tos' => 'on']), $context);
        $handler = $this->createHandler($cart->getPrice()->getTotalPrice());

        $request = new Request();
        $requestStack = $this->getContainer()->get('request_stack');
        static::assertInstanceOf(RequestStack::class, $requestStack);
        $requestStack->push($request);

        try {
            $this->runTaskUntilCompletion($handler);
        } finally {
            $requestStack->pop();
        }

        static::assertCount(1, $this->getOrderIds($context));
        static::assertFalse($request->headers->has(PlatformRequest::HEADER_CONTEXT_TOKEN));
        static::assertFalse($request->attributes->has(PlatformRequest::ATTRIBUTE_SALES_CHANNEL_CONTEXT_OBJECT));
    }

    public function testCustomerCannotGetTheOrderOfAnotherCustomer(): void
    {
        $context = $this->createPayPalContext();
        $orderId = $this->placeNewOrder($this->addToCart($this->createProduct(), $context), $context);
        $this->reserve($orderId, $context);
        $otherContext = $this->createPayPalContext();

        $this->expectExceptionObject(CheckoutException::paypalOrderInProgress());
        $this->getContainer()->get(CartOrderRoute::class)->order(
            $this->addToCart($this->createProduct(), $otherContext),
            $otherContext,
            new RequestDataBag(['paypalOrderId' => self::PAYPAL_ORDER_ID]),
        );
    }

    public function testTaskLeavesPayPalOrderToTheBrowserThatTookIt(): void
    {
        $context = $this->createPayPalContext();
        $cart = $this->addToCart($this->createProduct(), $context);
        $this->pendingCartOrderService->remember(self::PAYPAL_ORDER_ID, $cart, new DataBag(), $context);

        $this->getContainer()->get(CartService::class)->reset();
        $this->getContainer()->get(CartOrderRoute::class)->order($cart, $context, new RequestDataBag(['paypalOrderId' => self::PAYPAL_ORDER_ID]));

        static::assertFalse($this->isRemembered());
        static::assertCount(1, $this->getOrderIds($context));
    }

    public function testPlacesNoOrderIfTheCustomerOrderedInTheMeantime(): void
    {
        $context = $this->createPayPalContext();
        $productId = $this->createProduct();
        $cart = $this->addToCart($productId, $context);
        $this->pendingCartOrderService->remember(self::PAYPAL_ORDER_ID, $cart, new DataBag(), $context);

        $existingOrderId = $this->placeNewOrder($cart, $context);
        $cart = $this->addToCart($productId, $context);
        $this->rememberHash($cart);

        $this->assertRefused('the customer placed an order in the meantime', $cart);
        static::assertSame([$existingOrderId], $this->getOrderIds($context));
    }

    public function testPlacesNoOrderIfTheBuyerOrderedInTheMeantimeAsAnotherCustomer(): void
    {
        $context = $this->createPayPalContext();
        $productId = $this->createProduct();
        $cart = $this->addToCart($productId, $context);
        $this->pendingCartOrderService->remember(self::PAYPAL_ORDER_ID, $cart, new DataBag(), $context);

        $guestContext = $this->createPayPalContext();
        $orderId = $this->placeNewOrder($this->addToCart($productId, $guestContext), $guestContext);
        $this->getContainer()->get(Connection::class)->update(
            'order_customer',
            ['email' => $context->getCustomer()?->getEmail()],
            ['order_id' => Uuid::fromHexToBytes($orderId)],
        );

        $this->assertRefused('the customer placed an order in the meantime', $cart);
        static::assertSame([], $this->getOrderIds($context));
    }

    public function testPlacesNoOrderForAnotherProductWithTheSamePrice(): void
    {
        $context = $this->createPayPalContext();
        $cart = $this->addToCart($this->createProduct(), $context);
        $total = $cart->getPrice()->getTotalPrice();
        $this->pendingCartOrderService->remember(self::PAYPAL_ORDER_ID, $cart, new DataBag(), $context);

        $cartService = $this->getContainer()->get(CartService::class);
        $cartService->remove($cart, (string) $cart->getLineItems()->first()?->getId(), $context);
        $cart = $this->addToCart($this->createProduct(), $context);
        static::assertCount(1, $cart->getLineItems());
        static::assertSame($total, $cart->getPrice()->getTotalPrice());

        $this->assertRefused('the cart was changed', $cart);
        static::assertSame([], $this->getOrderIds($context));
    }

    #[DataProvider('addressChangeProvider')]
    public function testPlacesNoOrderIfTheAddressWasChanged(string $option): void
    {
        $context = $this->createPayPalContext();
        $cart = $this->addToCart($this->createProduct(), $context);
        $this->pendingCartOrderService->remember(self::PAYPAL_ORDER_ID, $cart, new DataBag(['tos' => 'on']), $context);

        $address = $context->getCustomer()?->getActiveShippingAddress();
        static::assertNotNull($address);
        $addressId = $option === '' ? $address->getId() : Uuid::randomHex();
        $this->getContainer()->get('customer_address.repository')->upsert([[
            'id' => $addressId,
            'customerId' => $context->getCustomerId(),
            'firstName' => $address->getFirstName(),
            'lastName' => $address->getLastName(),
            'street' => 'Another Alley 1',
            'zipcode' => $address->getZipcode(),
            'city' => $address->getCity(),
            'countryId' => $address->getCountryId(),
        ]], $context->getContext());
        if ($option !== '') {
            $this->getContainer()->get(SalesChannelContextPersister::class)->save(
                $context->getToken(),
                [$option => $addressId],
                TestDefaults::SALES_CHANNEL,
                $context->getCustomerId(),
            );
        }

        $this->assertRefused('the address was changed', $cart);
        static::assertSame([], $this->getOrderIds($context));
    }

    public static function addressChangeProvider(): \Generator
    {
        yield 'other shipping address' => [SalesChannelContextService::SHIPPING_ADDRESS_ID];
        yield 'other billing address' => [SalesChannelContextService::BILLING_ADDRESS_ID];
        yield 'same address edited' => [''];
    }

    public function testPlacesNoOrderIfTheTermsWereNotAccepted(): void
    {
        $this->systemConfig->set('core.cart.showTosCheckbox', true);
        $context = $this->createPayPalContext();
        $cart = $this->addToCart($this->createProduct(), $context);
        $this->pendingCartOrderService->remember(self::PAYPAL_ORDER_ID, $cart, new DataBag(), $context);

        $this->assertRefused('the confirm page was not filled in completely', $cart);
        static::assertSame([], $this->getOrderIds($context));
    }

    private function assertRefused(string $reason, Cart $cart): void
    {
        $this->paymentProcessor->expects($this->never())->method('pay');

        $this->runTaskUntilCompletion($this->createHandler($cart->getPrice()->getTotalPrice()));

        static::assertFalse($this->isRemembered());
        static::assertSame($reason, $this->getPayPalLogContexts(LogCode::CART_ORDER_COMPLETION_REFUSED)[0][Log::REASON] ?? null);
    }

    private function assertLateBrowserPlacesNoSecondOrder(Cart $cart, SalesChannelContext $context): void
    {
        $orderIds = $this->getOrderIds($context);
        static::assertCount(1, $orderIds);
        static::assertTrue($this->isRemembered());
        $this->assertPayPalLogged(LogCode::CART_ORDER_COMPLETION_FAILED, Level::Error);

        $route = new PendingCartOrderRoute(
            $this->getContainer()->get(CartOrderRoute::class),
            $this->pendingCartOrderService,
            $this->getContainer()->get(OrderTransactionService::class),
            $this->getContainer()->get('order.repository'),
            $this->clock,
            $this->createPayPalLogger(),
        );

        try {
            $route->order($cart, $context, new RequestDataBag(['tos' => 'on', 'paypalOrderId' => self::PAYPAL_ORDER_ID]));
            static::fail('Expected an exception');
        } catch (CartException $e) {
            static::assertSame(CheckoutException::PAYPAL_ORDER_IN_PROGRESS, $e->getErrorCode());
        }

        static::assertSame($orderIds, $this->getOrderIds($context));
    }

    /**
     * @return array{SalesChannelContext, PendingCartOrderTaskHandler}
     */
    private function prepareTwoPayPalOrders(string $newerStatus, int $secondsBetween = 1): array
    {
        $context = $this->createPayPalContext();
        $cart = $this->addToCart($this->createProduct(), $context);
        $handler = $this->createHandler($cart->getPrice()->getTotalPrice());
        $confirmForm = new DataBag(['tos' => 'on']);
        $this->paypalOrders[self::NEWER_PAYPAL_ORDER_ID] = $newerStatus;

        $this->pendingCartOrderService->remember(self::PAYPAL_ORDER_ID, $cart, $confirmForm, $context);
        if ($secondsBetween > 120) {
            $this->clock->sleep(120);
            $handler->run();
            $secondsBetween -= 120;
        }
        $this->clock->sleep($secondsBetween);
        $this->pendingCartOrderService->remember(self::NEWER_PAYPAL_ORDER_ID, $cart, $confirmForm, $context);

        return [$context, $handler];
    }

    /**
     * Lets the mocked payment processor call the real payment handler, only the PayPal API is mocked
     */
    private function payWithPaymentHandler(Cart $cart): void
    {
        $container = $this->getContainer();

        $orderResource = $this->createMock(OrderResource::class);
        $orderResource->method('get')->willReturn($this->createPayPalOrder(self::PAYPAL_ORDER_ID, $cart->getPrice()->getTotalPrice()));
        $orderResource
            ->expects($this->once())
            ->method('capture')
            ->with(self::PAYPAL_ORDER_ID)
            ->willReturn((new Order())->assign([...CaptureOrderCapture::get(), 'id' => self::PAYPAL_ORDER_ID]));

        $handler = new PayPalPaymentHandler(
            $container->get(SettingsValidationService::class),
            $container->get(StateMachineRegistry::class),
            new OrderExecuteService(
                $orderResource,
                $container->get(OrderTransactionStateHandler::class),
                $container->get(OrderNumberPatchBuilder::class),
                $this->createPayPalLogger(),
            ),
            new OrderPatchService($this->systemConfig, $container->get(PurchaseUnitPatchBuilder::class), $orderResource),
            $container->get(TransactionDataService::class),
            $orderResource,
            $container->get(VaultTokenService::class),
            $container->get('order_transaction.repository'),
            $this->createPayPalLogger(),
            $container->get(PayPalOrderBuilder::class),
        );

        $this->paymentProcessor->expects($this->once())->method('pay')->willReturnCallback(
            fn (string $orderId, Request $request, SalesChannelContext $context) => $handler->pay(
                $request,
                new PaymentTransactionStruct($this->getOrderTransactionId($orderId)),
                $context->getContext(),
                null,
            ),
        );
    }

    private function runTaskUntilCompletion(PendingCartOrderTaskHandler $handler): void
    {
        $this->clock->sleep(120);
        $handler->run();
        $this->clock->sleep(300);
        $handler->run();
    }

    /**
     * Starts the payment as the payment handler does
     */
    private function reserve(string $orderId, SalesChannelContext $context): void
    {
        $transactionId = $this->getOrderTransactionId($orderId);
        $this->getContainer()->get(OrderTransactionStateHandler::class)->processUnconfirmed($transactionId, $context->getContext());
        $this->getContainer()->get(OrderTransactionService::class)->reserve(self::PAYPAL_ORDER_ID, $transactionId);
    }

    private function getOrderTransactionId(string $orderId): string
    {
        $transactionId = $this->getContainer()->get('order_transaction.repository')
            ->searchIds((new Criteria())->addFilter(new EqualsFilter('orderId', $orderId)), Context::createDefaultContext())
            ->firstId();
        static::assertNotNull($transactionId);

        return $transactionId;
    }

    private function getTransactionState(string $orderId): ?string
    {
        $criteria = (new Criteria([$this->getOrderTransactionId($orderId)]))->addAssociation('stateMachineState');
        $transaction = $this->getContainer()->get('order_transaction.repository')->search($criteria, Context::createDefaultContext())->getEntities()->first();
        static::assertInstanceOf(OrderTransactionEntity::class, $transaction);

        return $transaction->getStateMachineState()?->getTechnicalName();
    }

    /**
     * Places the order as in another request, where the cart isn't cached from before it had items
     */
    private function placeNewOrder(Cart $cart, SalesChannelContext $context): string
    {
        $this->getContainer()->get(CartService::class)->reset();
        $orderId = $this->placeOrder($cart, $context)->getId();
        $this->getContainer()->get(CartService::class)->reset();

        return $orderId;
    }

    private function rememberHash(Cart $cart): void
    {
        $this->getContainer()->get(Connection::class)->update(
            'swag_paypal_pending_cart_order',
            ['cart_hash' => $cart->getHash()],
            ['paypal_order_id' => self::PAYPAL_ORDER_ID],
        );
    }

    private function createPayPalContext(): SalesChannelContext
    {
        $paymentMethodId = $this->getContainer()->get(PaymentMethodUtil::class)->getPayPalPaymentMethodId(Context::createDefaultContext());
        static::assertNotNull($paymentMethodId);
        $this->addPaymentMethodToDefaultsSalesChannel($paymentMethodId);

        $context = $this->registerUser();
        $this->getContainer()->get(SalesChannelContextPersister::class)->save(
            $context->getToken(),
            [SalesChannelContextService::PAYMENT_METHOD_ID => $paymentMethodId],
            TestDefaults::SALES_CHANNEL,
            $context->getCustomerId(),
        );

        return $this->getContainer()->get(SalesChannelContextService::class)->get(
            new SalesChannelContextServiceParameters(TestDefaults::SALES_CHANNEL, $context->getToken()),
        );
    }

    private function createHandler(float $approvedAmount): PendingCartOrderTaskHandler
    {
        $orderResource = static::createStub(OrderResource::class);
        $orderResource->method('get')->willReturnCallback(fn (string $paypalOrderId): Order => $this->createPayPalOrder($paypalOrderId, $approvedAmount));

        return new PendingCartOrderTaskHandler(
            $this->getContainer()->get('scheduled_task.repository'),
            $this->createPayPalLogger(),
            $this->pendingCartOrderService,
            $this->getContainer()->get(OrderTransactionService::class),
            $orderResource,
            new CartOrderCompletionService(
                $this->pendingCartOrderService,
                $this->getContainer()->get(SalesChannelContextService::class),
                $this->getContainer()->get(CartService::class),
                $this->getContainer()->get(OrderService::class),
                $this->paymentProcessor,
                $this->getContainer()->get(OrderTransactionService::class),
                $this->getContainer()->get(OrderTransactionStateHandler::class),
                $this->getContainer()->get('order.repository'),
                new PriceFormatter(),
                $this->getContainer()->get('request_stack'),
                $this->createPayPalLogger(),
            ),
            $this->clock,
        );
    }

    private function createPayPalOrder(string $paypalOrderId, float $amount): Order
    {
        return (new Order())->assign([
            'id' => $paypalOrderId,
            'intent' => ConstantsV2::INTENT_CAPTURE,
            'status' => $this->paypalOrders[$paypalOrderId],
            'purchaseUnits' => [['amount' => ['value' => (new PriceFormatter())->formatPrice($amount), 'currencyCode' => 'EUR']]],
        ]);
    }

    private function isRemembered(string $paypalOrderId = self::PAYPAL_ORDER_ID): bool
    {
        return (bool) $this->getContainer()->get(Connection::class)->fetchOne(
            'SELECT 1 FROM `swag_paypal_pending_cart_order` WHERE `paypal_order_id` = :paypalOrderId',
            ['paypalOrderId' => $paypalOrderId],
        );
    }

    /**
     * @return list<string>
     */
    private function getOrderIds(SalesChannelContext $context): array
    {
        $criteria = (new Criteria())->addFilter(new EqualsFilter('orderCustomer.customerId', $context->getCustomerId()));

        /** @var list<string> $ids */
        $ids = $this->getContainer()->get('order.repository')->searchIds($criteria, Context::createDefaultContext())->getIds();

        return $ids;
    }
}
