<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Unit\Checkout\Payment\ScheduledTask;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionDefinition;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionStates;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsAnyFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\MultiFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\RangeFilter;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\MessageQueue\ScheduledTask\ScheduledTaskCollection;
use Shopware\Core\Framework\MessageQueue\ScheduledTask\ScheduledTaskDefinition;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;
use Swag\PayPal\Checkout\Payment\MessageQueue\TransactionStatusSyncMessage;
use Swag\PayPal\Checkout\Payment\ScheduledTask\TransactionStatusSyncTaskHandler;
use Swag\PayPal\SwagPayPal;
use Swag\PayPal\Util\Lifecycle\Method\PaymentMethodDataRegistry;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(TransactionStatusSyncTaskHandler::class)]
class TransactionStatusSyncTaskHandlerTest extends TestCase
{
    /**
     * @var StaticEntityRepository<OrderTransactionCollection>
     */
    private StaticEntityRepository $orderTransactionRepository;

    private PaymentMethodDataRegistry&Stub $paymentMethodDataRegistry;

    private MessageBusInterface&MockObject $bus;

    private TransactionStatusSyncTaskHandler $handler;

    protected function setUp(): void
    {
        $this->orderTransactionRepository = new StaticEntityRepository([], new OrderTransactionDefinition());
        $this->paymentMethodDataRegistry = static::createStub(PaymentMethodDataRegistry::class);
        $this->bus = $this->createMock(MessageBusInterface::class);

        /** @var StaticEntityRepository<ScheduledTaskCollection> $scheduledTaskRepository */
        $scheduledTaskRepository = new StaticEntityRepository([], new ScheduledTaskDefinition());

        $this->handler = new TransactionStatusSyncTaskHandler(
            $scheduledTaskRepository,
            new NullLogger(),
            $this->orderTransactionRepository,
            $this->paymentMethodDataRegistry,
            $this->bus,
            new NativeClock(),
        );
    }

    public function testRunDispatchesASyncMessageForEachOpenTransaction(): void
    {
        $this->paymentMethodDataRegistry
            ->method('getPaymentHandlers')
            ->willReturn([]);

        $order = (new OrderEntity())->assign(['salesChannelId' => 'sales-channel-id']);

        $firstTransaction = (new OrderTransactionEntity())->assign([
            'id' => 'first-transaction-id',
            'order' => $order,
            'customFields' => [SwagPayPal::ORDER_TRANSACTION_CUSTOM_FIELDS_PAYPAL_ORDER_ID => 'first-paypal-order'],
        ]);

        $secondTransaction = (new OrderTransactionEntity())->assign([
            'id' => 'second-transaction-id',
            'order' => $order,
            'customFields' => [SwagPayPal::ORDER_TRANSACTION_CUSTOM_FIELDS_PAYPAL_ORDER_ID => 'second-paypal-order'],
        ]);

        $collection = new OrderTransactionCollection([$firstTransaction, $secondTransaction]);

        $this->orderTransactionRepository->addSearch(static function (Criteria $criteria, Context $context) use ($collection) {
            static::assertCount(3, $criteria->getFilters());

            static::assertInstanceOf(EqualsAnyFilter::class, $criteria->getFilters()[0]);

            static::assertSame([], $criteria->getFilters()[0]->getValue());

            static::assertInstanceOf(MultiFilter::class, $criteria->getFilters()[1]);

            $queries = $criteria->getFilters()[1]->getQueries();

            static::assertCount(3, $queries);
            static::assertInstanceOf(EqualsFilter::class, $queries[0]);
            static::assertSame(OrderTransactionStates::STATE_UNCONFIRMED, $queries[0]->getValue());
            static::assertInstanceOf(EqualsFilter::class, $queries[1]);
            static::assertSame(OrderTransactionStates::STATE_AUTHORIZED, $queries[1]->getValue());
            static::assertInstanceOf(EqualsFilter::class, $queries[2]);
            static::assertSame(OrderTransactionStates::STATE_IN_PROGRESS, $queries[2]->getValue());
            static::assertInstanceOf(RangeFilter::class, $criteria->getFilters()[2]);

            $lte = $criteria->getFilters()[2]->getParameters()['lte'];
            $gte = $criteria->getFilters()[2]->getParameters()['gte'];
            static::assertIsString($lte);
            static::assertIsString($gte);

            $diff = (new \DateTime($lte))->diff(new \DateTime($gte));

            static::assertSame(2, $diff->days);

            return new EntitySearchResult(
                'order_transaction',
                $collection->count(),
                $collection,
                null,
                $criteria,
                $context
            );
        });

        $matcher = $this->exactly(2);
        $this->bus
            ->expects($matcher)
            ->method('dispatch')
            ->willReturnCallback(static function (TransactionStatusSyncMessage $message) use ($matcher) {
                switch ($matcher->numberOfInvocations()) {
                    case 1:
                        static::assertSame('first-transaction-id', $message->getTransactionId());
                        static::assertSame('first-paypal-order', $message->getPayPalOrderId());

                        break;
                    case 2:
                        static::assertSame('second-transaction-id', $message->getTransactionId());
                        static::assertSame('second-paypal-order', $message->getPayPalOrderId());

                        break;
                }

                return new Envelope($message);
            });

        $this->handler->run();
    }

    public function testRunWithMalformedPayPalOrderId(): void
    {
        $this->paymentMethodDataRegistry
            ->method('getPaymentHandlers')
            ->willReturn([]);

        $transaction = (new OrderTransactionEntity())->assign([
            'id' => 'first-transaction-id',
            'order' => (new OrderEntity())->assign(['salesChannelId' => 'sales-channel-id']),
            'customFields' => [SwagPayPal::ORDER_TRANSACTION_CUSTOM_FIELDS_PAYPAL_ORDER_ID => 1234],
        ]);

        $collection = new OrderTransactionCollection([$transaction]);

        $this->orderTransactionRepository->addSearch(static function (Criteria $criteria, Context $context) use ($collection) {
            static::assertCount(3, $criteria->getFilters());

            static::assertInstanceOf(EqualsAnyFilter::class, $criteria->getFilters()[0]);

            static::assertSame([], $criteria->getFilters()[0]->getValue());

            static::assertInstanceOf(MultiFilter::class, $criteria->getFilters()[1]);

            $queries = $criteria->getFilters()[1]->getQueries();

            static::assertCount(3, $queries);
            static::assertInstanceOf(EqualsFilter::class, $queries[0]);
            static::assertSame(OrderTransactionStates::STATE_UNCONFIRMED, $queries[0]->getValue());
            static::assertInstanceOf(EqualsFilter::class, $queries[1]);
            static::assertSame(OrderTransactionStates::STATE_AUTHORIZED, $queries[1]->getValue());
            static::assertInstanceOf(EqualsFilter::class, $queries[2]);
            static::assertSame(OrderTransactionStates::STATE_IN_PROGRESS, $queries[2]->getValue());
            static::assertInstanceOf(RangeFilter::class, $criteria->getFilters()[2]);

            $lte = $criteria->getFilters()[2]->getParameters()['lte'];
            $gte = $criteria->getFilters()[2]->getParameters()['gte'];
            static::assertIsString($lte);
            static::assertIsString($gte);

            $diff = (new \DateTime($lte))->diff(new \DateTime($gte));

            static::assertSame(2, $diff->days);

            return new EntitySearchResult(
                'order_transaction',
                $collection->count(),
                $collection,
                null,
                $criteria,
                $context
            );
        });

        $this->bus
            ->expects($this->once())
            ->method('dispatch')
            ->willReturnCallback(static function (TransactionStatusSyncMessage $message) {
                static::assertNull($message->getPayPalOrderId());

                return new Envelope($message);
            });

        $this->handler->run();
    }
}
