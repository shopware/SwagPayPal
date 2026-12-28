<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Checkout\Payment\Method;

use Psr\Http\Client\ClientExceptionInterface;
use Psr\Log\LoggerAwareInterface;
use Psr\Log\LoggerAwareTrait;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionDefinition;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionStates;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Checkout\Payment\Cart\PaymentHandler\AbstractPaymentHandler;
use Shopware\Core\Checkout\Payment\Cart\PaymentHandler\PaymentHandlerType;
use Shopware\Core\Checkout\Payment\Cart\PaymentTransactionStruct;
use Shopware\Core\Checkout\Payment\PaymentException;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Struct\Struct;
use Shopware\Core\System\StateMachine\Aggregation\StateMachineTransition\StateMachineTransitionActions;
use Shopware\Core\System\StateMachine\StateMachineRegistry;
use Shopware\Core\System\StateMachine\Transition;
use Shopware\PayPalSDK\Contract\Struct\V2\Order\PaymentSource\VaultablePaymentSourceInterface;
use Shopware\PayPalSDK\Struct\V2\Common\Link;
use Shopware\PayPalSDK\Struct\V2\Order;
use Shopware\PayPalSDK\Struct\V2\Order\PaymentSource\AbstractPaymentSource;
use Shopware\PayPalSDK\Struct\V2\Order\PaymentSource\Common\ExperienceContext;
use Swag\PayPal\Checkout\CheckoutException;
use Swag\PayPal\Checkout\Payment\Exception\PayerActionRequiredException;
use Swag\PayPal\Checkout\Payment\Service\OrderExecuteService;
use Swag\PayPal\Checkout\Payment\Service\OrderPatchService;
use Swag\PayPal\Checkout\Payment\Service\TransactionDataService;
use Swag\PayPal\Checkout\Payment\Service\VaultTokenService;
use Swag\PayPal\Checkout\TestMode\TestModeScope;
use Swag\PayPal\OrdersApi\Builder\AbstractOrderBuilder;
use Swag\PayPal\RestApi\Exception\PayPalApiException;
use Swag\PayPal\RestApi\PartnerAttributionId;
use Swag\PayPal\RestApi\V2\Resource\OrderResource;
use Swag\PayPal\Setting\Service\SettingsValidationServiceInterface;
use Swag\PayPal\SwagPayPal;
use Swag\PayPal\Util\Log\FailureClassifier;
use Swag\PayPal\Util\Log\Log;
use Swag\PayPal\Util\Log\LogCode;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;

#[Package('checkout')]
abstract class AbstractPaymentMethodHandler extends AbstractPaymentHandler implements LoggerAwareInterface
{
    use LoggerAwareTrait;

    public const PAYPAL_PAYMENT_ORDER_ID_INPUT_NAME = 'paypalOrderId';
    public const PAYPAL_REQUEST_PARAMETER_CANCEL = 'cancel';

    private const SUCCESSFUL_TRANSACTION_STATES = [
        OrderTransactionStates::STATE_PAID,
        OrderTransactionStates::STATE_AUTHORIZED,
    ];

    /**
     * @internal
     */
    public function __construct(
        private readonly SettingsValidationServiceInterface $settingsValidationService,
        private readonly StateMachineRegistry $stateMachineRegistry,
        protected readonly OrderExecuteService $orderExecuteService,
        private readonly OrderPatchService $orderPatchService,
        protected readonly TransactionDataService $transactionDataService,
        private readonly OrderResource $orderResource,
        private readonly VaultTokenService $vaultTokenService,
        private readonly EntityRepository $orderTransactionRepository,
        LoggerInterface $logger,
        private readonly TestModeScope $testModeScope,
        private readonly AbstractOrderBuilder $orderBuilder,
    ) {
        $this->logger = $logger;
    }

    public function supports(PaymentHandlerType $type, string $paymentMethodId, Context $context): bool
    {
        return $type === PaymentHandlerType::RECURRING && $this->isVaultable();
    }

    public function pay(
        Request $request,
        PaymentTransactionStruct $transaction,
        Context $context,
        ?Struct $validateStruct,
    ): ?RedirectResponse {
        $orderTransaction = null;
        $paypalOrderId = null;

        try {
            // empty unless the payer approved a PayPal order the shop prepared for them
            $preparedOrderId = $request->request->getAlnum(self::PAYPAL_PAYMENT_ORDER_ID_INPUT_NAME);
            $paypalOrderId = $preparedOrderId;
            [$orderTransaction, $order] = $this->fetchOrderTransaction($transaction->getOrderTransactionId(), $context);

            // a test order is paid in the sandbox, whatever session it is paid in
            return $this->testModeScope->runForOrder($order, function () use ($request, $transaction, $context, $preparedOrderId, $orderTransaction, $order, &$paypalOrderId): ?RedirectResponse {
                $existingVault = $this->isVaultable() ? $this->vaultTokenService->getTokenForPayment($transaction, $orderTransaction, $order, $context, isRecurring: false) : null;
                if ($this->requirePreparedOrder() && !$paypalOrderId && !$existingVault) {
                    throw CheckoutException::preparedOrderRequired(static::class);
                }

                $this->settingsValidationService->validate($order->getSalesChannelId());

                $this->stateMachineRegistry->transition(
                    new Transition(
                        OrderTransactionDefinition::ENTITY_NAME,
                        $transaction->getOrderTransactionId(),
                        $this->getProgressTransactionState(),
                        'stateId'
                    ),
                    $context
                );

                $response = null;
                if (!$paypalOrderId) {
                    $response = $this->createPayPalOrder($request, $transaction, $orderTransaction, $order, $context);
                    $paypalOrderId = $response->getId();
                }

                $this->transactionDataService->setOrderId(
                    $transaction->getOrderTransactionId(),
                    $paypalOrderId,
                    $this->resolvePartnerAttributionId($request),
                    $order->getSalesChannelId(),
                    $context,
                );

                // the order builder pays a new order with this token, which must not be looked up again after a redirect
                $this->transactionDataService->setVaultTokenId($orderTransaction, $preparedOrderId ? null : $existingVault?->getId(), $context);

                if (!$response) {
                    $this->orderPatchService->patchOrder(
                        $order,
                        $orderTransaction,
                        $context,
                        $paypalOrderId,
                        PartnerAttributionId::PAYPAL_PPCP
                    );
                    $response = $this->orderResource->get($paypalOrderId, $order->getSalesChannelId());
                }

                if ($action = $this->resolveRedirect($response)) {
                    return new RedirectResponse($action);
                }

                try {
                    $this->executeOrder(
                        $transaction,
                        $response,
                        $order,
                        $orderTransaction,
                        $context,
                    );
                } catch (PayerActionRequiredException $e) {
                    return $this->recoverFromPayerAction($e, $request, $preparedOrderId, $transaction, $orderTransaction, $order, $context);
                }

                return null;
            });
        } catch (\Throwable $e) {
            $this->logPaymentFailure($e, $transaction, $orderTransaction, $paypalOrderId);

            throw $e;
        }
    }

    public function finalize(
        Request $request,
        PaymentTransactionStruct $transaction,
        Context $context,
    ): void {
        $orderTransaction = null;
        $paypalOrderId = null;

        try {
            [$orderTransaction, $order] = $this->fetchOrderTransaction($transaction->getOrderTransactionId(), $context);

            // a payment is finalized where it was started, whatever session it returns to
            $this->testModeScope->runForTransaction($orderTransaction, function () use ($request, $transaction, $context, $orderTransaction, $order, &$paypalOrderId): void {
                $isCancelled = $request->query->getBoolean(self::PAYPAL_REQUEST_PARAMETER_CANCEL);
                if ($isCancelled && $this->isTransactionSuccessful($orderTransaction)) {
                    return;
                }

                $paypalOrderId = $orderTransaction->getCustomFieldsValue(SwagPayPal::ORDER_TRANSACTION_CUSTOM_FIELDS_PAYPAL_ORDER_ID);
                if (!\is_string($paypalOrderId) || !$paypalOrderId) {
                    if ($isCancelled) {
                        return;
                    }

                    throw CheckoutException::preparedOrderRequired(static::class);
                }

                if ($isCancelled) {
                    if (!$this->orderExecuteService->isCancellationAllowed($paypalOrderId, $order->getSalesChannelId())) {
                        return;
                    }

                    throw PaymentException::customerCanceled(
                        $transaction->getOrderTransactionId(),
                        'Customer canceled the payment on the PayPal page'
                    );
                }

                $this->executeOrder(
                    $transaction,
                    $this->orderResource->get($paypalOrderId, $order->getSalesChannelId()),
                    $order,
                    $orderTransaction,
                    $context,
                );
            });
        } catch (\Throwable $e) {
            $this->logPaymentFailure($e, $transaction, $orderTransaction, $paypalOrderId);

            throw $e;
        }
    }

    public function recurring(PaymentTransactionStruct $transaction, Context $context): void
    {
        $orderTransaction = null;
        $paypalOrderId = null;

        try {
            if (!$this->isVaultable()) {
                parent::recurring($transaction, $context);

                return;
            }

            if (!$this->vaultTokenService->getSubscriptions($transaction)) {
                throw PaymentException::recurringInterrupted($transaction->getOrderTransactionId(), 'Subscription not found');
            }

            [$orderTransaction, $order] = $this->fetchOrderTransaction($transaction->getOrderTransactionId(), $context);

            // a renewal of a test subscription is a test order and is charged in the sandbox
            $this->testModeScope->runForOrder($order, function () use ($transaction, $context, $orderTransaction, $order, &$paypalOrderId): void {
                if ($this->isTransactionSuccessful($orderTransaction)) {
                    $paypalOrderId = $orderTransaction->getCustomFieldsValue(SwagPayPal::ORDER_TRANSACTION_CUSTOM_FIELDS_PAYPAL_ORDER_ID);
                    if (!\is_string($paypalOrderId) || !$paypalOrderId) {
                        throw CheckoutException::preparedOrderRequired(static::class);
                    }

                    // already paid, maybe live by an older plugin version
                    $this->testModeScope->runForTransaction($orderTransaction, fn (): Order => $this->executeOrder(
                        $transaction,
                        $this->orderResource->get($paypalOrderId, $order->getSalesChannelId()),
                        $order,
                        $orderTransaction,
                        $context,
                        false,
                    ));

                    return;
                }

                $this->settingsValidationService->validate($order->getSalesChannelId());
                $paypalOrder = $this->orderBuilder->getRecurringOrder($transaction, $orderTransaction, $order, $context);
                $response = $this->orderExecuteService->createOrder(
                    $orderTransaction,
                    $paypalOrder,
                    $order->getSalesChannelId(),
                    PartnerAttributionId::PAYPAL_PPCP,
                );
                $paypalOrderId = $response->getId();

                $this->transactionDataService->setOrderId(
                    $transaction->getOrderTransactionId(),
                    $paypalOrderId,
                    PartnerAttributionId::PAYPAL_PPCP,
                    $order->getSalesChannelId(),
                    $context,
                );

                try {
                    $this->executeOrder(
                        $transaction,
                        $response,
                        $order,
                        $orderTransaction,
                        $context,
                        false,
                    );
                } catch (PayerActionRequiredException $e) {
                    // no payer is present to approve
                    throw PaymentException::recurringInterrupted(
                        $transaction->getOrderTransactionId(),
                        $e->getMessage(),
                        $e,
                    );
                }
            });
        } catch (\Throwable $e) {
            $this->logPaymentFailure($e, $transaction, $orderTransaction, $paypalOrderId);

            throw $e;
        }
    }

    protected function executeOrder(PaymentTransactionStruct $transaction, Order $paypalOrder, OrderEntity $order, OrderTransactionEntity $orderTransaction, Context $context, bool $isUserPresent = true): Order
    {
        if (!$this->isPayPalOrderAlreadyExecuted($paypalOrder, $orderTransaction)) {
            // started live by an older plugin version, but not charged yet: paid again, it goes to the sandbox
            if (TestModeScope::isTestOrder($order) && !$this->testModeScope->isActive() && $paypalOrder->getPurchaseUnits()->first()?->getPayments() === null) {
                throw PaymentException::asyncFinalizeInterrupted($transaction->getOrderTransactionId(), 'A test order is not charged live');
            }

            $paypalOrder = $this->orderExecuteService->captureOrAuthorizeOrder(
                $transaction->getOrderTransactionId(),
                $paypalOrder,
                $order->getSalesChannelId(),
                $context,
                PartnerAttributionId::PAYPAL_PPCP,
            );
        }

        $this->transactionDataService->setResourceId($paypalOrder, $transaction->getOrderTransactionId(), $context);

        if (!$this->isVaultable()) {
            return $paypalOrder;
        }

        /** @var (VaultablePaymentSourceInterface&AbstractPaymentSource)|null $vaultableSource */
        $vaultableSource = $paypalOrder->getPaymentSource()?->first(VaultablePaymentSourceInterface::class);
        if (!$vaultableSource) {
            return $paypalOrder;
        }

        $customerId = $order->getOrderCustomer()?->getCustomerId();
        if (!$customerId) {
            return $paypalOrder;
        }

        $this->vaultTokenService->saveToken($transaction, $orderTransaction, $vaultableSource, $customerId, $context);

        // a payment of the customer, e.g. at checkout, decides the token the following renewals keep, even if they save another one
        if ($isUserPresent) {
            $this->vaultTokenService->saveUsedTokenToSubscriptions($transaction, $orderTransaction, $context);
        }

        return $paypalOrder;
    }

    /**
     * Reopens the approval of an order PayPal refused to capture, redirecting the payer to
     * approve it again and return into finalize.
     *
     * @see https://developer.paypal.com/docs/checkout/standard/customize/overcharge-handling/
     */
    protected function recoverFromPayerAction(
        PayerActionRequiredException $exception,
        Request $request,
        string $preparedOrderId,
        PaymentTransactionStruct $transaction,
        OrderTransactionEntity $orderTransaction,
        OrderEntity $order,
        Context $context,
    ): RedirectResponse {
        if (!$this->recoversFromPayerAction() || !$preparedOrderId || !$transaction->getReturnUrl()) {
            throw $exception;
        }

        // stripped of payment data, so no App Switch context and no vault token
        $confirmationRequest = new Request();
        $confirmationRequest->attributes->set(AbstractOrderBuilder::PRELIMINARY_ATTRIBUTE, true);

        $paymentSource = $this->orderBuilder
            ->getOrder($transaction, $orderTransaction, $order, $context, $confirmationRequest)
            ->getPaymentSource();

        if ($paymentSource === null) {
            throw $exception;
        }

        $paypal = $paymentSource->getPaypal();
        if ($paypal !== null) {
            // the prepared order already requests the vaulting; asked again, PayPal never vaults the payment method
            $paypal->setAttributes(null);

            // approved with PAY_NOW, the default, PayPal still rejects the capture with `PAYER_ACTION_REQUIRED`
            if ($paypal->isset('experienceContext')) {
                $paypal->getExperienceContext()->setUserAction(ExperienceContext::USER_ACTION_CONTINUE);
            }
        }

        $logContext = [Log::ORDER_TRANSACTION => $orderTransaction, Log::PAYPAL_ORDER_ID => $preparedOrderId];

        try {
            $confirmedOrder = $this->orderResource->confirm(
                $preparedOrderId,
                $paymentSource,
                $order->getSalesChannelId(),
                PartnerAttributionId::PAYPAL_PPCP,
            );
        } catch (PayPalApiException|ClientExceptionInterface $confirmationException) {
            // logPaymentFailure() only gets the payer action exception, so the cause is logged here
            $this->logger?->log(
                FailureClassifier::isCausedByBuyer($confirmationException) ? LogLevel::NOTICE : LogLevel::ERROR,
                'Could not send the buyer back to PayPal to approve the payment of order {orderNumber} again, the payment fails',
                Log::context(...$logContext, code: LogCode::CHECKOUT_PAYER_ACTION_RECOVERY_FAILED, exception: $confirmationException),
            );

            throw $exception;
        }

        $action = $this->resolveRedirect($confirmedOrder);
        if ($action === null) {
            throw $exception;
        }

        $this->logger?->info(
            'Redirected the buyer to PayPal to approve the payment of order {orderNumber} again',
            Log::context(...$logContext, code: LogCode::CHECKOUT_PAYER_ACTION_REDIRECT),
        );

        return new RedirectResponse($action);
    }

    /**
     * If this method returns true, a capture PayPal rejected with `PAYER_ACTION_REQUIRED` sends
     * the payer back to PayPal to approve the order again.
     */
    protected function recoversFromPayerAction(): bool
    {
        return false;
    }

    /**
     * If this method returns true, the payment handler will:
     * - be available for recurring payments
     * - attempt to save the payment source as a vault token
     */
    abstract protected function isVaultable(): bool;

    /**
     * If no PayPal order ID is provided, the payment handler will fail if this method returns true.
     * Otherwise, it will attempt to create a new PayPal order via the OrderBuilder
     */
    abstract protected function requirePreparedOrder(): bool;

    protected function resolvePartnerAttributionId(Request $request): string
    {
        return PartnerAttributionId::PAYPAL_PPCP;
    }

    protected function getProgressTransactionState(): string
    {
        return StateMachineTransitionActions::ACTION_PROCESS_UNCONFIRMED;
    }

    protected function getMetaDataId(Request $request): ?string
    {
        return null;
    }

    protected function resolveRedirect(?Order $order): ?string
    {
        // Order::$links has no default and PayPal may omit it
        if ($order === null || !$order->isset('links')) {
            return null;
        }

        return $order->getLinks()->getRelation(Link::RELATION_PAYER_ACTION)?->getHref();
    }

    /**
     * @internal
     */
    protected function logPaymentFailure(
        \Throwable $e,
        PaymentTransactionStruct $transaction,
        ?OrderTransactionEntity $orderTransaction,
        mixed $paypalOrderId,
    ): void {
        $context = [
            Log::ORDER_TRANSACTION => $orderTransaction,
            Log::ORDER_TRANSACTION_ID => $transaction->getOrderTransactionId(),
            // the custom field may hold anything
            Log::PAYPAL_ORDER_ID => \is_string($paypalOrderId) ? $paypalOrderId : null,
            Log::EXCEPTION => $e,
        ];

        if ($orderTransaction === null) {
            // nothing reached PayPal yet, so it can't be the buyer's failure
            $this->logger?->error(
                'Could not complete the payment of order transaction {orderTransactionId}: {errorCode}, the payment status of the order is now Failed',
                Log::context(...$context, code: LogCode::CHECKOUT_PAYMENT_FAILED),
            );

            return;
        }

        if (FailureClassifier::isCancelledByBuyer($e)) {
            $this->logger?->notice('The buyer cancelled the payment of order {orderNumber} at PayPal', Log::context(...$context, code: LogCode::CHECKOUT_PAYMENT_CANCELLED));

            return;
        }

        if (FailureClassifier::isCausedByBuyer($e)) {
            $this->logger?->notice('Could not complete the payment of order {orderNumber}: {errorCode}', Log::context(...$context, code: LogCode::CHECKOUT_PAYMENT_DECLINED));

            return;
        }

        $this->logger?->error(
            'Could not complete the payment of order {orderNumber}: {errorCode}, the payment status of the order is now Failed',
            Log::context(...$context, code: LogCode::CHECKOUT_PAYMENT_FAILED),
        );
    }

    private function createPayPalOrder(
        Request $request,
        PaymentTransactionStruct $transaction,
        OrderTransactionEntity $orderTransaction,
        OrderEntity $order,
        Context $context,
    ): Order {
        $paypalOrder = $this->orderBuilder->getOrder($transaction, $orderTransaction, $order, $context, $request);

        return $this->orderExecuteService->createOrder(
            $orderTransaction,
            $paypalOrder,
            $order->getSalesChannelId(),
            $this->resolvePartnerAttributionId($request),
            $this->getMetaDataId($request),
        );
    }

    private function isTransactionSuccessful(OrderTransactionEntity $orderTransaction): bool
    {
        $state = $orderTransaction->getStateMachineState()?->getTechnicalName();

        return $state !== null && \in_array($state, self::SUCCESSFUL_TRANSACTION_STATES, true);
    }

    private function isPayPalOrderAlreadyExecuted(Order $paypalOrder, OrderTransactionEntity $orderTransaction): bool
    {
        $storedPayPalOrderId = $orderTransaction->getCustomFieldsValue(SwagPayPal::ORDER_TRANSACTION_CUSTOM_FIELDS_PAYPAL_ORDER_ID);

        return $this->isTransactionSuccessful($orderTransaction) && $storedPayPalOrderId === $paypalOrder->getId();
    }

    /**
     * @return array{0: OrderTransactionEntity, 1: OrderEntity}
     */
    private function fetchOrderTransaction(string $transactionId, Context $context): array
    {
        $criteria = new Criteria([$transactionId]);
        $criteria->addAssociation('stateMachineState');
        $criteria->addAssociation('paymentMethod');
        $criteria->addAssociation('order.billingAddress.country');
        $criteria->addAssociation('order.billingAddress.countryState');
        $criteria->addAssociation('order.currency');
        $criteria->addAssociation('order.deliveries.shippingOrderAddress.country');
        $criteria->addAssociation('order.deliveries.shippingOrderAddress.countryState');
        $criteria->addAssociation('order.lineItems');
        $criteria->addAssociation('order.orderCustomer.customer');
        $criteria->addAssociation('order.salesChannel.domains');

        $transaction = $this->orderTransactionRepository->search($criteria, $context)->getEntities()->first();
        \assert($transaction instanceof OrderTransactionEntity);

        $order = $transaction->getOrder();
        \assert($order instanceof OrderEntity);

        return [$transaction, $order];
    }
}
