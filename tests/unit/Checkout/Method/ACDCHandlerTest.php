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
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Shopware\Commercial\Subscription\Checkout\Cart\Recurring\SubscriptionRecurringDataStruct;
use Shopware\Commercial\Subscription\Checkout\Cart\Recurring\SubscriptionsRecurringDataStruct;
use Shopware\Commercial\Subscription\Entity\Subscription\SubscriptionCollection;
use Shopware\Commercial\Subscription\Entity\Subscription\SubscriptionDefinition;
use Shopware\Commercial\Subscription\Entity\Subscription\SubscriptionEntity;
use Shopware\Core\Checkout\Customer\CustomerCollection;
use Shopware\Core\Checkout\Customer\CustomerDefinition;
use Shopware\Core\Checkout\Order\Aggregate\OrderCustomer\OrderCustomerEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionDefinition;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionStateHandler;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionStates;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Checkout\Payment\Cart\PaymentTransactionStruct;
use Shopware\Core\Checkout\Payment\PaymentException;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\System\StateMachine\Aggregation\StateMachineState\StateMachineStateEntity;
use Shopware\Core\System\StateMachine\Aggregation\StateMachineTransition\StateMachineTransitionActions;
use Shopware\Core\System\StateMachine\StateMachineRegistry;
use Shopware\Core\System\StateMachine\Transition;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;
use Shopware\Core\Test\Stub\SystemConfigService\StaticSystemConfigService;
use Shopware\PayPalSDK\Struct\ConstantsV2;
use Shopware\PayPalSDK\Struct\V2\Common\Link;
use Shopware\PayPalSDK\Struct\V2\Order;
use Shopware\PayPalSDK\Struct\V2\Patch;
use Swag\PayPal\Checkout\Card\CardValidatorInterface;
use Swag\PayPal\Checkout\Card\Exception\CardValidationFailedException;
use Swag\PayPal\Checkout\CheckoutException;
use Swag\PayPal\Checkout\Exception\OrderFailedException;
use Swag\PayPal\Checkout\Payment\Exception\PayerActionRequiredException;
use Swag\PayPal\Checkout\Payment\Method\AbstractPaymentMethodHandler;
use Swag\PayPal\Checkout\Payment\Method\ACDCHandler;
use Swag\PayPal\Checkout\Payment\Service\OrderExecuteService;
use Swag\PayPal\Checkout\Payment\Service\OrderPatchService;
use Swag\PayPal\Checkout\Payment\Service\OrderTransactionService;
use Swag\PayPal\Checkout\Payment\Service\TransactionDataService;
use Swag\PayPal\Checkout\Payment\Service\VaultTokenService;
use Swag\PayPal\Checkout\TestMode\TestModeScope;
use Swag\PayPal\DataAbstractionLayer\Extension\CustomerExtension;
use Swag\PayPal\DataAbstractionLayer\VaultToken\VaultTokenCollection;
use Swag\PayPal\DataAbstractionLayer\VaultToken\VaultTokenDefinition;
use Swag\PayPal\DataAbstractionLayer\VaultToken\VaultTokenEntity;
use Swag\PayPal\OrdersApi\Builder\ACDCOrderBuilder;
use Swag\PayPal\OrdersApi\Patch\OrderNumberPatchBuilder;
use Swag\PayPal\OrdersApi\Patch\PurchaseUnitPatchBuilder;
use Swag\PayPal\RestApi\Exception\PayPalApiException;
use Swag\PayPal\RestApi\PartnerAttributionId;
use Swag\PayPal\RestApi\V2\Resource\OrderResource;
use Swag\PayPal\Setting\Exception\PayPalSettingsInvalidException;
use Swag\PayPal\Setting\Service\CredentialsUtilInterface;
use Swag\PayPal\Setting\Service\SettingsValidationServiceInterface;
use Swag\PayPal\SwagPayPal;
use Swag\PayPal\Test\Unit\_fixtures\TestOrderFactory;
use Swag\PayPal\Test\Unit\Util\Log\PayPalLogTrait;
use Swag\PayPal\Util\Log\Log;
use Swag\PayPal\Util\Log\LogCode;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(ACDCHandler::class)]
class ACDCHandlerTest extends TestCase
{
    use PayPalLogTrait;

    private const TRANSACTION_ID = 'orderTransactionId';
    private const SALES_CHANNEL_ID = 'salesChannelId';
    private const PAYMENT_METHOD_ID = 'paymentMethodId';
    private const CUSTOMER_ID = 'customerId';
    private const SUBSCRIPTION_ID = 'subscriptionId';
    private const VAULT_TOKEN_ID = 'vaultTokenId';
    private const CHECKOUT_VAULT_TOKEN_ID = 'checkoutVaultTokenId';
    private const PAYPAL_ORDER_ID = 'paypalOrderId';
    private const PAYPAL_CAPTURE_ID = 'paypalCaptureId';
    private const PAYPAL_VAULT_ID = 'paypalVaultId';
    private const PAYPAL_VAULT_CUSTOMER_ID = 'paypalVaultCustomerId';

    private const CARD = ['brand' => 'VISA', 'last_digits' => '1111'];
    private const VAULTED = ['attributes' => ['vault' => ['id' => self::PAYPAL_VAULT_ID, 'customer' => ['id' => self::PAYPAL_VAULT_CUSTOMER_ID]]]];

    private const ORDER_ID_UPDATE = [
        'id' => self::TRANSACTION_ID,
        'customFields' => [
            SwagPayPal::ORDER_TRANSACTION_CUSTOM_FIELDS_PAYPAL_ORDER_ID => self::PAYPAL_ORDER_ID,
            SwagPayPal::ORDER_TRANSACTION_CUSTOM_FIELDS_PAYPAL_PARTNER_ATTRIBUTION_ID => PartnerAttributionId::PAYPAL_PPCP,
            SwagPayPal::ORDER_TRANSACTION_CUSTOM_FIELDS_PAYPAL_IS_SANDBOX => true,
        ],
    ];
    private const VAULT_TOKEN_ID_UPDATE = [
        'id' => self::TRANSACTION_ID,
        'customFields' => [SwagPayPal::ORDER_TRANSACTION_CUSTOM_FIELDS_PAYPAL_VAULT_TOKEN_ID => self::VAULT_TOKEN_ID],
    ];
    private const RESOURCE_ID_UPDATE = [
        'id' => self::TRANSACTION_ID,
        'customFields' => [SwagPayPal::ORDER_TRANSACTION_CUSTOM_FIELDS_PAYPAL_RESOURCE_ID => self::PAYPAL_CAPTURE_ID],
    ];

    /**
     * @var StaticEntityRepository<OrderTransactionCollection>
     */
    private StaticEntityRepository $orderTransactionRepository;

    /**
     * @var StaticEntityRepository<VaultTokenCollection>
     */
    private StaticEntityRepository $vaultTokenRepository;

    /**
     * @var StaticEntityRepository<CustomerCollection>
     */
    private StaticEntityRepository $customerRepository;

    protected function setUp(): void
    {
        $this->orderTransactionRepository = new StaticEntityRepository([], new OrderTransactionDefinition());
        $this->vaultTokenRepository = new StaticEntityRepository([], new VaultTokenDefinition());
        $this->customerRepository = new StaticEntityRepository([], new CustomerDefinition());
    }

    public function testPayCapturesAPreparedOrder(): void
    {
        $context = Context::createDefaultContext();
        $paymentTransaction = new PaymentTransactionStruct(self::TRANSACTION_ID, 'returnUrl');
        $transaction = $this->createOrderTransaction(customerId: self::CUSTOMER_ID);
        $approvedOrder = $this->createPayPalOrder();
        $patch = new Patch();

        $this->orderTransactionRepository->addSearch([$transaction]);
        $this->vaultTokenRepository->addSearch(new VaultTokenCollection([$this->createVaultToken()]));

        $purchaseUnitPatchBuilder = static::createStub(PurchaseUnitPatchBuilder::class);
        $purchaseUnitPatchBuilder
            ->method('createFinalPurchaseUnitPatch')
            ->willReturnMap([[$transaction->getOrder(), $transaction, $context, false, $patch]]);

        $orderResource = $this->createMock(OrderResource::class);
        $orderResource
            ->method('get')
            ->willReturnMap([[self::PAYPAL_ORDER_ID, self::SALES_CHANNEL_ID, $approvedOrder]]);
        $orderResource
            ->expects($this->once())
            ->method('update')
            ->with([$patch], self::PAYPAL_ORDER_ID, self::SALES_CHANNEL_ID, PartnerAttributionId::PAYPAL_PPCP);
        $orderResource
            ->expects($this->once())
            ->method('capture')
            ->with(self::PAYPAL_ORDER_ID, self::SALES_CHANNEL_ID, PartnerAttributionId::PAYPAL_PPCP)
            ->willReturn($this->createCapturedPayPalOrder(paymentSource: []));

        $stateMachineRegistry = $this->createMock(StateMachineRegistry::class);
        $stateMachineRegistry
            ->expects($this->once())
            ->method('transition')
            ->with(static::equalTo(new Transition(
                OrderTransactionDefinition::ENTITY_NAME,
                self::TRANSACTION_ID,
                StateMachineTransitionActions::ACTION_PROCESS_UNCONFIRMED,
                'stateId'
            )), $context);

        $orderTransactionStateHandler = $this->createMock(OrderTransactionStateHandler::class);
        $orderTransactionStateHandler
            ->expects($this->once())
            ->method('paid')
            ->with(self::TRANSACTION_ID, $context);

        $settingsValidationService = $this->createMock(SettingsValidationServiceInterface::class);
        $settingsValidationService
            ->expects($this->once())
            ->method('validate')
            ->with(self::SALES_CHANNEL_ID);

        $cardValidator = static::createStub(CardValidatorInterface::class);
        $cardValidator
            ->method('validate')
            ->willReturnMap([[$approvedOrder, $transaction, $context, true]]);

        $handler = $this->createHandler(
            orderResource: $orderResource,
            orderTransactionStateHandler: $orderTransactionStateHandler,
            stateMachineRegistry: $stateMachineRegistry,
            settingsValidationService: $settingsValidationService,
            cardValidator: $cardValidator,
            purchaseUnitPatchBuilder: $purchaseUnitPatchBuilder,
        );

        static::assertNull($handler->pay(
            new Request([], [AbstractPaymentMethodHandler::PAYPAL_PAYMENT_ORDER_ID_INPUT_NAME => self::PAYPAL_ORDER_ID]),
            $paymentTransaction,
            $context,
            null,
        ));

        // the prepared order is paid with the card the payer entered, not the saved one
        static::assertSame([[self::ORDER_ID_UPDATE], [self::RESOURCE_ID_UPDATE]], $this->orderTransactionRepository->updates);
        static::assertSame([], $this->vaultTokenRepository->upserts);
    }

    public function testPayRethrowsPayerActionRequiredForPreparedOrderHandlers(): void
    {
        $transaction = $this->createOrderTransaction();
        $this->orderTransactionRepository->addSearch([$transaction]);

        $orderResource = $this->createMock(OrderResource::class);
        $orderResource
            ->method('get')
            ->willReturnMap([[self::PAYPAL_ORDER_ID, self::SALES_CHANNEL_ID, $this->createPayPalOrder()]]);
        $orderResource
            ->expects($this->once())
            ->method('capture')
            ->willThrowException($this->createPayerActionRequiredResponse());

        // a card payment must never be silently downgraded to a PayPal account approval
        $orderResource
            ->expects($this->never())
            ->method('confirm');

        $cardValidator = static::createStub(CardValidatorInterface::class);
        $cardValidator->method('validate')->willReturn(true);

        $this->expectException(PayerActionRequiredException::class);

        // the payer approved a prepared order and can be redirected, so only the handler itself prevents the recovery
        $this->createHandler(orderResource: $orderResource, cardValidator: $cardValidator)->pay(
            new Request([], [AbstractPaymentMethodHandler::PAYPAL_PAYMENT_ORDER_ID_INPUT_NAME => self::PAYPAL_ORDER_ID]),
            new PaymentTransactionStruct(self::TRANSACTION_ID, 'returnUrl'),
            Context::createDefaultContext(),
            null,
        );
    }

    public function testPayWithSavedCardRedirectsToThePayerAction(): void
    {
        $context = Context::createDefaultContext();
        $request = new Request();
        $paymentTransaction = new PaymentTransactionStruct(self::TRANSACTION_ID, 'returnUrl');
        $transaction = $this->createOrderTransaction(customerId: self::CUSTOMER_ID);
        $vaultToken = $this->createVaultToken();
        $payPalOrder = $this->createPayPalOrder();

        $this->orderTransactionRepository->addSearch([$transaction]);
        $this->vaultTokenRepository->addSearch(static function (Criteria $criteria) use ($vaultToken): VaultTokenCollection {
            static::assertEquals([
                new EqualsFilter('customerId', self::CUSTOMER_ID),
                new EqualsFilter('paymentMethodId', self::PAYMENT_METHOD_ID),
                new EqualsFilter('mainMapping.customerId', self::CUSTOMER_ID),
            ], $criteria->getFilters());

            return new VaultTokenCollection([$vaultToken]);
        });

        $orderBuilder = static::createStub(ACDCOrderBuilder::class);
        $orderBuilder
            ->method('getOrder')
            ->willReturnMap([[$paymentTransaction, $transaction, $transaction->getOrder(), $context, $request, $payPalOrder]]);

        $orderResource = $this->createMock(OrderResource::class);
        $orderResource
            ->expects($this->once())
            ->method('create')
            ->with(static::identicalTo($payPalOrder), self::SALES_CHANNEL_ID, PartnerAttributionId::PAYPAL_PPCP, false, self::TRANSACTION_ID)
            ->willReturn($this->createPayPalOrder([
                'status' => ConstantsV2::ORDER_PAYER_ACTION_REQUIRED,
                'links' => [['rel' => Link::RELATION_PAYER_ACTION, 'href' => 'payerAction']],
            ]));
        $orderResource
            ->expects($this->never())
            ->method('update');
        $orderResource
            ->expects($this->never())
            ->method('capture');

        $stateMachineRegistry = $this->createMock(StateMachineRegistry::class);
        $stateMachineRegistry
            ->expects($this->once())
            ->method('transition')
            ->with(static::equalTo(new Transition(
                OrderTransactionDefinition::ENTITY_NAME,
                self::TRANSACTION_ID,
                StateMachineTransitionActions::ACTION_PROCESS_UNCONFIRMED,
                'stateId'
            )), $context);

        $settingsValidationService = $this->createMock(SettingsValidationServiceInterface::class);
        $settingsValidationService
            ->expects($this->once())
            ->method('validate')
            ->with(self::SALES_CHANNEL_ID);

        $handler = $this->createHandler(
            orderResource: $orderResource,
            stateMachineRegistry: $stateMachineRegistry,
            settingsValidationService: $settingsValidationService,
            orderBuilder: $orderBuilder,
        );

        $response = $handler->pay($request, $paymentTransaction, $context, null);

        static::assertSame('payerAction', $response?->getTargetUrl());

        // finalize() saves it to the subscriptions after the 3D Secure challenge
        static::assertSame([[self::ORDER_ID_UPDATE], [self::VAULT_TOKEN_ID_UPDATE]], $this->orderTransactionRepository->updates);
    }

    public function testPayWithSavedCardSavesItsTokenToTheSubscriptions(): void
    {
        $context = Context::createDefaultContext();
        $paymentTransaction = new PaymentTransactionStruct(self::TRANSACTION_ID, 'returnUrl');
        $transaction = $this->createOrderTransaction(customerId: self::CUSTOMER_ID);
        $payPalOrder = $this->createPayPalOrder();
        $capturedOrder = $this->createCapturedPayPalOrder();

        $this->orderTransactionRepository->addSearch([$transaction]);

        $orderBuilder = static::createStub(ACDCOrderBuilder::class);
        $orderBuilder->method('getOrder')->willReturn($payPalOrder);

        $cardValidator = static::createStub(CardValidatorInterface::class);
        $cardValidator->method('validate')->willReturn(true);

        $orderResource = $this->createMock(OrderResource::class);
        $orderResource
            ->expects($this->once())
            ->method('create')
            ->willReturn($payPalOrder);
        $orderResource
            ->expects($this->once())
            ->method('capture')
            ->willReturnCallback(function () use ($capturedOrder): Order {
                static::assertSame([[self::ORDER_ID_UPDATE], [self::VAULT_TOKEN_ID_UPDATE]], $this->orderTransactionRepository->updates);

                return $capturedOrder;
            });

        $vaultTokenService = $this->createMock(VaultTokenService::class);
        $vaultTokenService
            ->method('getTokenForPayment')
            ->willReturn($this->createVaultToken());
        $vaultTokenService
            ->expects($this->once())
            ->method('saveToken')
            ->with($paymentTransaction, $transaction, static::identicalTo($capturedOrder->getPaymentSource()?->getCard()), self::CUSTOMER_ID, $context);
        $vaultTokenService
            ->expects($this->once())
            ->method('saveUsedTokenToSubscriptions')
            ->with($paymentTransaction, $transaction, $context)
            ->willReturnCallback(function () use ($transaction): void {
                static::assertSame(self::VAULT_TOKEN_ID, $transaction->getCustomFieldsValue(SwagPayPal::ORDER_TRANSACTION_CUSTOM_FIELDS_PAYPAL_VAULT_TOKEN_ID));
                static::assertSame(
                    [[self::ORDER_ID_UPDATE], [self::VAULT_TOKEN_ID_UPDATE], [self::RESOURCE_ID_UPDATE]],
                    $this->orderTransactionRepository->updates
                );
            });

        $handler = $this->createHandler(
            orderResource: $orderResource,
            vaultTokenService: $vaultTokenService,
            orderBuilder: $orderBuilder,
            cardValidator: $cardValidator,
        );

        static::assertNull($handler->pay(new Request(), $paymentTransaction, $context, null));
    }

    public function testPayWithSavedCardSavesNoTokenIfThePaymentFails(): void
    {
        $payPalOrder = $this->createPayPalOrder();

        $this->orderTransactionRepository->addSearch([$this->createOrderTransaction(customerId: self::CUSTOMER_ID)]);

        $orderBuilder = static::createStub(ACDCOrderBuilder::class);
        $orderBuilder->method('getOrder')->willReturn($payPalOrder);

        $cardValidator = static::createStub(CardValidatorInterface::class);
        $cardValidator->method('validate')->willReturn(true);

        $orderResource = $this->createMock(OrderResource::class);
        $orderResource
            ->expects($this->once())
            ->method('create')
            ->willReturn($payPalOrder);
        $orderResource
            ->expects($this->once())
            ->method('capture')
            ->willReturn($this->createCapturedPayPalOrder(captureStatus: ConstantsV2::ORDER_CAPTURE_DECLINED));

        $vaultTokenService = $this->createMock(VaultTokenService::class);
        $vaultTokenService
            ->method('getTokenForPayment')
            ->willReturn($this->createVaultToken());
        $vaultTokenService
            ->expects($this->never())
            ->method('saveToken');
        $vaultTokenService
            ->expects($this->never())
            ->method('saveUsedTokenToSubscriptions');

        $handler = $this->createHandler(
            orderResource: $orderResource,
            vaultTokenService: $vaultTokenService,
            orderBuilder: $orderBuilder,
            cardValidator: $cardValidator,
        );

        $this->expectException(OrderFailedException::class);

        $handler->pay(new Request(), new PaymentTransactionStruct(self::TRANSACTION_ID, 'returnUrl'), Context::createDefaultContext(), null);
    }

    public function testPayWithInvalidSettingsStoresAndPatchesNothing(): void
    {
        $this->orderTransactionRepository->addSearch(new OrderTransactionCollection([$this->createOrderTransaction()]));

        $settingsValidationService = $this->createMock(SettingsValidationServiceInterface::class);
        $settingsValidationService
            ->expects($this->once())
            ->method('validate')
            ->with(self::SALES_CHANNEL_ID)
            ->willThrowException(new PayPalSettingsInvalidException('clientId'));

        $orderResource = $this->createMock(OrderResource::class);
        $orderResource
            ->expects($this->never())
            ->method('update');

        $handler = $this->createHandler(orderResource: $orderResource, settingsValidationService: $settingsValidationService);

        $this->expectException(PayPalSettingsInvalidException::class);

        try {
            $handler->pay(
                new Request([], [AbstractPaymentMethodHandler::PAYPAL_PAYMENT_ORDER_ID_INPUT_NAME => self::PAYPAL_ORDER_ID]),
                new PaymentTransactionStruct(self::TRANSACTION_ID, 'returnUrl'),
                Context::createDefaultContext(),
                null,
            );
        } finally {
            static::assertSame([], $this->orderTransactionRepository->updates);
        }
    }

    public function testPayWithoutPreparedOrderOrSavedCardStoresAndPatchesNothing(): void
    {
        $this->orderTransactionRepository->addSearch([$this->createOrderTransaction()]);

        $orderResource = $this->createMock(OrderResource::class);
        $orderResource
            ->expects($this->never())
            ->method('update');

        $handler = $this->createHandler(orderResource: $orderResource);

        $this->expectException(CheckoutException::class);
        $this->expectExceptionMessageMatches('/\A' . \preg_quote('PayPal Order ID does not exist in the request. The payment method ' . ACDCHandler::class . ' requires a prepared PayPal order.', '/') . '\z/');

        try {
            $handler->pay(new Request(), new PaymentTransactionStruct(self::TRANSACTION_ID, 'returnUrl'), Context::createDefaultContext(), null);
        } finally {
            static::assertSame([], $this->orderTransactionRepository->updates);
        }
    }

    public function testFinalizeDoesNotCaptureACardThatFailedValidation(): void
    {
        $context = Context::createDefaultContext();
        $transaction = $this->createOrderTransaction([SwagPayPal::ORDER_TRANSACTION_CUSTOM_FIELDS_PAYPAL_ORDER_ID => self::PAYPAL_ORDER_ID]);
        $paypalOrder = $this->createPayPalOrder();

        $this->orderTransactionRepository->addSearch([$transaction]);

        $orderResource = $this->createMock(OrderResource::class);
        $orderResource
            ->method('get')
            ->willReturnMap([[self::PAYPAL_ORDER_ID, self::SALES_CHANNEL_ID, $paypalOrder]]);
        $orderResource
            ->expects($this->never())
            ->method('capture');

        $cardValidator = static::createStub(CardValidatorInterface::class);
        $cardValidator
            ->method('validate')
            ->willReturnMap([[$paypalOrder, $transaction, $context, false]]);

        $this->expectException(CardValidationFailedException::class);
        $this->expectExceptionMessageMatches('/\A' . \preg_quote('Credit card validation failed, 3D secure was not validated.', '/') . '\z/');

        $this->createHandler(orderResource: $orderResource, cardValidator: $cardValidator)->finalize(
            new Request(),
            new PaymentTransactionStruct(self::TRANSACTION_ID, 'returnUrl'),
            $context,
        );
    }

    public function testFinalizeWithoutPayPalOrderFails(): void
    {
        $this->orderTransactionRepository->addSearch([$this->createOrderTransaction()]);

        $this->expectException(CheckoutException::class);
        $this->expectExceptionMessageMatches('/\A' . \preg_quote('PayPal Order ID does not exist in the request. The payment method ' . ACDCHandler::class . ' requires a prepared PayPal order.', '/') . '\z/');

        $this->createHandler()->finalize(
            new Request([]),
            new PaymentTransactionStruct(self::TRANSACTION_ID, 'returnUrl'),
            Context::createDefaultContext(),
        );
    }

    #[DataProvider('cancellationDecisionProvider')]
    public function testFinalizeWithCancelChecksPayPalBeforeCancelling(string $stateName, string $paypalOrderStatus, bool $isCancelled): void
    {
        $this->orderTransactionRepository->addSearch([$this->createOrderTransaction(
            [SwagPayPal::ORDER_TRANSACTION_CUSTOM_FIELDS_PAYPAL_ORDER_ID => self::PAYPAL_ORDER_ID],
            $stateName,
        )]);

        $orderResource = $this->createMock(OrderResource::class);
        $orderResource
            ->method('get')
            ->willReturnMap([[self::PAYPAL_ORDER_ID, self::SALES_CHANNEL_ID, $this->createPayPalOrder(['status' => $paypalOrderStatus])]]);
        $orderResource->expects($this->never())->method('capture');

        $stateMachineRegistry = $this->createMock(StateMachineRegistry::class);
        $stateMachineRegistry->expects($this->never())->method('transition');

        $orderTransactionStateHandler = $this->createMock(OrderTransactionStateHandler::class);
        $orderTransactionStateHandler->expects($this->never())->method(static::anything());

        $handler = $this->createHandler(
            orderResource: $orderResource,
            orderTransactionStateHandler: $orderTransactionStateHandler,
            stateMachineRegistry: $stateMachineRegistry,
        );

        if ($isCancelled) {
            $this->expectExceptionObject(PaymentException::customerCanceled(
                self::TRANSACTION_ID,
                'Customer canceled the payment on the PayPal page'
            ));
        }

        try {
            $handler->finalize(new Request(['cancel' => true]), new PaymentTransactionStruct(self::TRANSACTION_ID, 'returnUrl'), Context::createDefaultContext());
        } finally {
            static::assertSame([], $this->orderTransactionRepository->updates);
        }
    }

    public static function cancellationDecisionProvider(): \Generator
    {
        yield 'unconfirmed payment already submitted' => [OrderTransactionStates::STATE_UNCONFIRMED, ConstantsV2::ORDER_APPROVED, false];
        yield 'in-progress payment already submitted' => [OrderTransactionStates::STATE_IN_PROGRESS, ConstantsV2::ORDER_APPROVED, false];
        yield 'unconfirmed payment not submitted' => [OrderTransactionStates::STATE_UNCONFIRMED, ConstantsV2::ORDER_CREATED, true];
        yield 'in-progress payment not submitted' => [OrderTransactionStates::STATE_IN_PROGRESS, ConstantsV2::ORDER_CREATED, true];
    }

    #[DataProvider('successfulTransactionStateProvider')]
    public function testFinalizeWithCancelPreservesSuccessfulTransaction(string $stateName): void
    {
        $this->orderTransactionRepository->addSearch([$this->createOrderTransaction(
            [SwagPayPal::ORDER_TRANSACTION_CUSTOM_FIELDS_PAYPAL_ORDER_ID => self::PAYPAL_ORDER_ID],
            $stateName,
        )]);

        $orderResource = $this->createMock(OrderResource::class);
        $orderResource->method('get')->willReturn($this->createPayPalOrder(['status' => ConstantsV2::ORDER_CREATED]));
        $orderResource->expects($this->never())->method('capture');

        $stateMachineRegistry = $this->createMock(StateMachineRegistry::class);
        $stateMachineRegistry->expects($this->never())->method('transition');

        $orderTransactionStateHandler = $this->createMock(OrderTransactionStateHandler::class);
        $orderTransactionStateHandler->expects($this->never())->method(static::anything());

        $handler = $this->createHandler(
            orderResource: $orderResource,
            orderTransactionStateHandler: $orderTransactionStateHandler,
            stateMachineRegistry: $stateMachineRegistry,
        );

        $handler->finalize(
            new Request(['cancel' => true]),
            new PaymentTransactionStruct(self::TRANSACTION_ID),
            Context::createDefaultContext(),
        );

        static::assertSame([], $this->orderTransactionRepository->updates);
    }

    #[DataProvider('invalidPayPalOrderIdProvider')]
    public function testFinalizeWithCancelWithoutValidOrderIdPreservesTransaction(string|int|null $paypalOrderId): void
    {
        $this->orderTransactionRepository->addSearch([$this->createOrderTransaction(
            [SwagPayPal::ORDER_TRANSACTION_CUSTOM_FIELDS_PAYPAL_ORDER_ID => $paypalOrderId],
            OrderTransactionStates::STATE_UNCONFIRMED,
        )]);

        $orderResource = $this->createMock(OrderResource::class);
        $orderResource->method('get')->willReturn($this->createPayPalOrder(['status' => ConstantsV2::ORDER_CREATED]));
        $orderResource->expects($this->never())->method('capture');

        $stateMachineRegistry = $this->createMock(StateMachineRegistry::class);
        $stateMachineRegistry->expects($this->never())->method('transition');

        $orderTransactionStateHandler = $this->createMock(OrderTransactionStateHandler::class);
        $orderTransactionStateHandler->expects($this->never())->method(static::anything());

        $handler = $this->createHandler(
            orderResource: $orderResource,
            orderTransactionStateHandler: $orderTransactionStateHandler,
            stateMachineRegistry: $stateMachineRegistry,
        );

        $handler->finalize(
            new Request(['cancel' => true]),
            new PaymentTransactionStruct(self::TRANSACTION_ID),
            Context::createDefaultContext(),
        );

        static::assertSame([], $this->orderTransactionRepository->updates);
    }

    public function testFinalizeCapturesAValidatedCardAndSavesItsTokens(): void
    {
        $context = Context::createDefaultContext();
        $paymentTransaction = new PaymentTransactionStruct(self::TRANSACTION_ID, 'returnUrl');
        $transaction = $this->createOrderTransaction([
            SwagPayPal::ORDER_TRANSACTION_CUSTOM_FIELDS_PAYPAL_ORDER_ID => self::PAYPAL_ORDER_ID,
            // a payment with a saved card returns here after a 3D Secure challenge
            SwagPayPal::ORDER_TRANSACTION_CUSTOM_FIELDS_PAYPAL_VAULT_TOKEN_ID => self::VAULT_TOKEN_ID,
        ], customerId: self::CUSTOMER_ID);
        $approvedOrder = $this->createPayPalOrder();
        $capturedOrder = $this->createCapturedPayPalOrder();

        $this->orderTransactionRepository->addSearch([$transaction]);

        $orderResource = $this->createMock(OrderResource::class);
        $orderResource
            ->method('get')
            ->willReturnMap([[self::PAYPAL_ORDER_ID, self::SALES_CHANNEL_ID, $approvedOrder]]);
        $orderResource
            ->expects($this->once())
            ->method('capture')
            ->with(self::PAYPAL_ORDER_ID, self::SALES_CHANNEL_ID, PartnerAttributionId::PAYPAL_PPCP)
            ->willReturn($capturedOrder);

        $orderTransactionStateHandler = $this->createMock(OrderTransactionStateHandler::class);
        $orderTransactionStateHandler
            ->expects($this->once())
            ->method('paid')
            ->with(self::TRANSACTION_ID, $context);

        $cardValidator = static::createStub(CardValidatorInterface::class);
        $cardValidator
            ->method('validate')
            ->willReturnMap([[$approvedOrder, $transaction, $context, true]]);

        $vaultTokenService = $this->createMock(VaultTokenService::class);

        // the customer may have saved another card meanwhile
        $vaultTokenService
            ->expects($this->never())
            ->method('getTokenForPayment');
        $vaultTokenService
            ->expects($this->once())
            ->method('saveToken')
            ->with($paymentTransaction, $transaction, static::identicalTo($capturedOrder->getPaymentSource()?->getCard()), self::CUSTOMER_ID, $context);
        $vaultTokenService
            ->expects($this->once())
            ->method('saveUsedTokenToSubscriptions')
            ->with($paymentTransaction, $transaction, $context);

        $handler = $this->createHandler(
            orderResource: $orderResource,
            orderTransactionStateHandler: $orderTransactionStateHandler,
            vaultTokenService: $vaultTokenService,
            cardValidator: $cardValidator,
        );

        $handler->finalize(new Request(), $paymentTransaction, $context);

        static::assertSame([[self::RESOURCE_ID_UPDATE]], $this->orderTransactionRepository->updates);
    }

    public function testFinalizeCapturesAFallbackPayPalPaymentWithoutCardValidation(): void
    {
        $context = Context::createDefaultContext();
        $paypal = ['email_address' => 'buyer@example.com'];

        $this->orderTransactionRepository->addSearch([$this->createOrderTransaction(
            [SwagPayPal::ORDER_TRANSACTION_CUSTOM_FIELDS_PAYPAL_ORDER_ID => self::PAYPAL_ORDER_ID],
            customerId: self::CUSTOMER_ID,
        )]);
        $this->vaultTokenRepository->addSearch([]);

        $orderResource = $this->createMock(OrderResource::class);
        $orderResource
            ->method('get')
            ->willReturnMap([[self::PAYPAL_ORDER_ID, self::SALES_CHANNEL_ID, $this->createPayPalOrder(['payment_source' => ['paypal' => $paypal]])]]);
        $orderResource
            ->expects($this->once())
            ->method('capture')
            ->with(self::PAYPAL_ORDER_ID, self::SALES_CHANNEL_ID, PartnerAttributionId::PAYPAL_PPCP)
            ->willReturn($this->createCapturedPayPalOrder(['paypal' => $paypal + self::VAULTED]));

        $orderTransactionStateHandler = $this->createMock(OrderTransactionStateHandler::class);
        $orderTransactionStateHandler
            ->expects($this->once())
            ->method('paid')
            ->with(self::TRANSACTION_ID, $context);

        $cardValidator = static::createStub(CardValidatorInterface::class);
        $cardValidator->method('validate')->willReturn(false);

        $handler = $this->createHandler(
            orderResource: $orderResource,
            orderTransactionStateHandler: $orderTransactionStateHandler,
            cardValidator: $cardValidator,
        );

        $handler->finalize(new Request(), new PaymentTransactionStruct(self::TRANSACTION_ID, 'returnUrl'), $context);

        static::assertSame([[self::RESOURCE_ID_UPDATE]], $this->orderTransactionRepository->updates);
        $this->assertVaultTokenSavedForCustomer('buyer@example.com');
    }

    public function testRecurringCapturesANewOrderWithoutThePayer(): void
    {
        if (!\class_exists(SubscriptionDefinition::class)) {
            static::markTestSkipped('Commercial is not available');
        }

        $context = Context::createDefaultContext();
        $paymentTransaction = $this->createSubscriptionPayment();
        $transaction = $this->createOrderTransaction(
            [SwagPayPal::ORDER_TRANSACTION_CUSTOM_FIELDS_PAYPAL_VAULT_TOKEN_ID => self::CHECKOUT_VAULT_TOKEN_ID],
            customerId: self::CUSTOMER_ID,
        );
        $payPalOrder = $this->createPayPalOrder();

        $this->orderTransactionRepository->addSearch(static function (Criteria $criteria) use ($transaction): array {
            static::assertTrue($criteria->getAssociation('order.salesChannel')->hasAssociation('domains'));

            return [$transaction];
        });
        $this->vaultTokenRepository->addSearch([]);
        /** @var StaticEntityRepository<SubscriptionCollection> $subscriptionRepository */
        $subscriptionRepository = new StaticEntityRepository([], new SubscriptionDefinition());

        $orderBuilder = static::createStub(ACDCOrderBuilder::class);
        $orderBuilder
            ->method('getRecurringOrder')
            ->willReturnMap([[$paymentTransaction, $transaction, $transaction->getOrder(), $context, $payPalOrder]]);

        $orderResource = $this->createMock(OrderResource::class);
        $orderResource
            ->expects($this->once())
            ->method('create')
            ->with(static::identicalTo($payPalOrder), self::SALES_CHANNEL_ID, PartnerAttributionId::PAYPAL_PPCP, false, self::TRANSACTION_ID)
            ->willReturn($payPalOrder);
        $orderResource
            ->expects($this->once())
            ->method('capture')
            ->with(self::PAYPAL_ORDER_ID, self::SALES_CHANNEL_ID, PartnerAttributionId::PAYPAL_PPCP)
            ->willReturn($this->createCapturedPayPalOrder(['card' => self::CARD + self::VAULTED]));
        $orderResource
            ->expects($this->never())
            ->method('update');

        $orderTransactionStateHandler = $this->createMock(OrderTransactionStateHandler::class);
        $orderTransactionStateHandler
            ->expects($this->once())
            ->method('paid')
            ->with(self::TRANSACTION_ID, $context);

        $settingsValidationService = $this->createMock(SettingsValidationServiceInterface::class);
        $settingsValidationService
            ->expects($this->once())
            ->method('validate')
            ->with(self::SALES_CHANNEL_ID);

        $handler = $this->createHandler(
            orderResource: $orderResource,
            orderTransactionStateHandler: $orderTransactionStateHandler,
            settingsValidationService: $settingsValidationService,
            orderBuilder: $orderBuilder,
            subscriptionRepository: $subscriptionRepository,
        );

        $handler->recurring($paymentTransaction, $context);

        static::assertSame([[self::ORDER_ID_UPDATE], [self::RESOURCE_ID_UPDATE]], $this->orderTransactionRepository->updates);

        // a renewal keeps the token of its checkout, even if it was paid with another one
        static::assertSame(
            [[$this->createSubscriptionTokenUpsert($this->assertVaultTokenSavedForCustomer('Visa **1111'))]],
            $subscriptionRepository->upserts
        );
    }

    public function testRecurringOfATestOrderRunsInTestMode(): void
    {
        if (!\class_exists(SubscriptionDefinition::class)) {
            static::markTestSkipped('Commercial is not available');
        }

        $testModeScope = new TestModeScope();
        $transaction = $this->createOrderTransaction();
        $transaction->setOrder(TestOrderFactory::createOrder()->assign(['id' => 'orderId', 'salesChannelId' => self::SALES_CHANNEL_ID]));
        $this->orderTransactionRepository->addSearch([$transaction]);
        /** @var StaticEntityRepository<SubscriptionCollection> $subscriptionRepository */
        $subscriptionRepository = new StaticEntityRepository([], new SubscriptionDefinition());

        $payPalOrder = $this->createPayPalOrder();
        $orderBuilder = static::createStub(ACDCOrderBuilder::class);
        $orderBuilder->method('getRecurringOrder')->willReturn($payPalOrder);

        $orderResource = $this->createMock(OrderResource::class);
        $orderResource
            ->expects($this->once())
            ->method('create')
            ->willReturnCallback(static function () use ($testModeScope, $payPalOrder): Order {
                static::assertTrue($testModeScope->isActive(), 'A renewal of a test subscription must be charged in the sandbox');

                return $payPalOrder;
            });
        $orderResource->method('capture')->willReturn($this->createCapturedPayPalOrder());

        $this->createHandler(
            orderResource: $orderResource,
            orderBuilder: $orderBuilder,
            subscriptionRepository: $subscriptionRepository,
            testModeScope: $testModeScope,
        )->recurring($this->createSubscriptionPayment(), Context::createDefaultContext());

        static::assertFalse($testModeScope->isActive());
    }

    #[DataProvider('successfulTransactionStateProvider')]
    public function testRecurringRetryPersistsExistingSuccessfulPayment(string $stateName): void
    {
        if (!\class_exists(SubscriptionDefinition::class)) {
            static::markTestSkipped('Commercial is not available');
        }

        $this->orderTransactionRepository->addSearch([$this->createOrderTransaction([
            SwagPayPal::ORDER_TRANSACTION_CUSTOM_FIELDS_PAYPAL_ORDER_ID => self::PAYPAL_ORDER_ID,
            SwagPayPal::ORDER_TRANSACTION_CUSTOM_FIELDS_PAYPAL_VAULT_TOKEN_ID => self::CHECKOUT_VAULT_TOKEN_ID,
        ], $stateName, self::CUSTOMER_ID)]);
        $this->vaultTokenRepository->addSearch([]);
        /** @var StaticEntityRepository<SubscriptionCollection> $subscriptionRepository */
        $subscriptionRepository = new StaticEntityRepository([], new SubscriptionDefinition());

        $orderResource = $this->createMock(OrderResource::class);
        $orderResource
            ->method('get')
            ->willReturnMap([[self::PAYPAL_ORDER_ID, self::SALES_CHANNEL_ID, $this->createCapturedPayPalOrder(['card' => self::CARD + self::VAULTED])]]);
        $orderResource->expects($this->never())->method('create');
        $orderResource->expects($this->never())->method('capture');

        $orderTransactionStateHandler = $this->createMock(OrderTransactionStateHandler::class);
        $orderTransactionStateHandler->expects($this->never())->method(static::anything());

        $cardValidator = static::createStub(CardValidatorInterface::class);
        $cardValidator->method('validate')->willReturn(false);

        $handler = $this->createHandler(
            orderResource: $orderResource,
            orderTransactionStateHandler: $orderTransactionStateHandler,
            cardValidator: $cardValidator,
            subscriptionRepository: $subscriptionRepository,
        );

        $handler->recurring($this->createSubscriptionPayment(), Context::createDefaultContext());

        static::assertSame([[self::RESOURCE_ID_UPDATE]], $this->orderTransactionRepository->updates);
        static::assertSame(
            [[$this->createSubscriptionTokenUpsert($this->assertVaultTokenSavedForCustomer('Visa **1111'))]],
            $subscriptionRepository->upserts
        );
    }

    public static function successfulTransactionStateProvider(): \Generator
    {
        yield 'paid retry preserves the existing payment' => [OrderTransactionStates::STATE_PAID];
        yield 'authorized retry preserves the existing payment' => [OrderTransactionStates::STATE_AUTHORIZED];
    }

    #[DataProvider('recordedEnvironmentProvider')]
    public function testRecurringRetryOfATestOrderFetchesThePayPalOrderWhereItWasCreated(bool $isSandbox): void
    {
        if (!\class_exists(SubscriptionDefinition::class)) {
            static::markTestSkipped('Commercial is not available');
        }

        $testModeScope = new TestModeScope();
        $transaction = $this->createOrderTransaction([
            SwagPayPal::ORDER_TRANSACTION_CUSTOM_FIELDS_PAYPAL_ORDER_ID => self::PAYPAL_ORDER_ID,
            SwagPayPal::ORDER_TRANSACTION_CUSTOM_FIELDS_PAYPAL_IS_SANDBOX => $isSandbox,
        ], OrderTransactionStates::STATE_PAID);
        $transaction->setOrder(TestOrderFactory::createOrder()->assign(['id' => 'orderId', 'salesChannelId' => self::SALES_CHANNEL_ID]));
        $this->orderTransactionRepository->addSearch([$transaction]);

        $orderResource = $this->createMock(OrderResource::class);
        $orderResource
            ->expects($this->once())
            ->method('get')
            ->willReturnCallback(function () use ($testModeScope, $isSandbox): Order {
                static::assertSame($isSandbox, $testModeScope->isActive(), 'PayPal doesn\'t know the order in the other environment');

                return $this->createCapturedPayPalOrder();
            });
        $orderResource->expects($this->never())->method('capture');

        $this->createHandler(orderResource: $orderResource, testModeScope: $testModeScope)
            ->recurring($this->createSubscriptionPayment(), Context::createDefaultContext());

        static::assertSame([[self::RESOURCE_ID_UPDATE]], $this->orderTransactionRepository->updates);
        static::assertFalse($testModeScope->isActive());
    }

    public static function recordedEnvironmentProvider(): \Generator
    {
        yield 'sandbox' => [true];
        yield 'live, by a plugin version without test orders' => [false];
    }

    #[DataProvider('invalidPayPalOrderIdProvider')]
    public function testRecurringRetryWithoutValidPayPalOrderIdFails(string|int|null $paypalOrderId): void
    {
        if (!\class_exists(SubscriptionDefinition::class)) {
            static::markTestSkipped('Commercial is not available');
        }

        $this->orderTransactionRepository->addSearch([$this->createOrderTransaction(
            [SwagPayPal::ORDER_TRANSACTION_CUSTOM_FIELDS_PAYPAL_ORDER_ID => $paypalOrderId],
            OrderTransactionStates::STATE_PAID,
        )]);

        $orderResource = $this->createMock(OrderResource::class);
        $orderResource->expects($this->never())->method('create');
        $orderResource->expects($this->never())->method('capture');

        $handler = $this->createHandler(orderResource: $orderResource);

        $this->expectExceptionObject(CheckoutException::preparedOrderRequired(ACDCHandler::class));

        try {
            $handler->recurring($this->createSubscriptionPayment(), Context::createDefaultContext());
        } finally {
            static::assertSame([], $this->orderTransactionRepository->updates);
        }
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

        $payPalOrder = $this->createPayPalOrder();

        $this->orderTransactionRepository->addSearch([$this->createOrderTransaction()]);

        $orderBuilder = static::createStub(ACDCOrderBuilder::class);
        $orderBuilder->method('getRecurringOrder')->willReturn($payPalOrder);

        $orderResource = $this->createMock(OrderResource::class);
        $orderResource
            ->expects($this->once())
            ->method('create')
            ->willReturn($payPalOrder);
        $orderResource
            ->expects($this->once())
            ->method('capture')
            ->willThrowException($this->createPayerActionRequiredResponse());

        $handler = $this->createHandler(orderResource: $orderResource, orderBuilder: $orderBuilder);
        $handler->setLogger($this->createPayPalLogger());

        $this->expectExceptionObject(PaymentException::recurringInterrupted(
            self::TRANSACTION_ID,
            PayerActionRequiredException::payerActionRequired(self::PAYPAL_ORDER_ID)->getMessage(),
        ));

        try {
            $handler->recurring($this->createSubscriptionPayment(), Context::createDefaultContext());
        } finally {
            $this->assertPayPalLogged(LogCode::CHECKOUT_PAYMENT_FAILED, Level::Error, [Log::PAYPAL_ORDER_ID => self::PAYPAL_ORDER_ID]);
        }
    }

    public function testRecurringWithoutSubscriptionFails(): void
    {
        $this->expectException(PaymentException::class);
        $this->expectExceptionMessageMatches('/\A' . \preg_quote('The recurring capture process was interrupted due to the following error:
Subscription not found', '/') . '\z/');

        $this->createHandler()->recurring(
            new PaymentTransactionStruct(self::TRANSACTION_ID, null),
            Context::createDefaultContext(),
        );
    }

    /**
     * @param StaticEntityRepository<SubscriptionCollection>|null $subscriptionRepository
     */
    private function createHandler(
        ?OrderResource $orderResource = null,
        ?OrderTransactionStateHandler $orderTransactionStateHandler = null,
        ?StateMachineRegistry $stateMachineRegistry = null,
        ?SettingsValidationServiceInterface $settingsValidationService = null,
        ?VaultTokenService $vaultTokenService = null,
        ?ACDCOrderBuilder $orderBuilder = null,
        ?CardValidatorInterface $cardValidator = null,
        ?PurchaseUnitPatchBuilder $purchaseUnitPatchBuilder = null,
        ?StaticEntityRepository $subscriptionRepository = null,
        ?TestModeScope $testModeScope = null,
    ): ACDCHandler {
        $orderResource ??= static::createStub(OrderResource::class);
        $testModeScope ??= new TestModeScope();
        $credentialsUtil = static::createStub(CredentialsUtilInterface::class);
        $credentialsUtil->method('isSandbox')->willReturnMap([[self::SALES_CHANNEL_ID, true]]);

        return new ACDCHandler(
            $settingsValidationService ?? static::createStub(SettingsValidationServiceInterface::class),
            $stateMachineRegistry ?? static::createStub(StateMachineRegistry::class),
            new OrderExecuteService(
                $orderResource,
                $orderTransactionStateHandler ?? static::createStub(OrderTransactionStateHandler::class),
                new OrderNumberPatchBuilder(),
                new NullLogger(),
            ),
            new OrderPatchService(
                new StaticSystemConfigService(),
                $purchaseUnitPatchBuilder ?? static::createStub(PurchaseUnitPatchBuilder::class),
                $orderResource,
            ),
            new TransactionDataService(
                $this->orderTransactionRepository,
                $credentialsUtil,
                static::createStub(OrderTransactionService::class),
            ),
            $orderResource,
            $vaultTokenService ?? new VaultTokenService($this->vaultTokenRepository, $this->customerRepository, $subscriptionRepository, $testModeScope),
            $this->orderTransactionRepository,
            new NullLogger(),
            $testModeScope,
            $orderBuilder ?? static::createStub(ACDCOrderBuilder::class),
            $cardValidator ?? static::createStub(CardValidatorInterface::class),
        );
    }

    private function assertVaultTokenSavedForCustomer(string $identifier): string
    {
        $vaultToken = $this->vaultTokenRepository->upserts[0][0] ?? null;
        static::assertIsArray($vaultToken);
        $vaultTokenId = $vaultToken['id'] ?? null;
        static::assertIsString($vaultTokenId);

        static::assertSame([[[
            'id' => $vaultTokenId,
            'token' => self::PAYPAL_VAULT_ID,
            'tokenCustomer' => self::PAYPAL_VAULT_CUSTOMER_ID,
            'paymentMethodId' => self::PAYMENT_METHOD_ID,
            'identifier' => $identifier,
            'customerId' => self::CUSTOMER_ID,
        ]]], $this->vaultTokenRepository->upserts);
        static::assertSame([[[
            'id' => self::CUSTOMER_ID,
            CustomerExtension::CUSTOMER_VAULT_TOKEN_MAPPING_EXTENSION => [[
                'customerId' => self::CUSTOMER_ID,
                'paymentMethodId' => self::PAYMENT_METHOD_ID,
                'tokenId' => $vaultTokenId,
            ]],
        ]]], $this->customerRepository->upserts);

        return $vaultTokenId;
    }

    /**
     * @return array<string, mixed>
     */
    private function createSubscriptionTokenUpsert(string $vaultTokenId): array
    {
        return [
            'id' => self::SUBSCRIPTION_ID,
            'customFields' => [\sprintf(VaultTokenService::CUSTOM_FIELD_SUBSCRIPTION_VAULT, self::PAYMENT_METHOD_ID) => $vaultTokenId],
        ];
    }

    private function createSubscriptionPayment(): PaymentTransactionStruct
    {
        $subscription = new SubscriptionEntity();
        $subscription->setId(self::SUBSCRIPTION_ID);
        $subscription->setNextSchedule(new \DateTime());

        /** @deprecated tag:v11.0.0 - Condition will always be true */
        $recurring = \class_exists(SubscriptionsRecurringDataStruct::class)
            ? new SubscriptionsRecurringDataStruct(new SubscriptionCollection([$subscription]))
            : new SubscriptionRecurringDataStruct($subscription);

        return new PaymentTransactionStruct(self::TRANSACTION_ID, null, $recurring);
    }

    private function createVaultToken(): VaultTokenEntity
    {
        $vaultToken = new VaultTokenEntity();
        $vaultToken->setId(self::VAULT_TOKEN_ID);

        return $vaultToken;
    }

    /**
     * @param array<string, mixed> $customFields
     */
    private function createOrderTransaction(array $customFields = [], ?string $stateName = null, ?string $customerId = null): OrderTransactionEntity
    {
        $order = new OrderEntity();
        $order->setId('orderId');
        $order->setOrderNumber('10001');
        $order->setSalesChannelId(self::SALES_CHANNEL_ID);

        if ($customerId !== null) {
            $orderCustomer = new OrderCustomerEntity();
            $orderCustomer->setCustomerId($customerId);
            $order->setOrderCustomer($orderCustomer);
        }

        $transaction = new OrderTransactionEntity();
        $transaction->setId(self::TRANSACTION_ID);
        $transaction->setPaymentMethodId(self::PAYMENT_METHOD_ID);
        $transaction->setOrder($order);
        $transaction->setCustomFields($customFields);

        if ($stateName !== null) {
            $state = new StateMachineStateEntity();
            $state->setTechnicalName($stateName);
            $transaction->setStateMachineState($state);
        }

        return $transaction;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function createPayPalOrder(array $data = []): Order
    {
        return (new Order())->assign(\array_replace([
            'id' => self::PAYPAL_ORDER_ID,
            'intent' => ConstantsV2::INTENT_CAPTURE,
            'status' => ConstantsV2::ORDER_APPROVED,
            'payment_source' => ['card' => self::CARD],
            'purchase_units' => [['reference_id' => 'default']],
        ], $data));
    }

    /**
     * @param array<string, mixed> $paymentSource
     */
    private function createCapturedPayPalOrder(array $paymentSource = ['card' => self::CARD], string $captureStatus = ConstantsV2::ORDER_CAPTURE_COMPLETED): Order
    {
        return $this->createPayPalOrder([
            'status' => ConstantsV2::ORDER_COMPLETED,
            'payment_source' => $paymentSource,
            'purchase_units' => [[
                'reference_id' => 'default',
                'payments' => ['captures' => [['id' => self::PAYPAL_CAPTURE_ID, 'status' => $captureStatus]]],
            ]],
        ]);
    }

    private function createPayerActionRequiredResponse(): PayPalApiException
    {
        return new PayPalApiException(
            'UNPROCESSABLE_ENTITY',
            'The payer must approve the changed order.',
            Response::HTTP_UNPROCESSABLE_ENTITY,
            PayerActionRequiredException::ISSUE_PAYER_ACTION_REQUIRED,
        );
    }
}
