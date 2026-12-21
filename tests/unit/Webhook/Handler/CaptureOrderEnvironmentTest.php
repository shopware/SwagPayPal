<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Unit\Webhook\Handler;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionStateHandler;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;
use Shopware\Core\Test\TestDefaults;
use Shopware\PayPalSDK\Struct\V1\Webhook\Event;
use Shopware\PayPalSDK\Struct\V2\Order;
use Swag\PayPal\Checkout\Payment\Service\TransactionDataService;
use Swag\PayPal\Checkout\PUI\Service\PUIInstructionsFetchService;
use Swag\PayPal\Checkout\TestMode\TestModeScope;
use Swag\PayPal\RestApi\V2\Resource\OrderResource;
use Swag\PayPal\SwagPayPal;
use Swag\PayPal\Test\Unit\_fixtures\TestOrderFactory;
use Swag\PayPal\Util\Lifecycle\Method\PaymentMethodDataRegistry;
use Swag\PayPal\Util\PaymentStatusUtilV2;
use Swag\PayPal\Webhook\Handler\CaptureCompleted;
use Swag\PayPal\Webhook\Handler\CaptureRefunded;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(CaptureCompleted::class)]
#[CoversClass(CaptureRefunded::class)]
class CaptureOrderEnvironmentTest extends TestCase
{
    private const PAYPAL_ORDER_ID = 'paypal-order-id';

    #[DataProvider('provideOrders')]
    public function testCaptureCompletedFetchesThePayPalOrderInTheEnvironmentOfTheOrder(bool $testOrder): void
    {
        $testModeScope = new TestModeScope();
        $orderTransaction = $this->createOrderTransaction($testOrder);

        $methodDataRegistry = static::createStub(PaymentMethodDataRegistry::class);
        $methodDataRegistry->method('getEntityIdFromData')->willReturn('pui-payment-method-id');

        $handler = new CaptureCompleted(
            $this->createOrderTransactionRepository($orderTransaction),
            static::createStub(OrderTransactionStateHandler::class),
            static::createStub(PaymentStatusUtilV2::class),
            $methodDataRegistry,
            static::createStub(PUIInstructionsFetchService::class),
            static::createStub(TransactionDataService::class),
            $this->createOrderResource($testModeScope, $testOrder),
            $testModeScope,
        );

        $handler->invoke($this->createWebhook(Event::RESOURCE_TYPE_CAPTURE, $orderTransaction), Context::createDefaultContext());

        static::assertFalse($testModeScope->isActive());
    }

    #[DataProvider('provideOrders')]
    public function testCaptureRefundedFetchesThePayPalOrderInTheEnvironmentOfTheOrder(bool $testOrder): void
    {
        $testModeScope = new TestModeScope();
        $orderTransaction = $this->createOrderTransaction($testOrder);

        $paymentStatusUtil = $this->createMock(PaymentStatusUtilV2::class);
        $paymentStatusUtil->expects($this->once())->method('applyRefundState');

        $handler = new CaptureRefunded(
            $this->createOrderTransactionRepository($orderTransaction),
            static::createStub(OrderTransactionStateHandler::class),
            $paymentStatusUtil,
            $this->createOrderResource($testModeScope, $testOrder),
            $testModeScope,
        );

        $handler->invoke($this->createWebhook(Event::RESOURCE_TYPE_REFUND, $orderTransaction), Context::createDefaultContext());

        static::assertFalse($testModeScope->isActive());
    }

    public static function provideOrders(): \Generator
    {
        yield 'test order' => [true];
        yield 'live order' => [false];
    }

    private function createOrderTransaction(bool $testOrder): OrderTransactionEntity
    {
        $order = TestOrderFactory::createOrder($testOrder);
        $order->setId(Uuid::randomHex());
        $order->setSalesChannelId(TestDefaults::SALES_CHANNEL);

        $orderTransaction = new OrderTransactionEntity();
        $orderTransaction->setId(Uuid::randomHex());
        $orderTransaction->setOrder($order);
        $orderTransaction->setPaymentMethodId('paypal-payment-method-id');
        $orderTransaction->setCustomFields([SwagPayPal::ORDER_TRANSACTION_CUSTOM_FIELDS_PAYPAL_ORDER_ID => self::PAYPAL_ORDER_ID]);

        return $orderTransaction;
    }

    /**
     * @return StaticEntityRepository<OrderTransactionCollection>
     */
    private function createOrderTransactionRepository(OrderTransactionEntity $orderTransaction): StaticEntityRepository
    {
        /** @var StaticEntityRepository<OrderTransactionCollection> $repository */
        $repository = new StaticEntityRepository([new OrderTransactionCollection([$orderTransaction])]);

        return $repository;
    }

    private function createOrderResource(TestModeScope $testModeScope, bool $testOrder): OrderResource
    {
        $orderResource = $this->createMock(OrderResource::class);
        $orderResource
            ->expects($this->once())
            ->method('get')
            ->with(self::PAYPAL_ORDER_ID, TestDefaults::SALES_CHANNEL)
            ->willReturnCallback(static function () use ($testModeScope, $testOrder): Order {
                // the PayPal order of a test order exists only in the sandbox
                static::assertSame($testOrder, $testModeScope->isActive());

                return new Order();
            });

        return $orderResource;
    }

    private function createWebhook(string $resourceType, OrderTransactionEntity $orderTransaction): Event
    {
        $webhook = new Event();
        $webhook->assign([
            'resource_type' => $resourceType,
            'resource_version' => '2.0',
            'resource' => ['custom_id' => \json_encode(['orderTransactionId' => $orderTransaction->getId()])],
        ]);

        return $webhook;
    }
}
