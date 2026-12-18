<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Unit\Util\Log;

use Monolog\Level;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionEntity;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Checkout\Payment\PaymentMethodEntity;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\System\StateMachine\Aggregation\StateMachineState\StateMachineStateEntity;
use Shopware\Core\System\StateMachine\Event\StateMachineTransitionEvent;
use Swag\PayPal\Test\Unit\Util\Log\Stub\PayPalLogRecorder;
use Swag\PayPal\Util\Lifecycle\Method\PaymentMethodDataRegistry;
use Swag\PayPal\Util\Log\Log;
use Swag\PayPal\Util\Log\LogCode;
use Swag\PayPal\Util\Log\PaymentStatusChangeSubscriber;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(PaymentStatusChangeSubscriber::class)]
class PaymentStatusChangeSubscriberTest extends TestCase
{
    private PayPalLogRecorder $payPalLogs;

    /**
     * @var EntityRepository<OrderTransactionCollection>&MockObject
     */
    private EntityRepository&MockObject $repository;

    private PaymentMethodDataRegistry&MockObject $paymentMethodDataRegistry;

    private PaymentStatusChangeSubscriber $subscriber;

    protected function setUp(): void
    {
        $this->payPalLogs = new PayPalLogRecorder();
        $this->repository = $this->createMock(EntityRepository::class);
        $this->paymentMethodDataRegistry = $this->createMock(PaymentMethodDataRegistry::class);
        $this->subscriber = new PaymentStatusChangeSubscriber($this->payPalLogs->createLogger(), $this->repository, $this->paymentMethodDataRegistry);
    }

    public function testSubscribesToTransitions(): void
    {
        static::assertArrayHasKey(StateMachineTransitionEvent::class, PaymentStatusChangeSubscriber::getSubscribedEvents());
    }

    public function testLogsTransitionOfPayPalPayment(): void
    {
        $paymentMethod = (new PaymentMethodEntity())->assign(['technicalName' => 'swag_paypal']);
        $this->repository->expects($this->once())->method('search')->willReturnCallback(
            static function (Criteria $criteria, Context $context) use ($paymentMethod): EntitySearchResult {
                static::assertSame(['id'], $criteria->getIds());
                static::assertTrue($criteria->hasAssociation('order'));
                static::assertTrue($criteria->hasAssociation('paymentMethod'));

                return new EntitySearchResult('order_transaction', 1, new OrderTransactionCollection([self::createTransaction($paymentMethod)]), null, $criteria, $context);
            }
        );
        $this->paymentMethodDataRegistry->expects($this->once())->method('isPayPalPaymentMethod')->with($paymentMethod)->willReturn(true);

        $this->subscriber->onTransition($this->createEvent('order_transaction'));

        $record = $this->payPalLogs->assertLogged(
            LogCode::PAYMENT_STATUS_CHANGED,
            Level::Info,
            message: 'Changed the payment status of order {orderNumber} from {fromState} to {toState}',
        );
        static::assertSame([
            Log::ORDER_TRANSACTION_ID => 'id',
            Log::ORDER_ID => 'order-id',
            Log::ORDER_NUMBER => '10000',
            Log::SALES_CHANNEL_ID => 'sales-channel-id',
            Log::PAYMENT_METHOD => 'swag_paypal',
            Log::CODE => LogCode::PAYMENT_STATUS_CHANGED,
            Log::FROM_STATE => 'open',
            Log::TO_STATE => 'paid',
        ], $record->context);
    }

    public function testIgnoresOtherPaymentMethods(): void
    {
        $this->repository->method('search')->willReturnCallback(
            static fn (Criteria $criteria, Context $context) => new EntitySearchResult('order_transaction', 1, new OrderTransactionCollection([self::createTransaction(new PaymentMethodEntity())]), null, $criteria, $context)
        );
        $this->paymentMethodDataRegistry->method('isPayPalPaymentMethod')->willReturn(false);

        $this->subscriber->onTransition($this->createEvent('order_transaction'));

        static::assertSame([], $this->payPalLogs->getRecords());
    }

    public function testIgnoresUnknownTransactions(): void
    {
        $this->repository->method('search')->willReturnCallback(
            static fn (Criteria $criteria, Context $context) => new EntitySearchResult('order_transaction', 0, new OrderTransactionCollection(), null, $criteria, $context)
        );
        $this->paymentMethodDataRegistry->expects($this->never())->method('isPayPalPaymentMethod');

        $this->subscriber->onTransition($this->createEvent('order_transaction'));

        static::assertSame([], $this->payPalLogs->getRecords());
    }

    public function testFailingLookupDoesNotFailTheTransition(): void
    {
        $this->repository->method('search')->willThrowException(new \RuntimeException('Lock wait timeout exceeded'));
        $this->paymentMethodDataRegistry->expects($this->never())->method('isPayPalPaymentMethod');

        $this->subscriber->onTransition($this->createEvent('order_transaction'));

        $this->payPalLogs->assertLogged(LogCode::PAYMENT_STATUS_LOOKUP_FAILED, Level::Warning, [
            Log::ORDER_TRANSACTION_ID => 'id',
            Log::FROM_STATE => 'open',
            Log::TO_STATE => 'paid',
        ]);
    }

    public function testIgnoresOtherEntities(): void
    {
        $this->repository->expects($this->never())->method('search');

        $this->subscriber->onTransition($this->createEvent('order'));

        static::assertSame([], $this->payPalLogs->getRecords());
    }

    private static function createTransaction(PaymentMethodEntity $paymentMethod): OrderTransactionEntity
    {
        return (new OrderTransactionEntity())->assign([
            'id' => 'id',
            'order' => (new OrderEntity())->assign(['id' => 'order-id', 'orderNumber' => '10000', 'salesChannelId' => 'sales-channel-id']),
            'paymentMethod' => $paymentMethod,
        ]);
    }

    private function createEvent(string $entityName): StateMachineTransitionEvent
    {
        $from = new StateMachineStateEntity();
        $from->setTechnicalName('open');
        $to = new StateMachineStateEntity();
        $to->setTechnicalName('paid');

        return new StateMachineTransitionEvent($entityName, 'id', $from, $to, Context::createDefaultContext());
    }
}
