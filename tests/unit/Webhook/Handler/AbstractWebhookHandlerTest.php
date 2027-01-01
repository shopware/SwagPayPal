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
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\StateMachine\Aggregation\StateMachineState\StateMachineStateEntity;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;
use Shopware\PayPalSDK\Struct\V2\Order\PurchaseUnit\Payments\Authorization;
use Shopware\PayPalSDK\Struct\V2\Order\PurchaseUnit\Payments\Payment;
use Swag\PayPal\SwagPayPal;
use Swag\PayPal\Test\Unit\_fixtures\TestOrderFactory;
use Swag\PayPal\Test\Unit\Webhook\Handler\_fixtures\ExposedWebhookHandler;
use Swag\PayPal\Webhook\Exception\WebhookOrderTransactionInvalidIdException;
use Swag\PayPal\Webhook\Exception\WebhookOrderTransactionNotFoundException;
use Swag\PayPal\Webhook\Handler\AbstractWebhookHandler;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(AbstractWebhookHandler::class)]
class AbstractWebhookHandlerTest extends TestCase
{
    public function testGetOrderTransactionV2WithJsonCustomId(): void
    {
        $transaction = $this->createTransaction();
        $payment = $this->createPayment(\json_encode(['orderTransactionId' => $transaction->getId()], \JSON_THROW_ON_ERROR));

        static::assertSame($transaction, $this->createHandler([$transaction])->fetchV2($payment));
    }

    public function testGetOrderTransactionV2WithPlainStringCustomId(): void
    {
        $transaction = $this->createTransaction();
        $payment = $this->createPayment($transaction->getId());

        static::assertSame($transaction, $this->createHandler([$transaction])->fetchV2($payment));
    }

    public function testGetOrderTransactionV2SearchesByIdWithAssociations(): void
    {
        $transaction = $this->createTransaction();
        $handler = $this->createHandler([static function (Criteria $criteria) use ($transaction): OrderTransactionCollection {
            static::assertSame([$transaction->getId()], $criteria->getIds());
            static::assertTrue($criteria->hasAssociation('order'));
            static::assertTrue($criteria->hasAssociation('stateMachineState'));

            return new OrderTransactionCollection([$transaction]);
        }]);

        $handler->fetchV2($this->createPayment($transaction->getId()));
    }

    #[DataProvider('providerMissingCustomId')]
    public function testGetOrderTransactionV2WithoutOrderTransactionId(?string $customId): void
    {
        $handler = $this->createHandler([]);

        $this->expectExceptionObject(new WebhookOrderTransactionInvalidIdException('Given webhook resource data does not contain needed custom ID', 'TEST.EVENT'));

        $handler->fetchV2($this->createPayment($customId));
    }

    /**
     * @return iterable<string, array{?string}>
     */
    public static function providerMissingCustomId(): iterable
    {
        yield 'null' => [null];
        yield 'empty json object' => ['{}'];
        yield 'json without transaction id' => ['{"other":"value"}'];
    }

    public function testGetOrderTransactionV2WithInvalidUuid(): void
    {
        $handler = $this->createHandler([]);

        $this->expectExceptionObject(new WebhookOrderTransactionInvalidIdException('Given custom ID "not-a-uuid" is not a valid UUID', 'TEST.EVENT'));

        $handler->fetchV2($this->createPayment('not-a-uuid'));
    }

    public function testGetOrderTransactionV2NotFound(): void
    {
        $id = Uuid::randomHex();
        $handler = $this->createHandler([new OrderTransactionCollection()]);

        $this->expectExceptionObject(new WebhookOrderTransactionNotFoundException(\sprintf('with custom ID "%s" (order transaction ID)', $id), 'TEST.EVENT'));

        $handler->fetchV2($this->createPayment($id));
    }

    /**
     * @param list<string> $webhookStates
     * @param array<string, bool> $customFields
     */
    #[DataProvider('provideWebhooks')]
    public function testEventOnlyReachesOrdersOfItsEnvironment(array $webhookStates, bool $testOrder, ?string $refusal = null, array $customFields = []): void
    {
        $transaction = $this->createTransaction();
        $transaction->setOrder(TestOrderFactory::createOrder($testOrder));
        $transaction->setCustomFields($customFields);
        $context = Context::createDefaultContext();
        $context->addState(...$webhookStates);

        if ($refusal !== null) {
            $this->expectExceptionObject(new WebhookOrderTransactionInvalidIdException(\sprintf('"%s": %s', $transaction->getId(), $refusal), 'TEST.EVENT'));
        }

        static::assertSame($transaction, $this->createHandler([$transaction])->fetchV2($this->createPayment($transaction->getId()), $context));
    }

    /**
     * @return iterable<string, array{0: list<string>, 1: bool, 2?: ?string, 3?: array<string, bool>}>
     */
    public static function provideWebhooks(): iterable
    {
        $live = [AbstractWebhookHandler::LIVE_WEBHOOK];
        $sandbox = [AbstractWebhookHandler::SANDBOX_WEBHOOK];
        // by a plugin version before test orders
        $paidLive = [SwagPayPal::ORDER_TRANSACTION_CUSTOM_FIELDS_PAYPAL_IS_SANDBOX => false];

        yield 'live webhook, live order' => [$live, false];
        yield 'live webhook, test order' => [$live, true, 'a test order only takes events from the PayPal sandbox'];
        yield 'live webhook, test order paid live' => [$live, true, null, $paidLive];
        yield 'webhook of a sandbox sales channel, live order' => [[], false];
        yield 'webhook of a sandbox sales channel, test order' => [[], true];
        yield 'sandbox webhook of a live sales channel, live order' => [$sandbox, false, 'the sandbox webhook only updates test orders'];
        yield 'sandbox webhook of a live sales channel, test order' => [$sandbox, true];
        yield 'sandbox webhook of a live sales channel, test order paid live' => [$sandbox, true, 'the sandbox webhook only updates test orders', $paidLive];
    }

    public function testIsChangeAllowedWithoutState(): void
    {
        static::assertTrue($this->createHandler([])->changeAllowed(new OrderTransactionEntity(), 'cancelled'));
    }

    public function testIsChangeAllowedWithMatchingState(): void
    {
        static::assertFalse($this->createHandler([])->changeAllowed($this->createTransaction('cancelled'), 'cancelled'));
    }

    public function testIsChangeAllowedWithOtherState(): void
    {
        static::assertTrue($this->createHandler([])->changeAllowed($this->createTransaction('paid'), 'cancelled'));
    }

    private function createPayment(?string $customId): Payment
    {
        $payment = new Authorization();
        $payment->setCustomId($customId);

        return $payment;
    }

    private function createTransaction(?string $stateTechnicalName = null): OrderTransactionEntity
    {
        $transaction = new OrderTransactionEntity();
        $transaction->setId(Uuid::randomHex());

        if ($stateTechnicalName !== null) {
            $state = new StateMachineStateEntity();
            $state->setId(Uuid::randomHex());
            $state->setTechnicalName($stateTechnicalName);
            $transaction->setStateMachineState($state);
        }

        return $transaction;
    }

    /**
     * @param array<mixed> $searchResults
     */
    private function createHandler(array $searchResults): ExposedWebhookHandler
    {
        /** @var StaticEntityRepository<OrderTransactionCollection> $repository */
        $repository = new StaticEntityRepository(
            \array_map(
                static fn (mixed $result) => $result instanceof OrderTransactionEntity ? new OrderTransactionCollection([$result]) : $result,
                $searchResults
            )
        );

        return new ExposedWebhookHandler($repository, static::createStub(OrderTransactionStateHandler::class));
    }
}
