<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Checkout\Payment\Service;

use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Checkout\Cart\CartException;
use Shopware\Core\Checkout\Cart\SalesChannel\CartService;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionStateHandler;
use Shopware\Core\Checkout\Order\SalesChannel\OrderService;
use Shopware\Core\Checkout\Payment\PaymentProcessor;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\MultiFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\RangeFilter;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Validation\DataBag\RequestDataBag;
use Shopware\Core\Framework\Validation\Exception\ConstraintViolationException;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextServiceInterface;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextServiceParameters;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\PayPalSDK\Struct\ConstantsV2;
use Shopware\PayPalSDK\Struct\V2\Order;
use Swag\PayPal\Checkout\CheckoutException;
use Swag\PayPal\Checkout\Payment\Method\AbstractPaymentMethodHandler;
use Swag\PayPal\Util\Log\Log;
use Swag\PayPal\Util\Log\LogCode;
use Swag\PayPal\Util\PriceFormatter;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Places and pays the order for an approved PayPal order, as the browser does when the buyer returns to the confirm page
 *
 * @internal
 *
 * @phpstan-import-type PendingCartOrder from PendingCartOrderService
 */
#[Package('checkout')]
class CartOrderCompletionService
{
    // marks the context while this service places an order, so it isn't mistaken for the browser
    public const STATE = 'swag-paypal-cart-order-completion';

    public function __construct(
        private readonly PendingCartOrderService $pendingCartOrderService,
        private readonly SalesChannelContextServiceInterface $salesChannelContextService,
        private readonly CartService $cartService,
        private readonly OrderService $orderService,
        private readonly PaymentProcessor $paymentProcessor,
        private readonly OrderTransactionService $orderTransactionService,
        private readonly OrderTransactionStateHandler $transactionStateHandler,
        private readonly EntityRepository $orderRepository,
        private readonly PriceFormatter $priceFormatter,
        private readonly RequestStack $requestStack,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * @param PendingCartOrder $pendingOrder
     */
    public function complete(array $pendingOrder, Order $paypalOrder): void
    {
        $paypalOrderId = $pendingOrder['paypalOrderId'];

        // before anything is checked, so from here on the browser can't place an order for it anymore
        if (!$this->pendingCartOrderService->claim($paypalOrderId)) {
            return;
        }

        $logContext = [
            Log::PAYPAL_ORDER_ID => $paypalOrderId,
            Log::SALES_CHANNEL_ID => $pendingOrder['salesChannelId'],
            Log::CUSTOMER_ID => $pendingOrder['customerId'],
        ];
        $orderId = null;
        $isOutcomeKnown = true;

        // core writes the context token of the buyer to the current request, which answers an administrator if the admin worker runs the task
        $request = $this->requestStack->getCurrentRequest();
        if ($request !== null) {
            $this->requestStack->push(clone $request);
        }

        try {
            $context = $this->salesChannelContextService->get(new SalesChannelContextServiceParameters(
                $pendingOrder['salesChannelId'],
                $pendingOrder['contextToken'],
                $pendingOrder['languageId'],
                $pendingOrder['currencyId'],
                $pendingOrder['domainId'],
            ));
            $cart = $this->cartService->getCart($context->getToken(), $context, caching: false, taxed: true);

            $reason = $this->getRefusalReason($pendingOrder, $paypalOrder, $context, $cart);
            if ($reason !== null) {
                $this->logRefusal($logContext, $reason);

                return;
            }

            $data = [
                ...\json_decode($pendingOrder['orderData'], true, flags: \JSON_THROW_ON_ERROR),
                AbstractPaymentMethodHandler::PAYPAL_PAYMENT_ORDER_ID_INPUT_NAME => $paypalOrderId,
                // lets core refuse a cart that is changed from here on
                'hash' => $pendingOrder['cartHash'],
            ];

            // the hash is made without the taxes of tax providers, and the order is placed from the last loaded cart
            $this->cartService->getCart($context->getToken(), $context, caching: false);
            // from here on an exception doesn't tell whether the order was stored
            $isOutcomeKnown = false;

            try {
                $orderId = $context->state(fn (): string => $this->orderService->createOrder(new RequestDataBag($data), $context), self::STATE);
            } catch (\Throwable $e) {
                // core refuses before it stores the order, but a subscriber can throw the same exception after that
                $isOutcomeKnown = $this->getRefusalReasonOfException($e) !== null && !$this->hasNewerOrder($pendingOrder, $context);

                throw $e;
            }

            if ($this->paymentProcessor->pay($orderId, new Request(request: $data), $context) !== null) {
                $this->failTransaction($paypalOrderId, $context);

                // the buyer would have to approve again, but isn't there
                throw CheckoutException::wrongOrderState(ConstantsV2::ORDER_APPROVED, ConstantsV2::ORDER_PAYER_ACTION_REQUIRED);
            }

            $isOutcomeKnown = true;

            $this->logger->info(
                'Placed and paid order {orderId} for PayPal order {paypalOrderId}, which the buyer approved without returning to the shop',
                Log::context(...$logContext, code: LogCode::CART_ORDER_COMPLETED, orderId: $orderId),
            );
        } catch (\Throwable $e) {
            $reason = $isOutcomeKnown && $orderId === null ? $this->getRefusalReasonOfException($e) : null;
            if ($reason !== null) {
                $this->logRefusal($logContext, $reason, $e);

                return;
            }

            $this->logger->error(
                'Could not complete PayPal order {paypalOrderId}, which the buyer approved without returning to the shop: {errorCode}',
                Log::context(...$logContext, code: LogCode::CART_ORDER_COMPLETION_FAILED, exception: $e, orderId: $orderId),
            );
        } finally {
            if ($request !== null) {
                $this->requestStack->pop();
            }

            // the browser finds a reserved PayPal order, but could order again otherwise, so the claim stays and is reported
            if ($isOutcomeKnown || $this->orderTransactionService->getTransactionId($paypalOrderId) !== null) {
                $this->pendingCartOrderService->release($paypalOrderId);
            }
        }
    }

    private function failTransaction(string $paypalOrderId, SalesChannelContext $context): void
    {
        $transactionId = $this->orderTransactionService->getTransactionId($paypalOrderId);
        if ($transactionId !== null) {
            $this->transactionStateHandler->fail($transactionId, $context->getContext());
        }
    }

    /**
     * @param array{paypalOrderId: string, salesChannelId: string, customerId: string} $logContext
     */
    private function logRefusal(array $logContext, string $reason, ?\Throwable $exception = null): void
    {
        $this->logger->log(
            // the buyer is back in the shop and can order again
            $exception instanceof CartException && $exception->is(CartException::CART_LOCKED) ? LogLevel::NOTICE : LogLevel::WARNING,
            'The buyer approved PayPal order {paypalOrderId} without returning to the shop, but no order is placed for it: {reason}',
            Log::context(...$logContext, code: LogCode::CART_ORDER_COMPLETION_REFUSED, reason: $reason, exception: $exception),
        );
    }

    private function getRefusalReasonOfException(\Throwable $exception): ?string
    {
        return match (true) {
            $exception instanceof ConstraintViolationException => 'the confirm page was not filled in completely',
            $exception instanceof CartException && $exception->is(CartException::CART_HASH_MISMATCH) => 'the cart was changed',
            $exception instanceof CartException && $exception->is(CartException::CART_LOCKED) => 'the cart is in use',
            $exception instanceof CartException && $exception->is(CartException::TOKEN_NOT_FOUND_CODE) => 'the cart no longer exists',
            default => null,
        };
    }

    /**
     * @param PendingCartOrder $pendingOrder
     */
    private function getRefusalReason(array $pendingOrder, Order $paypalOrder, SalesChannelContext $context, Cart $cart): ?string
    {
        if ($context->getCustomerId() !== $pendingOrder['customerId']) {
            return 'the session no longer belongs to the customer';
        }

        if ($context->getPaymentMethod()->getId() !== $pendingOrder['paymentMethodId']) {
            return 'the payment method was changed';
        }

        // newer versions of core include the addresses in the cart hash
        if ($pendingOrder['addressHash'] === '' || PendingCartOrderService::getAddressHash($context) !== $pendingOrder['addressHash']) {
            return 'the address was changed';
        }

        if ($cart->getLineItems()->count() === 0) {
            return 'the cart is empty';
        }

        if ($cart->getErrors()->blockOrder()) {
            return 'the cart has errors';
        }

        if ($pendingOrder['cartHash'] === '' || $cart->getHash() !== $pendingOrder['cartHash']) {
            return 'the cart was changed';
        }

        $currency = $context->getCurrency()->getIsoCode();
        $amount = $paypalOrder->getPurchaseUnits()->first()?->getAmount();
        if ($amount?->getCurrencyCode() !== $currency
            || $this->priceFormatter->formatPrice((float) $amount->getValue(), $currency) !== $this->priceFormatter->formatPrice($cart->getPrice()->getTotalPrice(), $currency)) {
            return 'the cart total differs from the approved amount';
        }

        if ($this->hasNewerOrder($pendingOrder, $context)) {
            return 'the customer placed an order in the meantime';
        }

        return null;
    }

    /**
     * @param PendingCartOrder $pendingOrder
     */
    private function hasNewerOrder(array $pendingOrder, SalesChannelContext $context): bool
    {
        // the e-mail also finds guests who ordered again in another browser, e.g. the one their bank sent them back to
        $criteria = (new Criteria())
            ->addFilter(new MultiFilter(MultiFilter::CONNECTION_OR, [
                new EqualsFilter('orderCustomer.customerId', $pendingOrder['customerId']),
                new MultiFilter(MultiFilter::CONNECTION_AND, [
                    new EqualsFilter('salesChannelId', $pendingOrder['salesChannelId']),
                    new EqualsFilter('orderCustomer.email', $context->getCustomer()?->getEmail()),
                ]),
            ]))
            ->addFilter(new RangeFilter('createdAt', [RangeFilter::GTE => $pendingOrder['createdAt']]))
            ->setLimit(1);

        return $this->orderRepository->searchIds($criteria, $context->getContext())->firstId() !== null;
    }
}
