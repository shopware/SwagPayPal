<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Unit\Checkout\Method;

use Monolog\Level;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Shopware\Commercial\Subscription\Checkout\Cart\Recurring\SubscriptionRecurringDataStruct;
use Shopware\Commercial\Subscription\Checkout\Cart\Recurring\SubscriptionsRecurringDataStruct;
use Shopware\Commercial\Subscription\Entity\Subscription\SubscriptionCollection;
use Shopware\Commercial\Subscription\Entity\Subscription\SubscriptionDefinition;
use Shopware\Commercial\Subscription\Entity\Subscription\SubscriptionEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderCustomer\OrderCustomerEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionDefinition;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionStates;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Checkout\Payment\Cart\PaymentTransactionStruct;
use Shopware\Core\Checkout\Payment\PaymentException;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\System\StateMachine\Aggregation\StateMachineState\StateMachineStateEntity;
use Shopware\Core\System\StateMachine\Aggregation\StateMachineTransition\StateMachineTransitionActions;
use Shopware\Core\System\StateMachine\StateMachineRegistry;
use Shopware\Core\System\StateMachine\Transition;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;
use Shopware\PayPalSDK\Struct\V2\Common\Link;
use Shopware\PayPalSDK\Struct\V2\Common\LinkCollection;
use Shopware\PayPalSDK\Struct\V2\Order;
use Shopware\PayPalSDK\Struct\V2\Order\PaymentSource;
use Shopware\PayPalSDK\Struct\V2\Order\PaymentSource\Card;
use Shopware\PayPalSDK\Struct\V2\Order\PaymentSource\Card\AuthenticationResult;
use Shopware\PayPalSDK\Struct\V2\Order\PaymentSource\Paypal;
use Swag\PayPal\Checkout\Card\CardValidatorInterface;
use Swag\PayPal\Checkout\Card\Exception\CardValidationFailedException;
use Swag\PayPal\Checkout\CheckoutException;
use Swag\PayPal\Checkout\Exception\OrderFailedException;
use Swag\PayPal\Checkout\Payment\Exception\PayerActionRequiredException;
use Swag\PayPal\Checkout\Payment\Method\AbstractPaymentMethodHandler;
use Swag\PayPal\Checkout\Payment\Method\ACDCHandler;
use Swag\PayPal\Checkout\Payment\Service\OrderExecuteService;
use Swag\PayPal\Checkout\Payment\Service\OrderPatchService;
use Swag\PayPal\Checkout\Payment\Service\TransactionDataService;
use Swag\PayPal\Checkout\Payment\Service\VaultTokenService;
use Swag\PayPal\Checkout\TestMode\TestModeScope;
use Swag\PayPal\DataAbstractionLayer\VaultToken\VaultTokenEntity;
use Swag\PayPal\OrdersApi\Builder\ACDCOrderBuilder;
use Swag\PayPal\RestApi\PartnerAttributionId;
use Swag\PayPal\RestApi\V2\Resource\OrderResource;
use Swag\PayPal\Setting\Exception\PayPalSettingsInvalidException;
use Swag\PayPal\Setting\Service\SettingsValidationService;
use Swag\PayPal\SwagPayPal;
use Swag\PayPal\Test\Helper\TestOrderFactory;
use Swag\PayPal\Test\Helper\PayPalLogTrait;
use Swag\PayPal\Util\Log\Log;
use Swag\PayPal\Util\Log\LogCode;
use Symfony\Component\HttpFoundation\Request;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(ACDCHandler::class)]
class ACDCHandlerTest extends TestCase
{
    use PayPalLogTrait;

    private ACDCHandler $handler;

    private OrderExecuteService&MockObject $orderExecuteService;

    private OrderPatchService&MockObject $orderPatchService;

    private TransactionDataService&MockObject $transactionDataService;

    private StateMachineRegistry&MockObject $stateMachineRegistry;

    private SettingsValidationService&MockObject $settingsValidationService;

    private CardValidatorInterface&MockObject $acdcValidator;

    private OrderResource&MockObject $orderResource;

    private VaultTokenService&MockObject $vaultTokenService;

    private ACDCOrderBuilder&MockObject $orderBuilder;

    /**
     * @var StaticEntityRepository<OrderTransactionCollection>
     */
    private StaticEntityRepository $orderTransactionRepository;

    protected function setUp(): void
    {
        $this->handler = new ACDCHandler(
            $this->settingsValidationService = $this->createMock(SettingsValidationService::class),
            $this->stateMachineRegistry = $this->createMock(StateMachineRegistry::class),
            $this->orderExecuteService = $this->createMock(OrderExecuteService::class),
            $this->orderPatchService = $this->createMock(OrderPatchService::class),
            $this->transactionDataService = $this->createMock(TransactionDataService::class),
            $this->orderResource = $this->createMock(OrderResource::class),
            $this->vaultTokenService = $this->createMock(VaultTokenService::class),
            $this->orderTransactionRepository = new StaticEntityRepository([], new OrderTransactionDefinition()),
            new NullLogger(),
            new TestModeScope(),
            $this->orderBuilder = $this->createMock(ACDCOrderBuilder::class),
            $this->acdcValidator = $this->createMock(CardValidatorInterface::class),
        );
    }

    public function testPayWithExistingOrder(): void
    {
        $paymentTransaction = new PaymentTransactionStruct('orderTransactionId', 'returnUrl');
        $context = Context::createDefaultContext();
        $paypalOrder = $this->createOrderObject();
        $order = (new OrderEntity())->assign(['id' => 'orderId', 'salesChannelId' => 'salesChannelId']);
        $order->setSalesChannelId('salesChannelId');
        $transaction = new OrderTransactionEntity();
        $transaction->setId('orderTransactionId');
        $transaction->setCustomFields([
            SwagPayPal::ORDER_TRANSACTION_CUSTOM_FIELDS_PAYPAL_ORDER_ID => 'paypalOrderId',
        ]);
        $transaction->setOrder($order);

        $this->orderTransactionRepository->addSearch([$transaction]);

        $this->vaultTokenService
            ->expects($this->once())
            ->method('getTokenForPayment')
            ->with($paymentTransaction, static::isInstanceOf(OrderTransactionEntity::class), static::isInstanceOf(OrderEntity::class), static::anything(), false)
            ->willReturn($this->createVaultToken());

        $this->transactionDataService
            ->expects($this->once())
            ->method('setOrderId')
            ->with(
                'orderTransactionId',
                'paypalOrderId',
                PartnerAttributionId::PAYPAL_PPCP,
                $order->getSalesChannelId(),
                $context,
            );

        // the prepared order is paid with the card the payer entered, not the saved one
        $this->transactionDataService
            ->expects($this->once())
            ->method('setVaultTokenId')
            ->with($transaction, null, $context);

        $this->orderPatchService
            ->expects($this->once())
            ->method('patchOrder')
            ->with(
                $order,
                $transaction,
                $context,
                'paypalOrderId',
                PartnerAttributionId::PAYPAL_PPCP
            );

        $this->orderResource
            ->expects($this->once())
            ->method('get')
            ->with('paypalOrderId', $order->getSalesChannelId())
            ->willReturn($paypalOrder);

        $this->stateMachineRegistry
            ->expects($this->once())
            ->method('transition')
            ->with(static::equalTo(new Transition(
                OrderTransactionDefinition::ENTITY_NAME,
                $transaction->getId(),
                StateMachineTransitionActions::ACTION_PROCESS_UNCONFIRMED,
                'stateId'
            )), $context);

        $this->settingsValidationService
            ->expects($this->once())
            ->method('validate')
            ->with($order->getSalesChannelId());

        $this->acdcValidator
            ->expects($this->once())
            ->method('validate')
            ->with($paypalOrder, $transaction, $context)
            ->willReturn(true);

        $this->handler->pay(
            new Request([], [AbstractPaymentMethodHandler::PAYPAL_PAYMENT_ORDER_ID_INPUT_NAME => 'paypalOrderId']),
            $paymentTransaction,
            $context,
            null,
        );
    }

    public function testPayRethrowsPayerActionRequiredForPreparedOrderHandlers(): void
    {
        $paymentTransaction = new PaymentTransactionStruct('orderTransactionId', 'returnUrl');
        $context = Context::createDefaultContext();
        $paypalOrder = $this->createOrderObject();
        $order = (new OrderEntity())->assign(['id' => 'orderId', 'salesChannelId' => 'salesChannelId']);
        $order->setSalesChannelId('salesChannelId');
        $transaction = new OrderTransactionEntity();
        $transaction->setId('orderTransactionId');
        $transaction->setCustomFields([
            SwagPayPal::ORDER_TRANSACTION_CUSTOM_FIELDS_PAYPAL_ORDER_ID => 'paypalOrderId',
        ]);
        $transaction->setOrder($order);

        $this->orderTransactionRepository->addSearch([$transaction]);

        $this->vaultTokenService
            ->expects($this->once())
            ->method('getTokenForPayment')
            ->willReturn(null);

        $this->orderResource
            ->expects($this->once())
            ->method('get')
            ->with('paypalOrderId', $order->getSalesChannelId())
            ->willReturn($paypalOrder);

        $this->orderExecuteService
            ->expects($this->once())
            ->method('captureOrAuthorizeOrder')
            ->willThrowException(PayerActionRequiredException::payerActionRequired('paypalOrderId'));

        $this->acdcValidator
            ->expects($this->once())
            ->method('validate')
            ->willReturn(true);

        // a card payment must never be silently downgraded to a PayPal account approval
        $this->orderResource
            ->expects($this->never())
            ->method('confirm');

        $this->expectException(PayerActionRequiredException::class);

        // the payer approved a prepared order and can be redirected, so only the handler itself prevents the recovery
        $this->handler->pay(
            new Request([], [AbstractPaymentMethodHandler::PAYPAL_PAYMENT_ORDER_ID_INPUT_NAME => 'paypalOrderId']),
            $paymentTransaction,
            $context,
            null,
        );
    }

    public function testPayWithoutExistingOrder(): void
    {
        $paymentTransaction = new PaymentTransactionStruct('orderTransactionId', 'returnUrl');
        $context = Context::createDefaultContext();
        $request = new Request();
        $order = (new OrderEntity())->assign(['id' => 'orderId', 'salesChannelId' => 'salesChannelId']);
        $order->setSalesChannelId('salesChannelId');
        $transaction = new OrderTransactionEntity();
        $transaction->setId('orderTransactionId');
        $transaction->setCustomFields([
            SwagPayPal::ORDER_TRANSACTION_CUSTOM_FIELDS_PAYPAL_ORDER_ID => 'paypalOrderId',
        ]);
        $transaction->setOrder($order);
        $link = new Link();
        $link->setHref('payerAction');
        $link->setRel(Link::RELATION_PAYER_ACTION);
        $payPalOrder = $this->createOrderObject($link);

        $this->orderTransactionRepository->addSearch([$transaction]);

        $this->vaultTokenService
            ->expects($this->once())
            ->method('getTokenForPayment')
            ->with($paymentTransaction, $transaction, $order, $context, false)
            ->willReturn($this->createVaultToken());

        $this->transactionDataService
            ->expects($this->once())
            ->method('setOrderId')
            ->with(
                $paymentTransaction->getOrderTransactionId(),
                'paypalOrderId',
                PartnerAttributionId::PAYPAL_PPCP,
                $order->getSalesChannelId(),
                $context
            );

        // finalize() saves it to the subscriptions after the 3D Secure challenge
        $this->transactionDataService
            ->expects($this->once())
            ->method('setVaultTokenId')
            ->with($transaction, 'vaultTokenId', $context);

        $this->orderPatchService
            ->expects($this->never())
            ->method('patchOrder');

        $this->stateMachineRegistry
            ->expects($this->once())
            ->method('transition')
            ->with(static::equalTo(new Transition(
                OrderTransactionDefinition::ENTITY_NAME,
                $transaction->getId(),
                StateMachineTransitionActions::ACTION_PROCESS_UNCONFIRMED,
                'stateId'
            )), $context);

        $this->settingsValidationService
            ->expects($this->once())
            ->method('validate')
            ->with($order->getSalesChannelId());

        $this->orderBuilder
            ->expects($this->once())
            ->method('getOrder')
            ->with($paymentTransaction, $transaction, $order, $context, $request)
            ->willReturn($payPalOrder);

        $this->orderExecuteService
            ->expects($this->once())
            ->method('createOrder')
            ->with($transaction, $payPalOrder, $order->getSalesChannelId(), PartnerAttributionId::PAYPAL_PPCP)
            ->willReturn($payPalOrder);

        $response = $this->handler->pay(
            $request,
            $paymentTransaction,
            $context,
            null,
        );

        static::assertSame('payerAction', $response?->getTargetUrl());
    }

    public function testPayWithSavedCardSavesItsTokenToTheSubscriptions(): void
    {
        $paymentTransaction = new PaymentTransactionStruct('orderTransactionId', 'returnUrl');
        $context = Context::createDefaultContext();
        $transaction = $this->createOrderTransactionWithCustomer();
        $payPalOrder = $this->createOrderObject();
        $card = $payPalOrder->getPaymentSource()?->getCard();

        $this->orderTransactionRepository->addSearch([$transaction]);

        $this->vaultTokenService
            ->expects($this->once())
            ->method('getTokenForPayment')
            ->willReturn($this->createVaultToken());

        $this->orderBuilder
            ->expects($this->once())
            ->method('getOrder')
            ->willReturn($payPalOrder);

        $this->orderExecuteService
            ->expects($this->once())
            ->method('createOrder')
            ->willReturn($payPalOrder);

        $this->acdcValidator
            ->expects($this->once())
            ->method('validate')
            ->willReturn(true);

        $calls = [];
        $this->transactionDataService
            ->expects($this->once())
            ->method('setVaultTokenId')
            ->with($transaction, 'vaultTokenId', $context)
            ->willReturnCallback(static function () use (&$calls): void {
                $calls[] = 'setVaultTokenId';
            });

        $this->orderExecuteService
            ->expects($this->once())
            ->method('captureOrAuthorizeOrder')
            ->willReturnCallback(static function () use (&$calls, $payPalOrder): Order {
                $calls[] = 'capture';

                return $payPalOrder;
            });

        $this->vaultTokenService
            ->expects($this->once())
            ->method('saveToken')
            ->with($paymentTransaction, $transaction, $card, 'customerId', $context);

        $this->vaultTokenService
            ->expects($this->once())
            ->method('saveUsedTokenToSubscriptions')
            ->with($paymentTransaction, $transaction, $context)
            ->willReturnCallback(static function () use (&$calls): void {
                $calls[] = 'saveUsedTokenToSubscriptions';
            });

        static::assertNull($this->handler->pay(new Request(), $paymentTransaction, $context, null));
        static::assertSame(['setVaultTokenId', 'capture', 'saveUsedTokenToSubscriptions'], $calls);
    }

    public function testPayWithSavedCardSavesNoTokenIfThePaymentFails(): void
    {
        $paymentTransaction = new PaymentTransactionStruct('orderTransactionId', 'returnUrl');
        $context = Context::createDefaultContext();
        $transaction = $this->createOrderTransactionWithCustomer();
        $payPalOrder = $this->createOrderObject();

        $this->orderTransactionRepository->addSearch([$transaction]);

        $this->vaultTokenService
            ->expects($this->once())
            ->method('getTokenForPayment')
            ->willReturn($this->createVaultToken());

        $this->orderBuilder
            ->expects($this->once())
            ->method('getOrder')
            ->willReturn($payPalOrder);

        $this->orderExecuteService
            ->expects($this->once())
            ->method('createOrder')
            ->willReturn($payPalOrder);

        $this->acdcValidator
            ->expects($this->once())
            ->method('validate')
            ->willReturn(true);

        $this->orderExecuteService
            ->expects($this->once())
            ->method('captureOrAuthorizeOrder')
            ->willThrowException(new OrderFailedException('paypalOrderId'));

        $this->vaultTokenService
            ->expects($this->never())
            ->method('saveToken');

        $this->vaultTokenService
            ->expects($this->never())
            ->method('saveUsedTokenToSubscriptions');

        $this->expectException(OrderFailedException::class);

        $this->handler->pay(new Request(), $paymentTransaction, $context, null);
    }

    public function testPayWithInvalidSettingsException(): void
    {
        $paymentTransaction = new PaymentTransactionStruct('orderTransactionId', 'returnUrl');
        $context = Context::createDefaultContext();
        $order = (new OrderEntity())->assign(['id' => 'orderId', 'salesChannelId' => 'salesChannelId']);
        $order->setSalesChannelId('salesChannelId');
        $transaction = new OrderTransactionEntity();
        $transaction->setId('orderTransactionId');
        $transaction->setCustomFields([
            SwagPayPal::ORDER_TRANSACTION_CUSTOM_FIELDS_PAYPAL_ORDER_ID => 'paypalOrderId',
        ]);
        $transaction->setOrder($order);

        $this->transactionDataService
            ->expects($this->never())
            ->method('setOrderId');

        $this->orderPatchService
            ->expects($this->never())
            ->method('patchOrder');

        $this->orderTransactionRepository->addSearch(
            new OrderTransactionCollection([$transaction])
        );

        $this->settingsValidationService
            ->expects($this->once())
            ->method('validate')
            ->with($order->getSalesChannelId())
            ->willThrowException(new PayPalSettingsInvalidException('clientId'));

        $this->expectException(PayPalSettingsInvalidException::class);
        $this->handler->pay(
            new Request([], [AbstractPaymentMethodHandler::PAYPAL_PAYMENT_ORDER_ID_INPUT_NAME => 'paypalOrderId']),
            $paymentTransaction,
            $context,
            null,
        );
    }

    public function testPayWithoutValidOrderId(): void
    {
        $paymentTransaction = new PaymentTransactionStruct('orderTransactionId', 'returnUrl');
        $context = Context::createDefaultContext();

        $this->transactionDataService
            ->expects($this->never())
            ->method('setOrderId');

        $this->orderPatchService
            ->expects($this->never())
            ->method('patchOrder');

        $transaction = new OrderTransactionEntity();
        $transaction->setId('orderTransactionId');
        $transaction->setOrder((new OrderEntity())->assign(['id' => 'orderId', 'salesChannelId' => 'salesChannelId']));
        $this->orderTransactionRepository->addSearch([$transaction]);

        $this->expectException(CheckoutException::class);
        $this->expectExceptionMessageMatches('/\A' . \preg_quote('PayPal Order ID does not exist in the request. The payment method ' . ACDCHandler::class . ' requires a prepared PayPal order.', '/') . '\z/');
        $this->handler->pay(new Request(), $paymentTransaction, $context, null);
    }

    public function testFinalizeInvalid3DSecure(): void
    {
        $paymentTransaction = new PaymentTransactionStruct('orderTransactionId', 'returnUrl');
        $context = Context::createDefaultContext();
        $paypalOrder = $this->createOrderObject();

        $order = (new OrderEntity())->assign(['id' => 'orderId', 'salesChannelId' => 'salesChannelId']);
        $order->setSalesChannelId('salesChannelId');
        $transaction = new OrderTransactionEntity();
        $transaction->setId('orderTransactionId');
        $transaction->setCustomFields([
            SwagPayPal::ORDER_TRANSACTION_CUSTOM_FIELDS_PAYPAL_ORDER_ID => 'paypalOrderId',
        ]);
        $transaction->setOrder($order);
        $this->orderTransactionRepository->addSearch([$transaction]);

        $this->orderResource
            ->expects($this->once())
            ->method('get')
            ->willReturn($paypalOrder);

        $this->acdcValidator
            ->expects($this->once())
            ->method('validate')
            ->with($paypalOrder, $transaction, $context)
            ->willReturn(false);

        $this->expectException(CardValidationFailedException::class);
        $this->expectExceptionMessageMatches('/\A' . \preg_quote('Credit card validation failed, 3D secure was not validated.', '/') . '\z/');
        $this->handler->finalize(new Request(), $paymentTransaction, $context);
    }

    public function testFinalizeWithoutOrderId(): void
    {
        $paymentTransaction = new PaymentTransactionStruct('orderTransactionId', 'returnUrl');
        $context = Context::createDefaultContext();

        $transaction = new OrderTransactionEntity();
        $transaction->setId('orderTransactionId');
        $transaction->setOrder((new OrderEntity())->assign(['id' => 'orderId', 'salesChannelId' => 'salesChannelId']));
        $this->orderTransactionRepository->addSearch([$transaction]);

        $this->expectException(CheckoutException::class);
        $this->expectExceptionMessageMatches('/\A' . \preg_quote('PayPal Order ID does not exist in the request. The payment method ' . ACDCHandler::class . ' requires a prepared PayPal order.', '/') . '\z/');
        $this->handler->finalize(new Request([]), $paymentTransaction, $context);
    }

    #[DataProvider('cancellationDecisionProvider')]
    public function testFinalizeWithCancelChecksPayPalBeforeCancelling(string $stateName, bool $cancellationAllowed): void
    {
        $context = Context::createDefaultContext();
        $paymentTransaction = new PaymentTransactionStruct('orderTransactionId', 'returnUrl');
        $order = (new OrderEntity())->assign(['id' => 'orderId', 'salesChannelId' => 'salesChannelId']);
        $order->setSalesChannelId('salesChannelId');
        $transaction = new OrderTransactionEntity();
        $transaction->setId('orderTransactionId');
        $transaction->setOrder($order);
        $transaction->setCustomFields([
            SwagPayPal::ORDER_TRANSACTION_CUSTOM_FIELDS_PAYPAL_ORDER_ID => 'paypalOrderId',
        ]);
        $state = new StateMachineStateEntity();
        $state->setTechnicalName($stateName);
        $transaction->setStateMachineState($state);
        $this->orderTransactionRepository->addSearch([$transaction]);

        $this->orderExecuteService
            ->expects($this->once())
            ->method('isCancellationAllowed')
            ->with('paypalOrderId', 'salesChannelId')
            ->willReturn($cancellationAllowed);
        $this->orderExecuteService->expects($this->never())->method('captureOrAuthorizeOrder');
        $this->stateMachineRegistry->expects($this->never())->method('transition');
        $this->transactionDataService->expects($this->never())->method('setResourceId');
        $this->acdcValidator->expects($this->never())->method('validate');

        if ($cancellationAllowed) {
            $this->expectExceptionObject(PaymentException::customerCanceled(
                $transaction->getId(),
                'Customer canceled the payment on the PayPal page'
            ));
        }

        $this->handler->finalize(new Request(['cancel' => true]), $paymentTransaction, $context);
    }

    public static function cancellationDecisionProvider(): \Generator
    {
        yield 'unconfirmed payment already submitted' => [OrderTransactionStates::STATE_UNCONFIRMED, false];
        yield 'in-progress payment already submitted' => [OrderTransactionStates::STATE_IN_PROGRESS, false];
        yield 'unconfirmed payment not submitted' => [OrderTransactionStates::STATE_UNCONFIRMED, true];
        yield 'in-progress payment not submitted' => [OrderTransactionStates::STATE_IN_PROGRESS, true];
    }

    #[DataProvider('successfulTransactionStateProvider')]
    public function testFinalizeWithCancelPreservesSuccessfulTransaction(string $stateName): void
    {
        $transaction = new OrderTransactionEntity();
        $transaction->setId('orderTransactionId');
        $transaction->setOrder((new OrderEntity())->assign(['id' => 'orderId', 'salesChannelId' => 'salesChannelId']));
        $state = new StateMachineStateEntity();
        $state->setTechnicalName($stateName);
        $transaction->setStateMachineState($state);
        $this->orderTransactionRepository->addSearch([$transaction]);

        $this->orderExecuteService->expects($this->never())->method('isCancellationAllowed');
        $this->orderExecuteService->expects($this->never())->method('captureOrAuthorizeOrder');
        $this->stateMachineRegistry->expects($this->never())->method('transition');

        $this->handler->finalize(
            new Request(['cancel' => true]),
            new PaymentTransactionStruct($transaction->getId()),
            Context::createDefaultContext(),
        );
    }

    #[DataProvider('invalidPayPalOrderIdProvider')]
    public function testFinalizeWithCancelWithoutValidOrderIdPreservesTransaction(string|int|null $paypalOrderId): void
    {
        $transaction = new OrderTransactionEntity();
        $transaction->setId('orderTransactionId');
        $transaction->setOrder((new OrderEntity())->assign(['id' => 'orderId', 'salesChannelId' => 'salesChannelId']));
        $transaction->setCustomFields([
            SwagPayPal::ORDER_TRANSACTION_CUSTOM_FIELDS_PAYPAL_ORDER_ID => $paypalOrderId,
        ]);
        $state = new StateMachineStateEntity();
        $state->setTechnicalName(OrderTransactionStates::STATE_UNCONFIRMED);
        $transaction->setStateMachineState($state);
        $this->orderTransactionRepository->addSearch([$transaction]);

        $this->orderExecuteService->expects($this->never())->method('isCancellationAllowed');
        $this->orderExecuteService->expects($this->never())->method('captureOrAuthorizeOrder');
        $this->stateMachineRegistry->expects($this->never())->method('transition');

        $this->handler->finalize(
            new Request(['cancel' => true]),
            new PaymentTransactionStruct($transaction->getId()),
            Context::createDefaultContext(),
        );
    }

    public function testFinalizeValid3DSecure(): void
    {
        $paymentTransaction = new PaymentTransactionStruct('orderTransactionId', 'returnUrl');
        $context = Context::createDefaultContext();
        $order = (new OrderEntity())->assign(['id' => 'orderId', 'salesChannelId' => 'salesChannelId']);
        $order->setSalesChannelId('salesChannelId');
        $orderCustomer = new OrderCustomerEntity();
        $orderCustomer->setCustomerId('customerId');
        $order->setOrderCustomer($orderCustomer);
        $transaction = new OrderTransactionEntity();
        $transaction->setId('orderTransactionId');
        $transaction->setCustomFields([
            SwagPayPal::ORDER_TRANSACTION_CUSTOM_FIELDS_PAYPAL_ORDER_ID => 'paypalOrderId',
            // a payment with a saved card returns here after a 3D Secure challenge
            SwagPayPal::ORDER_TRANSACTION_CUSTOM_FIELDS_PAYPAL_VAULT_TOKEN_ID => 'vaultTokenId',
        ]);
        $transaction->setOrder($order);
        $payPalOrder = $this->createOrderObject();

        $this->orderTransactionRepository->addSearch([$transaction]);

        // the customer may have saved another card meanwhile
        $this->vaultTokenService
            ->expects($this->never())
            ->method('getTokenForPayment');

        $this->orderResource
            ->expects($this->once())
            ->method('get')
            ->willReturn($payPalOrder);

        $this->acdcValidator
            ->expects($this->once())
            ->method('validate')
            ->with($payPalOrder, $transaction, $context)
            ->willReturn(true);

        $this->orderExecuteService
            ->expects($this->once())
            ->method('captureOrAuthorizeOrder')
            ->with(
                $transaction->getId(),
                $payPalOrder,
                $order->getSalesChannelId(),
                $context,
                PartnerAttributionId::PAYPAL_PPCP
            )
            ->willReturn($payPalOrder);

        $this->transactionDataService
            ->expects($this->once())
            ->method('setResourceId')
            ->with($payPalOrder, $transaction->getId(), $context);

        $this->vaultTokenService
            ->expects($this->once())
            ->method('saveToken')
            ->with($paymentTransaction, $transaction, $payPalOrder->getPaymentSource()?->getCard(), $orderCustomer->getCustomerId(), $context);

        $this->vaultTokenService
            ->expects($this->once())
            ->method('saveUsedTokenToSubscriptions')
            ->with($paymentTransaction, $transaction, $context);

        $this->handler->finalize(new Request(), $paymentTransaction, $context);
    }

    public function testFinalizeFallbackButton(): void
    {
        $paymentTransaction = new PaymentTransactionStruct('orderTransactionId', 'returnUrl');
        $context = Context::createDefaultContext();
        $order = (new OrderEntity())->assign(['id' => 'orderId', 'salesChannelId' => 'salesChannelId']);
        $order->setSalesChannelId('salesChannelId');
        $orderCustomer = new OrderCustomerEntity();
        $orderCustomer->setCustomerId('customerId');
        $order->setOrderCustomer($orderCustomer);
        $transaction = new OrderTransactionEntity();
        $transaction->setId('orderTransactionId');
        $transaction->setCustomFields([
            SwagPayPal::ORDER_TRANSACTION_CUSTOM_FIELDS_PAYPAL_ORDER_ID => 'paypalOrderId',
        ]);
        $transaction->setOrder($order);
        $payPalOrder = $this->createOrderObject();
        $payPalOrder->getPaymentSource()?->setCard(null);
        $payPalOrder->getPaymentSource()?->setPaypal(new Paypal());

        $this->orderTransactionRepository->addSearch([$transaction]);

        $this->orderResource
            ->expects($this->once())
            ->method('get')
            ->willReturn($payPalOrder);

        $this->acdcValidator
            ->expects($this->never())
            ->method('validate');

        $this->orderExecuteService
            ->expects($this->once())
            ->method('captureOrAuthorizeOrder')
            ->with(
                $transaction->getId(),
                $payPalOrder,
                $order->getSalesChannelId(),
                $context,
                PartnerAttributionId::PAYPAL_PPCP
            )
            ->willReturn($payPalOrder);

        $this->transactionDataService
            ->expects($this->once())
            ->method('setResourceId')
            ->with($payPalOrder, $transaction->getId(), $context);

        $this->vaultTokenService
            ->expects($this->once())
            ->method('saveToken')
            ->with($paymentTransaction, $transaction, $payPalOrder->getPaymentSource()?->getPaypal(), $orderCustomer->getCustomerId(), $context);

        $this->handler->finalize(new Request(), $paymentTransaction, $context);
    }

    public function testRecurring(): void
    {
        if (!\class_exists(SubscriptionDefinition::class)) {
            static::markTestSkipped('Commercial is not available');
        }

        $context = Context::createDefaultContext();

        $transaction = new OrderTransactionEntity();
        $transaction->setId('orderTransactionId');
        $order = (new OrderEntity())->assign(['id' => 'orderId', 'salesChannelId' => 'salesChannelId']);
        $order->setSalesChannelId('salesChannelId');
        $orderCustomer = new OrderCustomerEntity();
        $orderCustomer->setCustomerId('customerId');
        $order->setOrderCustomer($orderCustomer);
        $transaction->setOrder($order);
        $subscription = new SubscriptionEntity();
        $subscription->setId('subscriptionId');
        $subscription->setNextSchedule(new \DateTime());
        $subscriptions = new SubscriptionCollection([$subscription]);

        $payPalOrder = $this->createOrderObject();

        $this->orderTransactionRepository->addSearch(static function (Criteria $criteria) use ($transaction): array {
            static::assertTrue($criteria->getAssociation('order.salesChannel')->hasAssociation('domains'));

            return [$transaction];
        });

        /** @deprecated tag:v11.0.0 - Condition will always be true */
        if (\class_exists(SubscriptionsRecurringDataStruct::class)) {
            $recurring = new SubscriptionsRecurringDataStruct($subscriptions);
            $paymentTransaction = new PaymentTransactionStruct('orderTransactionId', null, $recurring);

            $this->vaultTokenService
                ->expects($this->once())
                ->method('getSubscriptions')
                ->with($paymentTransaction)
                ->willReturn($subscriptions);
        } else {
            $recurring = new SubscriptionRecurringDataStruct($subscription);
            $paymentTransaction = new PaymentTransactionStruct('orderTransactionId', null, $recurring);

            $this->vaultTokenService
                ->expects($this->once())
                ->method('getSubscriptions')
                ->with($paymentTransaction)
                ->willReturn($subscriptions);
        }

        $this->transactionDataService
            ->expects($this->once())
            ->method('setOrderId')
            ->with(
                'orderTransactionId',
                'paypalOrderId',
                PartnerAttributionId::PAYPAL_PPCP,
                $order->getSalesChannelId(),
                $context
            );
        $this->transactionDataService
            ->expects($this->once())
            ->method('setResourceId')
            ->with($payPalOrder, 'orderTransactionId', $context);

        $this->orderPatchService
            ->expects($this->never())
            ->method('patchOrder');

        $this->settingsValidationService
            ->expects($this->once())
            ->method('validate')
            ->with($order->getSalesChannelId());

        $this->orderBuilder
            ->expects($this->once())
            ->method('getRecurringOrder')
            ->with($paymentTransaction, $transaction, $order, $context)
            ->willReturn($payPalOrder);

        $this->orderExecuteService
            ->expects($this->once())
            ->method('createOrder')
            ->with($transaction, $payPalOrder, $order->getSalesChannelId(), PartnerAttributionId::PAYPAL_PPCP)
            ->willReturn($payPalOrder);

        $this->orderExecuteService
            ->expects($this->once())
            ->method('captureOrAuthorizeOrder')
            ->with(
                $transaction->getId(),
                $payPalOrder,
                $order->getSalesChannelId(),
                $context,
                PartnerAttributionId::PAYPAL_PPCP
            )
            ->willReturn($payPalOrder);

        $this->vaultTokenService
            ->expects($this->once())
            ->method('saveToken')
            ->with($paymentTransaction, $transaction, $payPalOrder->getPaymentSource()?->getCard(), 'customerId', $context);

        // a renewal keeps the token of its checkout, even if it was paid with another one
        $this->vaultTokenService
            ->expects($this->never())
            ->method('saveUsedTokenToSubscriptions');

        $this->handler->recurring(
            $paymentTransaction,
            $context,
        );
    }

    public function testRecurringOfATestOrderRunsInTestMode(): void
    {
        if (!\class_exists(SubscriptionDefinition::class)) {
            static::markTestSkipped('Commercial is not available');
        }

        $testModeScope = new TestModeScope();
        $handler = new ACDCHandler(
            $this->settingsValidationService,
            $this->stateMachineRegistry,
            $this->orderExecuteService,
            $this->orderPatchService,
            $this->transactionDataService,
            $this->orderResource,
            $this->vaultTokenService,
            $this->orderTransactionRepository,
            new NullLogger(),
            $testModeScope,
            $this->orderBuilder,
            $this->acdcValidator,
        );

        $order = TestOrderFactory::createOrder();
        $order->setId('orderId');
        $order->setSalesChannelId('salesChannelId');
        $transaction = new OrderTransactionEntity();
        $transaction->setId('orderTransactionId');
        $transaction->setOrder($order);
        $this->orderTransactionRepository->addSearch([$transaction]);

        $payPalOrder = $this->createOrderObject();
        $this->vaultTokenService->method('getSubscriptions')->willReturn(new SubscriptionCollection());
        $this->orderBuilder->method('getRecurringOrder')->willReturn($payPalOrder);
        $this->orderExecuteService->method('captureOrAuthorizeOrder')->willReturn($payPalOrder);
        $this->orderExecuteService
            ->expects($this->once())
            ->method('createOrder')
            ->willReturnCallback(static function () use ($testModeScope, $payPalOrder): Order {
                static::assertTrue($testModeScope->isActive(), 'A renewal of a test subscription must be charged in the sandbox');

                return $payPalOrder;
            });

        $handler->recurring(new PaymentTransactionStruct('orderTransactionId', null), Context::createDefaultContext());

        static::assertFalse($testModeScope->isActive());
    }

    #[DataProvider('successfulTransactionStateProvider')]
    public function testRecurringRetryPersistsExistingSuccessfulPayment(string $stateName): void
    {
        if (!\class_exists(SubscriptionDefinition::class)) {
            static::markTestSkipped('Commercial is not available');
        }

        $context = Context::createDefaultContext();
        $paymentTransaction = new PaymentTransactionStruct('orderTransactionId', null);
        $paypalOrder = $this->createOrderObject();
        $order = (new OrderEntity())->assign(['id' => 'orderId', 'salesChannelId' => 'salesChannelId']);
        $order->setSalesChannelId('salesChannelId');
        $orderCustomer = new OrderCustomerEntity();
        $orderCustomer->setCustomerId('customerId');
        $order->setOrderCustomer($orderCustomer);
        $transaction = new OrderTransactionEntity();
        $transaction->setId('orderTransactionId');
        $transaction->setOrder($order);
        $transaction->setCustomFields([
            SwagPayPal::ORDER_TRANSACTION_CUSTOM_FIELDS_PAYPAL_ORDER_ID => $paypalOrder->getId(),
        ]);
        $state = new StateMachineStateEntity();
        $state->setTechnicalName($stateName);
        $transaction->setStateMachineState($state);
        $this->orderTransactionRepository->addSearch([$transaction]);

        $this->vaultTokenService->method('getSubscriptions')->willReturn(new SubscriptionCollection());
        $this->orderBuilder->expects($this->never())->method('getRecurringOrder');
        $this->orderExecuteService->expects($this->never())->method('createOrder');
        $this->transactionDataService->expects($this->never())->method('setOrderId');
        $this->orderExecuteService->expects($this->never())->method('captureOrAuthorizeOrder');
        $this->acdcValidator->expects($this->never())->method('validate');

        $this->orderResource
            ->expects($this->once())
            ->method('get')
            ->with($paypalOrder->getId(), $order->getSalesChannelId())
            ->willReturn($paypalOrder);

        $this->transactionDataService
            ->expects($this->once())
            ->method('setResourceId')
            ->with($paypalOrder, $transaction->getId(), $context);

        $this->vaultTokenService
            ->expects($this->once())
            ->method('saveToken')
            ->with($paymentTransaction, $transaction, $paypalOrder->getPaymentSource()?->getCard(), $orderCustomer->getCustomerId(), $context);

        $this->vaultTokenService
            ->expects($this->never())
            ->method('saveUsedTokenToSubscriptions');

        $this->handler->recurring($paymentTransaction, $context);
    }

    public static function successfulTransactionStateProvider(): \Generator
    {
        yield 'paid retry preserves the existing payment' => [OrderTransactionStates::STATE_PAID];
        yield 'authorized retry preserves the existing payment' => [OrderTransactionStates::STATE_AUTHORIZED];
    }

    #[DataProvider('invalidPayPalOrderIdProvider')]
    public function testRecurringRetryWithoutValidPayPalOrderIdFails(string|int|null $paypalOrderId): void
    {
        if (!\class_exists(SubscriptionDefinition::class)) {
            static::markTestSkipped('Commercial is not available');
        }

        $context = Context::createDefaultContext();
        $paymentTransaction = new PaymentTransactionStruct('orderTransactionId', null);
        $order = (new OrderEntity())->assign(['id' => 'orderId', 'salesChannelId' => 'salesChannelId']);
        $order->setSalesChannelId('salesChannelId');
        $transaction = new OrderTransactionEntity();
        $transaction->setId('orderTransactionId');
        $transaction->setOrder($order);
        $transaction->setCustomFields([
            SwagPayPal::ORDER_TRANSACTION_CUSTOM_FIELDS_PAYPAL_ORDER_ID => $paypalOrderId,
        ]);
        $state = new StateMachineStateEntity();
        $state->setTechnicalName(OrderTransactionStates::STATE_PAID);
        $transaction->setStateMachineState($state);
        $this->orderTransactionRepository->addSearch([$transaction]);

        $this->vaultTokenService->method('getSubscriptions')->willReturn(new SubscriptionCollection());
        $this->orderBuilder->expects($this->never())->method('getRecurringOrder');
        $this->orderExecuteService->expects($this->never())->method('createOrder');
        $this->orderResource->expects($this->never())->method('get');
        $this->transactionDataService->expects($this->never())->method('setOrderId');
        $this->orderExecuteService->expects($this->never())->method('captureOrAuthorizeOrder');

        $this->expectExceptionObject(CheckoutException::preparedOrderRequired(ACDCHandler::class));

        $this->handler->recurring($paymentTransaction, $context);
    }

    public static function invalidPayPalOrderIdProvider(): \Generator
    {
        yield 'missing order ID cannot start another payment' => [null];
        yield 'empty order ID cannot start another payment' => [''];
        yield 'non-string order ID cannot start another payment' => [42];
    }

    public function testRecurringMapsPayerActionRequiredToRecurringInterrupted(): void
    {
        if (!\class_exists(SubscriptionDefinition::class)) {
            static::markTestSkipped('Commercial is not available');
        }

        $context = Context::createDefaultContext();

        $transaction = new OrderTransactionEntity();
        $transaction->setId('orderTransactionId');
        $order = (new OrderEntity())->assign(['id' => 'orderId', 'orderNumber' => '10001', 'salesChannelId' => 'salesChannelId']);
        $order->setSalesChannelId('salesChannelId');
        $transaction->setOrder($order);
        $subscription = new SubscriptionEntity();
        $subscription->setId('subscriptionId');
        $subscription->setNextSchedule(new \DateTime());
        $subscriptions = new SubscriptionCollection([$subscription]);

        $payPalOrder = $this->createOrderObject();
        $this->orderTransactionRepository->addSearch([$transaction]);

        /** @deprecated tag:v11.0.0 - Condition will always be true */
        $recurring = \class_exists(SubscriptionsRecurringDataStruct::class)
            ? new SubscriptionsRecurringDataStruct($subscriptions)
            : new SubscriptionRecurringDataStruct($subscription);
        $paymentTransaction = new PaymentTransactionStruct('orderTransactionId', null, $recurring);

        $this->vaultTokenService
            ->expects($this->once())
            ->method('getSubscriptions')
            ->with($paymentTransaction)
            ->willReturn($subscriptions);

        $this->orderBuilder
            ->expects($this->once())
            ->method('getRecurringOrder')
            ->willReturn($payPalOrder);

        $this->orderExecuteService
            ->expects($this->once())
            ->method('createOrder')
            ->willReturn($payPalOrder);

        $this->orderExecuteService
            ->expects($this->once())
            ->method('captureOrAuthorizeOrder')
            ->willThrowException(PayerActionRequiredException::payerActionRequired('paypalOrderId'));

        $this->expectExceptionObject(PaymentException::recurringInterrupted(
            'orderTransactionId',
            PayerActionRequiredException::payerActionRequired('paypalOrderId')->getMessage(),
        ));

        $this->handler->setLogger($this->createPayPalLogger());

        try {
            $this->handler->recurring($paymentTransaction, $context);
        } finally {
            $this->assertPayPalLogged(LogCode::CHECKOUT_PAYMENT_FAILED, Level::Error, [Log::PAYPAL_ORDER_ID => 'paypalOrderId']);
        }
    }

    public function testRecurringWithoutSubscription(): void
    {
        $paymentTransaction = new PaymentTransactionStruct(
            'orderTransactionId',
            null,
        );

        $this->vaultTokenService
            ->expects($this->once())
            ->method('getSubscriptions')
            ->with($paymentTransaction)
            ->willReturn(null);

        $this->expectException(PaymentException::class);
        $this->expectExceptionMessageMatches('/\A' . \preg_quote('The recurring capture process was interrupted due to the following error:
Subscription not found', '/') . '\z/');
        $this->handler->recurring(
            $paymentTransaction,
            Context::createDefaultContext(),
        );
    }

    private function createVaultToken(): VaultTokenEntity
    {
        $vaultToken = new VaultTokenEntity();
        $vaultToken->setId('vaultTokenId');

        return $vaultToken;
    }

    private function createOrderTransactionWithCustomer(): OrderTransactionEntity
    {
        $order = new OrderEntity();
        $order->setSalesChannelId('salesChannelId');
        $orderCustomer = new OrderCustomerEntity();
        $orderCustomer->setCustomerId('customerId');
        $order->setOrderCustomer($orderCustomer);
        $transaction = new OrderTransactionEntity();
        $transaction->setId('orderTransactionId');
        $transaction->setOrder($order);

        return $transaction;
    }

    private function createOrderObject(?Link $link = null): Order
    {
        $order = new Order();
        $order->setId('paypalOrderId');
        $order->setLinks(new LinkCollection($link ? [$link] : []));

        $card = new Card();
        $card->setAuthenticationResult(new AuthenticationResult());
        $paymentSource = new PaymentSource();
        $paymentSource->setCard($card);

        $order->setPaymentSource($paymentSource);

        return $order;
    }
}
