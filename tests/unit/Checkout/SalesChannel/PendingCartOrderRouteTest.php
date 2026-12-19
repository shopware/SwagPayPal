<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Unit\Checkout\SalesChannel;

use Doctrine\DBAL\Driver\Exception as DriverException;
use Doctrine\DBAL\Exception\TableNotFoundException;
use Monolog\Level;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Checkout\Cart\CartException;
use Shopware\Core\Checkout\Cart\SalesChannel\AbstractCartOrderRoute;
use Shopware\Core\Checkout\Cart\SalesChannel\CartOrderRouteResponse;
use Shopware\Core\Checkout\Customer\CustomerEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionStates;
use Shopware\Core\Checkout\Order\OrderCollection;
use Shopware\Core\Checkout\Order\OrderDefinition;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Validation\DataBag\RequestDataBag;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\System\StateMachine\Aggregation\StateMachineState\StateMachineStateEntity;
use Shopware\Core\Test\Generator;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;
use Swag\PayPal\Checkout\CheckoutException;
use Swag\PayPal\Checkout\Payment\Service\CartOrderCompletionService;
use Swag\PayPal\Checkout\Payment\Service\OrderTransactionService;
use Swag\PayPal\Checkout\Payment\Service\PendingCartOrderService;
use Swag\PayPal\Checkout\SalesChannel\PendingCartOrderRoute;
use Swag\PayPal\Test\Unit\Util\Log\PayPalLogTrait;
use Swag\PayPal\Util\Log\Log;
use Swag\PayPal\Util\Log\LogCode;
use Symfony\Component\Clock\MockClock;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(PendingCartOrderRoute::class)]
#[CoversClass(CheckoutException::class)]
class PendingCartOrderRouteTest extends TestCase
{
    use PayPalLogTrait;

    private const PAYPAL_ORDER_ID = 'PAYPALORDERID';
    private const TRANSACTION_ID = 'transaction-id';
    private const CUSTOMER_ID = 'customer-id';

    private AbstractCartOrderRoute&MockObject $inner;

    private PendingCartOrderService&MockObject $pendingCartOrderService;

    private OrderTransactionService&MockObject $orderTransactionService;

    /**
     * @var StaticEntityRepository<OrderCollection>
     */
    private StaticEntityRepository $orderRepository;

    private MockClock $clock;

    private Cart $cart;

    private SalesChannelContext $context;

    private CartOrderRouteResponse $newOrder;

    private PendingCartOrderRoute $route;

    protected function setUp(): void
    {
        $this->inner = $this->createMock(AbstractCartOrderRoute::class);
        $this->pendingCartOrderService = $this->createMock(PendingCartOrderService::class);
        $this->orderTransactionService = $this->createMock(OrderTransactionService::class);
        /** @var StaticEntityRepository<OrderCollection> $orderRepository */
        $orderRepository = new StaticEntityRepository([], new OrderDefinition());
        $this->orderRepository = $orderRepository;
        $this->clock = new MockClock('2026-12-01 12:00:00');
        $this->cart = new Cart('token');
        $this->context = Generator::generateSalesChannelContext(customer: (new CustomerEntity())->assign(['id' => self::CUSTOMER_ID]));
        $this->newOrder = new CartOrderRouteResponse((new OrderEntity())->assign(['id' => 'new-order']));

        $this->route = new PendingCartOrderRoute(
            $this->inner,
            $this->pendingCartOrderService,
            $this->orderTransactionService,
            $this->orderRepository,
            $this->clock,
            $this->createPayPalLogger(),
        );
    }

    public function testPassesOrdersWithoutPayPalOrderThrough(): void
    {
        $this->pendingCartOrderService->expects($this->never())->method('take');
        $this->pendingCartOrderService->expects($this->never())->method('isClaimed');
        $this->orderTransactionService->expects($this->never())->method('getTransactionId');

        $data = new RequestDataBag(['tos' => 'on']);
        $this->expectNewOrder($data);

        static::assertSame($this->newOrder->getOrder(), $this->route->order($this->cart, $this->context, $data)->getOrder());
        static::assertSame($this->inner, $this->route->getDecorated());
    }

    public function testPassesOrderOfTheScheduledTaskThrough(): void
    {
        $this->pendingCartOrderService->expects($this->never())->method('take');
        $this->pendingCartOrderService->expects($this->never())->method('isClaimed');
        $this->context->addState(CartOrderCompletionService::STATE);

        $this->expectNewOrder($this->createData());

        static::assertSame($this->newOrder->getOrder(), $this->route->order($this->cart, $this->context, $this->createData())->getOrder());
    }

    public function testPlacesTheOrderIfThePayPalOrderIsTaken(): void
    {
        $this->pendingCartOrderService
            ->expects($this->once())
            ->method('take')
            ->with(self::PAYPAL_ORDER_ID)
            ->willReturn(true);
        $this->orderTransactionService->expects($this->never())->method('getTransactionId');

        $this->expectNewOrder($this->createData());

        static::assertSame($this->newOrder->getOrder(), $this->route->order($this->cart, $this->context, $this->createData())->getOrder());
    }

    public function testReportsTheTakenPayPalOrderIfPlacingTheOrderFails(): void
    {
        $exception = CartException::cartEmpty();
        $this->pendingCartOrderService->method('take')->willReturn(true);
        $this->inner->expects($this->once())->method('order')->willThrowException($exception);

        try {
            $this->route->order($this->cart, $this->context, $this->createData());
            static::fail('Expected an exception');
        } catch (CartException $e) {
            static::assertSame($exception, $e);
        }

        $this->assertPayPalLogged(LogCode::CART_ORDER_MISSING, Level::Warning, [Log::PAYPAL_ORDER_ID => self::PAYPAL_ORDER_ID]);
    }

    public function testPlacesTheOrderBeforeTheTableExists(): void
    {
        $this->pendingCartOrderService->method('take')->willThrowException(new TableNotFoundException(static::createStub(DriverException::class), null));
        $this->pendingCartOrderService->expects($this->never())->method('isClaimed');

        $this->expectNewOrder($this->createData());

        static::assertSame($this->newOrder->getOrder(), $this->route->order($this->cart, $this->context, $this->createData())->getOrder());
    }

    public function testPlacesTheOrderIfThePayPalOrderIsUnknown(): void
    {
        $this->expectNewOrder($this->createData());

        static::assertSame($this->newOrder->getOrder(), $this->route->order($this->cart, $this->context, $this->createData())->getOrder());
        static::assertSame('12:00:00', $this->clock->now()->format('H:i:s'), 'nothing to wait for');
    }

    public function testReturnsTheExistingOrderOfTheCustomer(): void
    {
        $order = $this->createOrder(OrderTransactionStates::STATE_PAID);
        $this->orderTransactionService->expects($this->once())->method('getTransactionId')->with(self::PAYPAL_ORDER_ID)->willReturn(self::TRANSACTION_ID);
        $this->orderRepository->addSearch(static function (Criteria $criteria) use ($order): OrderCollection {
            static::assertEquals([
                new EqualsFilter('transactions.id', self::TRANSACTION_ID),
                new EqualsFilter('orderCustomer.customerId', self::CUSTOMER_ID),
            ], $criteria->getFilters());

            return new OrderCollection([$order]);
        });

        $this->inner->expects($this->never())->method('order');

        static::assertSame($order, $this->route->order($this->cart, $this->context, $this->createData())->getOrder());
    }

    #[DataProvider('unpaidStateProvider')]
    public function testOffersToPayTheExistingOrderAgainIfItsPaymentFailed(string $state): void
    {
        $this->orderTransactionService->method('getTransactionId')->willReturn(self::TRANSACTION_ID);
        $this->orderRepository->addSearch(new OrderCollection([$this->createOrder($state)]));

        $this->inner->expects($this->never())->method('order');

        $this->expectExceptionObject(CartException::invalidPaymentButOrderStored('existing-order'));
        $this->route->order($this->cart, $this->context, $this->createData());
    }

    public static function unpaidStateProvider(): \Generator
    {
        yield 'failed' => [OrderTransactionStates::STATE_FAILED];
        yield 'cancelled' => [OrderTransactionStates::STATE_CANCELLED];
    }

    public function testNeitherReturnsNorRepeatsTheOrderOfAnotherCustomer(): void
    {
        $this->orderTransactionService->method('getTransactionId')->willReturn(self::TRANSACTION_ID);
        $this->orderRepository->addSearch(new OrderCollection());

        $this->inner->expects($this->never())->method('order');

        $this->expectExceptionObject(CheckoutException::paypalOrderInProgress());
        $this->route->order($this->cart, $this->context, $this->createData());
    }

    public function testWaitsForTheOrderTheScheduledTaskIsPlacing(): void
    {
        $order = $this->createOrder(OrderTransactionStates::STATE_PAID);
        $this->pendingCartOrderService->expects($this->atLeastOnce())->method('isClaimed')->with(self::PAYPAL_ORDER_ID)->willReturnCallback(fn (): bool => !$this->isAfterSeconds(3));
        $this->orderTransactionService->method('getTransactionId')->willReturnCallback(fn (): ?string => $this->isAfterSeconds(2) ? self::TRANSACTION_ID : null);
        $this->orderRepository->addSearch(new OrderCollection([$order]));

        $this->inner->expects($this->never())->method('order');

        static::assertSame($order, $this->route->order($this->cart, $this->context, $this->createData())->getOrder());
        static::assertSame('12:00:03', $this->clock->now()->format('H:i:s'));
    }

    public function testPlacesTheOrderIfTheScheduledTaskRefusedTo(): void
    {
        $this->pendingCartOrderService->method('isClaimed')->willReturnCallback(fn (): bool => !$this->isAfterSeconds(1));

        $this->expectNewOrder($this->createData());

        static::assertSame($this->newOrder->getOrder(), $this->route->order($this->cart, $this->context, $this->createData())->getOrder());
    }

    public function testPlacesNoOrderIfTheScheduledTaskDoesNotFinish(): void
    {
        $this->pendingCartOrderService->method('isClaimed')->willReturn(true);

        $this->inner->expects($this->never())->method('order');

        try {
            $this->route->order($this->cart, $this->context, $this->createData());
            static::fail('Expected an exception');
        } catch (CartException $e) {
            // the storefront translates `error.<errorCode>`
            static::assertSame('SWAG_PAYPAL__ORDER_IN_PROGRESS', $e->getErrorCode());
        }

        static::assertSame('12:00:15', $this->clock->now()->format('H:i:s'));
    }

    #[DataProvider('snippetFileProvider')]
    public function testErrorHasAMessageInTheStorefront(string $file): void
    {
        $snippets = \json_decode((string) \file_get_contents(__DIR__ . '/../../../../src/Resources/snippet/' . $file), true, flags: \JSON_THROW_ON_ERROR);

        static::assertArrayHasKey(CheckoutException::PAYPAL_ORDER_IN_PROGRESS, $snippets['error']);
    }

    public static function snippetFileProvider(): \Generator
    {
        yield 'English' => ['paypal.en.json'];
        yield 'German' => ['paypal.de.json'];
    }

    private function expectNewOrder(RequestDataBag $data): void
    {
        $this->inner
            ->expects($this->once())
            ->method('order')
            ->with($this->cart, $this->context, $data)
            ->willReturn($this->newOrder);
    }

    private function isAfterSeconds(int $seconds): bool
    {
        return $this->clock->now() >= new \DateTimeImmutable(\sprintf('2026-12-01 12:00:%02d', $seconds), $this->clock->now()->getTimezone());
    }

    private function createData(): RequestDataBag
    {
        return new RequestDataBag(['paypalOrderId' => self::PAYPAL_ORDER_ID]);
    }

    private function createOrder(string $state): OrderEntity
    {
        $transactions = [];
        // only the latest transaction counts
        foreach (['older' => OrderTransactionStates::STATE_CANCELLED, 'latest' => $state] as $id => $technicalName) {
            $transactions[] = (new OrderTransactionEntity())->assign([
                'id' => $id,
                'stateMachineState' => (new StateMachineStateEntity())->assign(['id' => $technicalName, 'technicalName' => $technicalName]),
            ]);
        }

        return (new OrderEntity())->assign(['id' => 'existing-order', 'transactions' => new OrderTransactionCollection($transactions)]);
    }
}
