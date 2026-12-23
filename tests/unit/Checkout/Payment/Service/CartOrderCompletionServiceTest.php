<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Unit\Checkout\Payment\Service;

use Monolog\Level;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Checkout\Cart\CartException;
use Shopware\Core\Checkout\Cart\Error\ErrorCollection;
use Shopware\Core\Checkout\Cart\Error\GenericCartError;
use Shopware\Core\Checkout\Cart\LineItem\LineItem;
use Shopware\Core\Checkout\Cart\LineItem\LineItemCollection;
use Shopware\Core\Checkout\Cart\Price\Struct\CartPrice;
use Shopware\Core\Checkout\Cart\SalesChannel\CartService;
use Shopware\Core\Checkout\Cart\Tax\Struct\CalculatedTaxCollection;
use Shopware\Core\Checkout\Cart\Tax\Struct\TaxRuleCollection;
use Shopware\Core\Checkout\Customer\Aggregate\CustomerAddress\CustomerAddressEntity;
use Shopware\Core\Checkout\Customer\CustomerEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionStateHandler;
use Shopware\Core\Checkout\Order\OrderCollection;
use Shopware\Core\Checkout\Order\OrderDefinition;
use Shopware\Core\Checkout\Order\SalesChannel\OrderService;
use Shopware\Core\Checkout\Payment\PaymentMethodEntity;
use Shopware\Core\Checkout\Payment\PaymentProcessor;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\MultiFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\RangeFilter;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Validation\DataBag\DataBag;
use Shopware\Core\Framework\Validation\Exception\ConstraintViolationException;
use Shopware\Core\PlatformRequest;
use Shopware\Core\System\Currency\CurrencyEntity;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextService;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextServiceParameters;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\Test\Generator;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;
use Shopware\PayPalSDK\Struct\V2\Order;
use Swag\PayPal\Checkout\Payment\Service\CartOrderCompletionService;
use Swag\PayPal\Checkout\Payment\Service\OrderTransactionService;
use Swag\PayPal\Checkout\Payment\Service\PendingCartOrderService;
use Swag\PayPal\Test\Unit\Checkout\Payment\_fixtures\PendingCartOrderFixture;
use Swag\PayPal\Test\Unit\Util\Log\PayPalLogTrait;
use Swag\PayPal\Util\Log\Log;
use Swag\PayPal\Util\Log\LogCode;
use Swag\PayPal\Util\PriceFormatter;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(CartOrderCompletionService::class)]
class CartOrderCompletionServiceTest extends TestCase
{
    use PayPalLogTrait;

    private const ORDER_ID = 'shopware-order-id';
    private const CUSTOMER_EMAIL = 'buyer@example.com';

    private PendingCartOrderService&MockObject $pendingCartOrderService;

    private SalesChannelContextService&MockObject $salesChannelContextService;

    private CartService&MockObject $cartService;

    private OrderService&MockObject $orderService;

    private PaymentProcessor&MockObject $paymentProcessor;

    private OrderTransactionService&MockObject $orderTransactionService;

    private OrderTransactionStateHandler&MockObject $transactionStateHandler;

    /**
     * @var StaticEntityRepository<OrderCollection>
     */
    private StaticEntityRepository $orderRepository;

    private RequestStack $requestStack;

    private CartOrderCompletionService $service;

    protected function setUp(): void
    {
        $this->pendingCartOrderService = $this->createMock(PendingCartOrderService::class);
        $this->salesChannelContextService = $this->createMock(SalesChannelContextService::class);
        $this->cartService = $this->createMock(CartService::class);
        $this->orderService = $this->createMock(OrderService::class);
        $this->paymentProcessor = $this->createMock(PaymentProcessor::class);
        $this->orderTransactionService = $this->createMock(OrderTransactionService::class);
        $this->transactionStateHandler = $this->createMock(OrderTransactionStateHandler::class);
        /** @var StaticEntityRepository<OrderCollection> $orderRepository */
        $orderRepository = new StaticEntityRepository([], new OrderDefinition());
        $this->orderRepository = $orderRepository;

        $this->requestStack = new RequestStack();

        $this->service = new CartOrderCompletionService(
            $this->pendingCartOrderService,
            $this->salesChannelContextService,
            $this->cartService,
            $this->orderService,
            $this->paymentProcessor,
            $this->orderTransactionService,
            $this->transactionStateHandler,
            $this->orderRepository,
            new PriceFormatter(),
            $this->requestStack,
            $this->createPayPalLogger(),
        );
    }

    public function testPlacesAndPaysTheOrderOnceItIsClaimed(): void
    {
        $context = $this->createContext();
        $cart = $this->createCart();
        $steps = [];

        $this->pendingCartOrderService
            ->expects($this->once())
            ->method('claim')
            ->with(PendingCartOrderFixture::PAYPAL_ORDER_ID)
            ->willReturnCallback(static function () use (&$steps): bool {
                $steps[] = 'claim';

                return true;
            });
        $this->salesChannelContextService
            ->expects($this->once())
            ->method('get')
            ->willReturnCallback(static function (SalesChannelContextServiceParameters $parameters) use ($context, &$steps): SalesChannelContext {
                $steps[] = 'load context';
                static::assertSame(PendingCartOrderFixture::SALES_CHANNEL_ID, $parameters->getSalesChannelId());
                static::assertSame(PendingCartOrderFixture::CONTEXT_TOKEN, $parameters->getToken());
                static::assertSame(PendingCartOrderFixture::LANGUAGE_ID, $parameters->getLanguageId());
                static::assertSame(PendingCartOrderFixture::CURRENCY_ID, $parameters->getCurrencyId());
                static::assertSame(PendingCartOrderFixture::DOMAIN_ID, $parameters->getDomainId());
                // the stored customer must not be forced onto the session, it is what the session is checked against
                static::assertNull($parameters->getCustomerId());

                return $context;
            });
        $this->cartService
            ->method('getCart')
            ->willReturnCallback(static function (string $token, SalesChannelContext $usedContext, bool $caching = true, bool $taxed = false) use ($context, $cart, &$steps): Cart {
                static::assertSame($context->getToken(), $token);
                static::assertSame($context, $usedContext);
                static::assertFalse($caching);
                $steps[] = $taxed ? 'load taxed cart' : 'load cart';

                return $cart;
            });

        $this->orderRepository->addSearch(static function (Criteria $criteria): array {
            static::assertEquals([
                new MultiFilter(MultiFilter::CONNECTION_OR, [
                    new EqualsFilter('orderCustomer.customerId', PendingCartOrderFixture::CUSTOMER_ID),
                    new MultiFilter(MultiFilter::CONNECTION_AND, [
                        new EqualsFilter('salesChannelId', PendingCartOrderFixture::SALES_CHANNEL_ID),
                        new EqualsFilter('orderCustomer.email', self::CUSTOMER_EMAIL),
                    ]),
                ]),
                new RangeFilter('createdAt', [RangeFilter::GTE => PendingCartOrderFixture::CREATED_AT]),
            ], $criteria->getFilters());

            return [];
        });

        $expectedData = [
            'tos' => 'on',
            'customerComment' => 'Please ring twice',
            'paypalOrderId' => PendingCartOrderFixture::PAYPAL_ORDER_ID,
            'hash' => PendingCartOrderFixture::CART_HASH,
        ];
        $this->orderService
            ->expects($this->once())
            ->method('createOrder')
            ->willReturnCallback(static function (DataBag $data, SalesChannelContext $usedContext) use ($context, $expectedData, &$steps): string {
                static::assertSame($expectedData, $data->all());
                static::assertSame($context, $usedContext);
                static::assertTrue($usedContext->hasState(CartOrderCompletionService::STATE));
                $steps[] = 'order';

                return self::ORDER_ID;
            });
        $this->paymentProcessor
            ->expects($this->once())
            ->method('pay')
            ->willReturnCallback(static function (string $orderId, Request $request, SalesChannelContext $usedContext) use ($context, $expectedData, &$steps): null {
                static::assertSame(self::ORDER_ID, $orderId);
                static::assertSame($expectedData, $request->request->all());
                static::assertSame($context, $usedContext);
                $steps[] = 'pay';

                return null;
            });
        $this->pendingCartOrderService
            ->expects($this->once())
            ->method('release')
            ->with(PendingCartOrderFixture::PAYPAL_ORDER_ID)
            ->willReturnCallback(static function () use (&$steps): void {
                $steps[] = 'release';
            });
        $this->transactionStateHandler->expects($this->never())->method('fail');

        $this->service->complete(PendingCartOrderFixture::get(), $this->createPayPalOrder());

        static::assertSame(['claim', 'load context', 'load taxed cart', 'load cart', 'order', 'pay', 'release'], $steps);
        $this->assertPayPalLogged(LogCode::CART_ORDER_COMPLETED, Level::Info, [
            Log::PAYPAL_ORDER_ID => PendingCartOrderFixture::PAYPAL_ORDER_ID,
            Log::ORDER_ID => self::ORDER_ID,
        ]);
    }

    public function testDoesNothingIfThePayPalOrderCannotBeClaimed(): void
    {
        $this->pendingCartOrderService->expects($this->once())->method('claim')->willReturn(false);

        $this->pendingCartOrderService->expects($this->never())->method('release');
        $this->salesChannelContextService->expects($this->never())->method('get');
        $this->cartService->expects($this->never())->method('getCart');
        $this->orderService->expects($this->never())->method('createOrder');

        $this->service->complete(PendingCartOrderFixture::get(), $this->createPayPalOrder());

        static::assertSame([], $this->getPayPalLogRecords());
    }

    /**
     * @param list<string> $newerOrderIds
     */
    #[DataProvider('refusalProvider')]
    public function testRefusesToPlaceAnOrder(
        string $reason,
        ?string $customerId = PendingCartOrderFixture::CUSTOMER_ID,
        string $paymentMethodId = PendingCartOrderFixture::PAYMENT_METHOD_ID,
        bool $hasLineItems = true,
        bool $hasBlockingError = false,
        ?string $cartHash = PendingCartOrderFixture::CART_HASH,
        float $cartTotal = 31.59,
        string $cartCurrency = 'EUR',
        string $rememberedHash = PendingCartOrderFixture::CART_HASH,
        array $newerOrderIds = [],
        ?string $shippingAddressHash = PendingCartOrderFixture::SHIPPING_ADDRESS_HASH,
        ?string $billingAddressHash = PendingCartOrderFixture::BILLING_ADDRESS_HASH,
        ?string $rememberedAddressHash = null,
    ): void {
        $this->prepare(
            $this->createContext($customerId, $paymentMethodId, $cartCurrency, $shippingAddressHash, $billingAddressHash),
            $this->createCart($hasLineItems, $hasBlockingError, $cartTotal, $cartHash),
            $newerOrderIds,
        );

        $this->pendingCartOrderService->expects($this->once())->method('release');
        $this->orderService->expects($this->never())->method('createOrder');
        $this->paymentProcessor->expects($this->never())->method('pay');

        $pendingOrder = [...PendingCartOrderFixture::get(), 'cartHash' => $rememberedHash];
        $pendingOrder['addressHash'] = $rememberedAddressHash ?? $pendingOrder['addressHash'];
        $this->service->complete($pendingOrder, $this->createPayPalOrder());

        $this->assertPayPalLogged(LogCode::CART_ORDER_COMPLETION_REFUSED, Level::Warning, [
            Log::PAYPAL_ORDER_ID => PendingCartOrderFixture::PAYPAL_ORDER_ID,
            Log::REASON => $reason,
        ]);
    }

    public static function refusalProvider(): \Generator
    {
        yield 'session expired or logged out' => ['reason' => 'the session no longer belongs to the customer', 'customerId' => null];
        yield 'session of another customer' => ['reason' => 'the session no longer belongs to the customer', 'customerId' => 'another-customer'];
        yield 'other payment method' => ['reason' => 'the payment method was changed', 'paymentMethodId' => 'another-payment-method'];
        yield 'other shipping address' => ['reason' => 'the address was changed', 'shippingAddressHash' => 'another-hash'];
        yield 'other billing address' => ['reason' => 'the address was changed', 'billingAddressHash' => 'another-hash'];
        yield 'no address hash' => ['reason' => 'the address was changed', 'shippingAddressHash' => null, 'billingAddressHash' => null, 'rememberedAddressHash' => ''];
        yield 'empty cart' => ['reason' => 'the cart is empty', 'hasLineItems' => false];
        yield 'blocking cart error' => ['reason' => 'the cart has errors', 'hasBlockingError' => true];
        yield 'changed cart with the same total' => ['reason' => 'the cart was changed', 'cartHash' => 'another-hash'];
        yield 'cart without a hash' => ['reason' => 'the cart was changed', 'cartHash' => null];
        yield 'no remembered hash' => ['reason' => 'the cart was changed', 'cartHash' => '', 'rememberedHash' => ''];
        yield 'higher cart total' => ['reason' => 'the cart total differs from the approved amount', 'cartTotal' => 31.60];
        yield 'lower cart total' => ['reason' => 'the cart total differs from the approved amount', 'cartTotal' => 31.58];
        yield 'other currency' => ['reason' => 'the cart total differs from the approved amount', 'cartCurrency' => 'USD'];
        yield 'newer order' => ['reason' => 'the customer placed an order in the meantime', 'newerOrderIds' => ['newer-order-id']];
    }

    #[DataProvider('refusedByCoreProvider')]
    public function testRefusalOfCoreIsNoFailure(\Throwable $exception, string $reason, Level $level): void
    {
        $this->prepare($this->createContext(), $this->createCart());
        // no order was stored
        $this->orderRepository->addSearch([]);
        $this->orderService->expects($this->once())->method('createOrder')->willThrowException($exception);

        $this->pendingCartOrderService->expects($this->once())->method('release');
        $this->paymentProcessor->expects($this->never())->method('pay');

        $this->service->complete(PendingCartOrderFixture::get(), $this->createPayPalOrder());

        $this->assertPayPalLogged(LogCode::CART_ORDER_COMPLETION_REFUSED, $level, [Log::REASON => $reason]);
        $this->assertPayPalNotLogged(LogCode::CART_ORDER_COMPLETION_FAILED);
    }

    public function testRefusalAfterTheOrderIsStoredIsAFailure(): void
    {
        $this->prepare($this->createContext(), $this->createCart());
        // a subscriber of another plugin threw the exception, after core stored the order
        $this->orderRepository->addSearch([self::ORDER_ID]);
        $this->orderService->expects($this->once())->method('createOrder')->willThrowException(new ConstraintViolationException(new ConstraintViolationList(), []));

        // a late browser would place another order
        $this->pendingCartOrderService->expects($this->never())->method('release');
        $this->paymentProcessor->expects($this->never())->method('pay');

        $this->service->complete(PendingCartOrderFixture::get(), $this->createPayPalOrder());

        $this->assertPayPalLogged(LogCode::CART_ORDER_COMPLETION_FAILED, Level::Error, [Log::PAYPAL_ORDER_ID => PendingCartOrderFixture::PAYPAL_ORDER_ID]);
        $this->assertPayPalNotLogged(LogCode::CART_ORDER_COMPLETION_REFUSED);
    }

    public static function refusedByCoreProvider(): \Generator
    {
        yield 'terms not accepted' => [
            new ConstraintViolationException(new ConstraintViolationList([new ConstraintViolation('blank', null, [], null, '/tos', null)]), []),
            'the confirm page was not filled in completely',
            Level::Warning,
        ];
        yield 'cart changed right now' => [CartException::hashMismatch('token'), 'the cart was changed', Level::Warning];
        yield 'cart ordered by the browser' => [CartException::tokenNotFound('token'), 'the cart no longer exists', Level::Warning];
        yield 'cart locked by the browser' => [CartException::cartLocked('token'), 'the cart is in use', Level::Notice];
    }

    public function testCompletesDespiteNoticeInCart(): void
    {
        $cart = $this->createCart();
        $cart->setErrors(new ErrorCollection([new GenericCartError('notice', 'notice', [], 0, false, false, false)]));
        $this->prepare($this->createContext(), $cart);

        $this->orderService->expects($this->once())->method('createOrder')->willReturn(self::ORDER_ID);

        $this->service->complete(PendingCartOrderFixture::get(), $this->createPayPalOrder());
    }

    public function testComparesAmountsOfCurrenciesWithoutDecimals(): void
    {
        $this->prepare($this->createContext(currency: 'HUF'), $this->createCart(total: 12999.6));

        $this->orderService->expects($this->once())->method('createOrder')->willReturn(self::ORDER_ID);

        $this->service->complete(PendingCartOrderFixture::get(), $this->createPayPalOrder('13000.00', 'HUF'));
    }

    public function testFailureBeforeTheOrderIsPlacedEndsTheClaim(): void
    {
        $this->pendingCartOrderService->method('claim')->willReturn(true);
        $this->salesChannelContextService->method('get')->willThrowException(new \RuntimeException('database is gone'));

        $this->pendingCartOrderService->expects($this->once())->method('release');

        $this->service->complete(PendingCartOrderFixture::get(), $this->createPayPalOrder());

        $this->assertPayPalLogged(LogCode::CART_ORDER_COMPLETION_FAILED, Level::Error);
    }

    public function testKeepsTheContextOfTheBuyerOutOfTheCurrentRequest(): void
    {
        $request = new Request();
        $request->headers->set(PlatformRequest::HEADER_CONTEXT_TOKEN, 'token-of-the-admin');
        $this->requestStack->push($request);
        $this->pendingCartOrderService->method('claim')->willReturn(true);
        $this->salesChannelContextService
            ->expects($this->once())
            ->method('get')
            ->willReturnCallback(function () use ($request): SalesChannelContext {
                // as core does
                $currentRequest = $this->requestStack->getCurrentRequest();
                static::assertNotNull($currentRequest);
                static::assertNotSame($request, $currentRequest);
                $currentRequest->headers->set(PlatformRequest::HEADER_CONTEXT_TOKEN, PendingCartOrderFixture::CONTEXT_TOKEN);
                $currentRequest->attributes->set(PlatformRequest::ATTRIBUTE_SALES_CHANNEL_CONTEXT_OBJECT, 'context');

                throw new \RuntimeException('even if it fails');
            });

        $this->service->complete(PendingCartOrderFixture::get(), $this->createPayPalOrder());

        static::assertSame($request, $this->requestStack->getCurrentRequest());
        static::assertSame('token-of-the-admin', $request->headers->get(PlatformRequest::HEADER_CONTEXT_TOKEN));
        static::assertFalse($request->attributes->has(PlatformRequest::ATTRIBUTE_SALES_CHANNEL_CONTEXT_OBJECT));
    }

    public function testFailedPlacementIsLoggedAndNotPaid(): void
    {
        $this->prepare($this->createContext(), $this->createCart());
        $this->orderRepository->addSearch([]);
        $this->orderService->expects($this->once())->method('createOrder')->willThrowException(new \RuntimeException('database is gone'));

        // the order may have been stored before, even if it isn't found
        $this->pendingCartOrderService->expects($this->never())->method('release');
        $this->paymentProcessor->expects($this->never())->method('pay');

        $this->service->complete(PendingCartOrderFixture::get(), $this->createPayPalOrder());

        $record = $this->assertPayPalLogged(LogCode::CART_ORDER_COMPLETION_FAILED, Level::Error, [Log::PAYPAL_ORDER_ID => PendingCartOrderFixture::PAYPAL_ORDER_ID]);
        static::assertArrayNotHasKey(Log::ORDER_ID, $record->context);
        $this->assertPayPalNotLogged(LogCode::CART_ORDER_COMPLETED);
    }

    #[DataProvider('failedPaymentProvider')]
    public function testFailedPaymentIsLoggedWithTheOrder(?string $transactionId, int $expectedReleases): void
    {
        $this->orderTransactionService->expects($this->once())->method('getTransactionId')->with(PendingCartOrderFixture::PAYPAL_ORDER_ID)->willReturn($transactionId);
        $this->prepare($this->createContext(), $this->createCart());
        $this->orderService->method('createOrder')->willReturn(self::ORDER_ID);
        $this->paymentProcessor->expects($this->once())->method('pay')->willThrowException(new \RuntimeException('declined'));

        $this->pendingCartOrderService->expects($this->exactly($expectedReleases))->method('release');
        // the payment processor already did
        $this->transactionStateHandler->expects($this->never())->method('fail');

        $this->service->complete(PendingCartOrderFixture::get(), $this->createPayPalOrder());

        $this->assertPayPalLogged(LogCode::CART_ORDER_COMPLETION_FAILED, Level::Error, [Log::ORDER_ID => self::ORDER_ID]);
        $this->assertPayPalNotLogged(LogCode::CART_ORDER_COMPLETED);
    }

    public static function failedPaymentProvider(): \Generator
    {
        yield 'a late browser finds the order by the PayPal order' => ['transaction-id', 1];
        yield 'a late browser would place another order' => [null, 0];
    }

    public function testFailsTheTransactionIfPayPalAsksTheBuyerToApproveAgain(): void
    {
        $context = $this->createContext();
        $this->prepare($context, $this->createCart());
        $this->orderService->method('createOrder')->willReturn(self::ORDER_ID);
        $this->paymentProcessor->method('pay')->willReturn(new RedirectResponse('https://www.paypal.com/checkoutnow'));
        $this->orderTransactionService
            ->expects($this->atLeastOnce())
            ->method('getTransactionId')
            ->with(PendingCartOrderFixture::PAYPAL_ORDER_ID)
            ->willReturn('transaction-id');

        $this->pendingCartOrderService->expects($this->once())->method('release');
        $this->transactionStateHandler
            ->expects($this->once())
            ->method('fail')
            ->with('transaction-id', $context->getContext());

        $this->service->complete(PendingCartOrderFixture::get(), $this->createPayPalOrder());

        $this->assertPayPalLogged(LogCode::CART_ORDER_COMPLETION_FAILED, Level::Error, [Log::ORDER_ID => self::ORDER_ID]);
        $this->assertPayPalNotLogged(LogCode::CART_ORDER_COMPLETED);
    }

    /**
     * @param list<string> $newerOrderIds
     */
    private function prepare(SalesChannelContext $context, Cart $cart, array $newerOrderIds = []): void
    {
        $this->pendingCartOrderService->method('claim')->willReturn(true);
        $this->salesChannelContextService->method('get')->willReturn($context);
        $this->cartService->method('getCart')->willReturn($cart);
        $this->orderRepository->addSearch($newerOrderIds);
    }

    private function createContext(
        ?string $customerId = PendingCartOrderFixture::CUSTOMER_ID,
        string $paymentMethodId = PendingCartOrderFixture::PAYMENT_METHOD_ID,
        string $currency = 'EUR',
        ?string $shippingAddressHash = PendingCartOrderFixture::SHIPPING_ADDRESS_HASH,
        ?string $billingAddressHash = PendingCartOrderFixture::BILLING_ADDRESS_HASH,
    ): SalesChannelContext {
        $customer = $customerId !== null ? (new CustomerEntity())->assign([
            'id' => $customerId,
            'email' => self::CUSTOMER_EMAIL,
            'activeShippingAddress' => (new CustomerAddressEntity())->assign(['hash' => $shippingAddressHash]),
            'activeBillingAddress' => (new CustomerAddressEntity())->assign(['hash' => $billingAddressHash]),
        ]) : null;

        $context = Generator::generateSalesChannelContext();
        $context->assign([
            'customer' => $customer,
            'paymentMethod' => (new PaymentMethodEntity())->assign(['id' => $paymentMethodId]),
            'currency' => (new CurrencyEntity())->assign(['id' => PendingCartOrderFixture::CURRENCY_ID, 'isoCode' => $currency]),
        ]);

        return $context;
    }

    private function createCart(
        bool $hasLineItems = true,
        bool $hasBlockingError = false,
        float $total = 31.59,
        ?string $hash = PendingCartOrderFixture::CART_HASH,
    ): Cart {
        $cart = new Cart(PendingCartOrderFixture::CONTEXT_TOKEN);
        $cart->setHash($hash);
        $cart->setPrice(new CartPrice($total, $total, $total, new CalculatedTaxCollection(), new TaxRuleCollection(), CartPrice::TAX_STATE_GROSS));

        if ($hasLineItems) {
            $cart->setLineItems(new LineItemCollection([new LineItem('line-item', LineItem::PRODUCT_LINE_ITEM_TYPE)]));
        }

        if ($hasBlockingError) {
            $cart->setErrors(new ErrorCollection([new GenericCartError('blocked', 'blocked', [], 20, true, false, false)]));
        }

        return $cart;
    }

    private function createPayPalOrder(string $value = '31.59', string $currency = 'EUR'): Order
    {
        return (new Order())->assign([
            'id' => PendingCartOrderFixture::PAYPAL_ORDER_ID,
            'purchaseUnits' => [['amount' => ['value' => $value, 'currencyCode' => $currency]]],
        ]);
    }
}
