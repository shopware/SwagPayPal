<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Checkout\Payment\Service;

use Psr\Log\LoggerInterface;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionStateHandler;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\System\StateMachine\Exception\IllegalTransitionException;
use Shopware\PayPalSDK\Struct\ConstantsV2;
use Shopware\PayPalSDK\Struct\V2\Order as PayPalOrder;
use Shopware\PayPalSDK\Struct\V2\Order\PurchaseUnit\Payments;
use Swag\PayPal\Checkout\Exception\OrderFailedException;
use Swag\PayPal\Checkout\Payment\Exception\PayerActionRequiredException;
use Swag\PayPal\OrdersApi\Patch\OrderNumberPatchBuilder;
use Swag\PayPal\RestApi\Exception\PayPalApiException;
use Swag\PayPal\RestApi\V2\Resource\OrderResource;
use Swag\PayPal\Util\Log\Log;
use Swag\PayPal\Util\Log\LogCode;
use Symfony\Component\HttpFoundation\Response;

#[Package('checkout')]
class OrderExecuteService
{
    private OrderResource $orderResource;

    private OrderTransactionStateHandler $orderTransactionStateHandler;

    private OrderNumberPatchBuilder $orderNumberPatchBuilder;

    private LoggerInterface $logger;

    /**
     * @internal
     */
    public function __construct(
        OrderResource $orderResource,
        OrderTransactionStateHandler $orderTransactionStateHandler,
        OrderNumberPatchBuilder $orderNumberPatchBuilder,
        LoggerInterface $logger,
    ) {
        $this->orderResource = $orderResource;
        $this->orderTransactionStateHandler = $orderTransactionStateHandler;
        $this->orderNumberPatchBuilder = $orderNumberPatchBuilder;
        $this->logger = $logger;
    }

    /**
     * @throws PayPalApiException
     */
    public function createOrder(
        OrderTransactionEntity $orderTransaction,
        PayPalOrder $paypalOrder,
        string $salesChannelId,
        string $partnerAttributionId,
        ?string $metaDataId = null,
    ): PayPalOrder {
        $requestId = $orderTransaction->getId() . ($orderTransaction->getUpdatedAt()?->getTimestamp() ?: '');

        try {
            return $this->orderResource->create($paypalOrder, $salesChannelId, $partnerAttributionId, false, $requestId, $metaDataId);
        } catch (PayPalApiException $e) {
            $purchaseUnit = $paypalOrder->getPurchaseUnits()->first();
            if (!$this->isDuplicateInvoiceId($e) || $purchaseUnit === null || !$purchaseUnit->isset('invoiceId')) {
                throw $e;
            }

            $this->logger->warning('PayPal already has a payment with the same invoice ID, retried without it', Log::context(
                code: LogCode::CHECKOUT_INVOICE_ID_DUPLICATE,
                exception: $e,
                orderTransaction: $orderTransaction,
                paypalOrder: $paypalOrder,
                salesChannelId: $salesChannelId,
            ));

            $purchaseUnit->unset('invoiceId');

            return $this->orderResource->create($paypalOrder, $salesChannelId, $partnerAttributionId, false, $requestId . '-no-invoice-id', $metaDataId);
        }
    }

    /**
     * @throws PayPalApiException
     * @throws PayerActionRequiredException
     */
    public function captureOrAuthorizeOrder(
        string $transactionId,
        PayPalOrder $paypalOrder,
        string $salesChannelId,
        Context $context,
        string $partnerAttributionId,
    ): PayPalOrder {
        try {
            try {
                return $this->doPayPalRequest($paypalOrder, $salesChannelId, $partnerAttributionId, $transactionId, $context);
            } catch (PayPalApiException $e) {
                if (!$this->isDuplicateInvoiceId($e)) {
                    throw $e;
                }

                $this->logger->warning('PayPal already has a payment with the same invoice ID, retried without it', Log::context(
                    code: LogCode::CHECKOUT_INVOICE_ID_DUPLICATE,
                    exception: $e,
                    paypalOrder: $paypalOrder,
                    salesChannelId: $salesChannelId,
                    orderTransactionId: $transactionId,
                ));

                $this->orderResource->update(
                    [$this->orderNumberPatchBuilder->createRemoveOrderNumberPatch()],
                    $paypalOrder->getId(),
                    $salesChannelId,
                    $partnerAttributionId
                );

                return $this->doPayPalRequest($paypalOrder, $salesChannelId, $partnerAttributionId, $transactionId, $context);
            }
        } catch (PayPalApiException $e) {
            // is a PayPalApiException itself, so it must not be wrapped twice
            if ($e instanceof PayerActionRequiredException
                || $e->getStatusCode() !== Response::HTTP_UNPROCESSABLE_ENTITY
                || !$e->is(PayerActionRequiredException::ISSUE_PAYER_ACTION_REQUIRED)) {
                throw $e;
            }

            throw $this->createPayerActionRequiredException($paypalOrder, $e);
        }
    }

    public function isCancellationAllowed(string $paypalOrderId, string $salesChannelId): bool
    {
        try {
            $order = $this->orderResource->get($paypalOrderId, $salesChannelId);
        } catch (\Throwable $e) {
            $this->logger->warning('Could not check PayPal order {paypalOrderId} before cancelling the payment, the payment status stays unchanged', Log::context(
                code: LogCode::CHECKOUT_CANCELLATION_UNVERIFIED,
                exception: $e,
                salesChannelId: $salesChannelId,
                paypalOrderId: $paypalOrderId,
            ));

            return false;
        }

        if (!$order->isset('id') || $order->getId() !== $paypalOrderId || !$order->isset('status')) {
            return false;
        }

        // An approved order may already be executing before payment resources become visible.
        if (!\in_array($order->getStatus(), [ConstantsV2::ORDER_CREATED, ConstantsV2::ORDER_PAYER_ACTION_REQUIRED], true)) {
            return false;
        }

        if ($order->getPurchaseUnits()->first() === null) {
            return false;
        }

        foreach ($order->getPurchaseUnits() as $purchaseUnit) {
            $payments = $purchaseUnit->getPayments();
            if ($payments?->getCaptures()?->first() !== null
                || $payments?->getAuthorizations()?->first() !== null
                || $payments?->getRefunds()?->first() !== null) {
                return false;
            }
        }

        return true;
    }

    public function checkFinalizedStatus(PayPalOrder $order, string $salesChannelId, string $transactionId, Context $context, bool $refetch = true): bool
    {
        $logContext = [
            Log::SALES_CHANNEL_ID => $salesChannelId,
            Log::ORDER_TRANSACTION_ID => $transactionId,
            Log::PAYPAL_ORDER_ID => $order->getId(),
        ];

        if ($order->getIntent() === ConstantsV2::INTENT_CAPTURE) {
            $capture = $this->getPayments($order, $salesChannelId, $refetch)?->getCaptures()?->first();
            if ($capture === null) {
                return false;
            }

            if ($capture->getStatus() === ConstantsV2::ORDER_CAPTURE_PENDING) {
                $this->logger->info('PayPal hasn\'t completed the payment for PayPal order {paypalOrderId} yet', Log::context(...$logContext, payment: $capture, code: LogCode::CHECKOUT_PAYMENT_PENDING));

                try {
                    $this->orderTransactionStateHandler->process($transactionId, $context);
                } catch (IllegalTransitionException) {
                }

                return true;
            }

            if ($capture->getStatus() === ConstantsV2::ORDER_CAPTURE_COMPLETED) {
                $this->logger->info('Captured the payment for PayPal order {paypalOrderId}', Log::context(...$logContext, payment: $capture, code: LogCode::CHECKOUT_PAYMENT_CAPTURED));

                $this->orderTransactionStateHandler->paid($transactionId, $context);

                return true;
            }

            if ($capture->getStatus() === ConstantsV2::ORDER_CAPTURE_DECLINED
                || $capture->getStatus() === ConstantsV2::ORDER_CAPTURE_FAILED) {
                throw new OrderFailedException($order->getId(), $capture->getStatus());
            }

            return false;
        }

        $authorization = $this->getPayments($order, $salesChannelId, $refetch)?->getAuthorizations()?->first();
        if ($authorization === null) {
            return false;
        }

        if ($authorization->getStatus() === ConstantsV2::ORDER_AUTHORIZATION_PENDING) {
            $this->logger->info('PayPal hasn\'t completed the payment for PayPal order {paypalOrderId} yet', Log::context(...$logContext, payment: $authorization, code: LogCode::CHECKOUT_PAYMENT_PENDING));

            try {
                $this->orderTransactionStateHandler->process($transactionId, $context);
            } catch (IllegalTransitionException) {
            }

            return true;
        }

        if ($authorization->getStatus() === ConstantsV2::ORDER_AUTHORIZATION_CREATED) {
            $this->logger->info('Authorized the payment for PayPal order {paypalOrderId}', Log::context(...$logContext, payment: $authorization, code: LogCode::CHECKOUT_PAYMENT_AUTHORIZED));

            $this->orderTransactionStateHandler->authorize($transactionId, $context);

            return true;
        }

        if ($authorization->getStatus() === ConstantsV2::ORDER_AUTHORIZATION_DENIED
            || $authorization->getStatus() === ConstantsV2::ORDER_AUTHORIZATION_VOIDED) {
            throw new OrderFailedException($order->getId(), $authorization->getStatus());
        }

        return false;
    }

    private function doPayPalRequest(PayPalOrder $paypalOrder, string $salesChannelId, string $partnerAttributionId, string $transactionId, Context $context): PayPalOrder
    {
        if ($this->checkFinalizedStatus($paypalOrder, $salesChannelId, $transactionId, $context, false)) {
            return $paypalOrder;
        }

        // capturing an order PayPal already flagged is guaranteed to fail
        if ($paypalOrder->isset('status') && $paypalOrder->getStatus() === ConstantsV2::ORDER_PAYER_ACTION_REQUIRED) {
            throw $this->createPayerActionRequiredException($paypalOrder);
        }

        $response = $paypalOrder->getIntent() === ConstantsV2::INTENT_CAPTURE
            ? $this->orderResource->capture($paypalOrder->getId(), $salesChannelId, $partnerAttributionId)
            : $this->orderResource->authorize($paypalOrder->getId(), $salesChannelId, $partnerAttributionId);

        $this->checkFinalizedStatus($response, $salesChannelId, $transactionId, $context);

        return $response;
    }

    private function isDuplicateInvoiceId(PayPalApiException $e): bool
    {
        return $e->getStatusCode() === Response::HTTP_UNPROCESSABLE_ENTITY
            && $e->is(PayPalApiException::ISSUE_DUPLICATE_INVOICE_ID);
    }

    private function createPayerActionRequiredException(
        PayPalOrder $paypalOrder,
        ?PayPalApiException $previous = null,
    ): PayerActionRequiredException {
        return PayerActionRequiredException::payerActionRequired($paypalOrder->getId(), $previous);
    }

    private function getPayments(PayPalOrder $order, string $salesChannelId, bool $refetch): ?Payments
    {
        $payments = $order->getPurchaseUnits()->first()?->getPayments();
        if ($payments !== null) {
            return $payments;
        }

        if (!$refetch) {
            return null;
        }

        $refetchedOrder = $this->orderResource->get($order->getId(), $salesChannelId);

        $payments = $refetchedOrder->getPurchaseUnits()->first()?->getPayments();
        if ($payments === null) {
            return null;
        }

        $order->setPurchaseUnits($refetchedOrder->getPurchaseUnits());

        return $payments;
    }
}
