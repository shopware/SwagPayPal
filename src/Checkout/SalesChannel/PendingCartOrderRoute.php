<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Checkout\SalesChannel;

use Doctrine\DBAL\Exception\TableNotFoundException;
use Psr\Log\LoggerInterface;
use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Checkout\Cart\CartException;
use Shopware\Core\Checkout\Cart\SalesChannel\AbstractCartOrderRoute;
use Shopware\Core\Checkout\Cart\SalesChannel\CartOrderRouteResponse;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionStates;
use Shopware\Core\Checkout\Order\OrderCollection;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Sorting\FieldSorting;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Validation\DataBag\RequestDataBag;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Swag\PayPal\Checkout\CheckoutException;
use Swag\PayPal\Checkout\Payment\Method\AbstractPaymentMethodHandler;
use Swag\PayPal\Checkout\Payment\Service\CartOrderCompletionService;
use Swag\PayPal\Checkout\Payment\Service\OrderTransactionService;
use Swag\PayPal\Checkout\Payment\Service\PendingCartOrderService;
use Swag\PayPal\Util\Log\Log;
use Swag\PayPal\Util\Log\LogCode;
use Symfony\Component\Clock\ClockInterface;

/**
 * Places only one order per PayPal order, if the buyer returns while or after the scheduled task completes it
 */
#[Package('checkout')]
class PendingCartOrderRoute extends AbstractCartOrderRoute
{
    private const MAX_WAIT_SECONDS = 15;
    private const POLL_INTERVAL_SECONDS = 0.25;

    /**
     * @internal
     *
     * @param EntityRepository<OrderCollection> $orderRepository
     */
    public function __construct(
        private readonly AbstractCartOrderRoute $decorated,
        private readonly PendingCartOrderService $pendingCartOrderService,
        private readonly OrderTransactionService $orderTransactionService,
        private readonly EntityRepository $orderRepository,
        private readonly ClockInterface $clock,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function getDecorated(): AbstractCartOrderRoute
    {
        return $this->decorated;
    }

    public function order(Cart $cart, SalesChannelContext $context, RequestDataBag $data): CartOrderRouteResponse
    {
        $paypalOrderId = $data->getAlnum(AbstractPaymentMethodHandler::PAYPAL_PAYMENT_ORDER_ID_INPUT_NAME);

        if ($paypalOrderId === '' || $context->hasState(CartOrderCompletionService::STATE)) {
            return $this->getDecorated()->order($cart, $context, $data);
        }

        try {
            $isTaken = $this->pendingCartOrderService->take($paypalOrderId);
        } catch (TableNotFoundException) {
            // the plugin wasn't updated yet, so nothing is remembered
            return $this->getDecorated()->order($cart, $context, $data);
        }

        if ($isTaken) {
            return $this->placeTakenOrder($paypalOrderId, $cart, $context, $data);
        }

        // waits before the transaction is looked up, so an order placed in between isn't missed
        $isClaimed = $this->isStillClaimed($paypalOrderId);
        $transactionId = $this->orderTransactionService->getTransactionId($paypalOrderId);

        if ($transactionId !== null) {
            return new CartOrderRouteResponse($this->getExistingOrder($transactionId, $context));
        }

        if ($isClaimed) {
            throw CheckoutException::paypalOrderInProgress();
        }

        return $this->getDecorated()->order($cart, $context, $data);
    }

    private function placeTakenOrder(string $paypalOrderId, Cart $cart, SalesChannelContext $context, RequestDataBag $data): CartOrderRouteResponse
    {
        try {
            return $this->getDecorated()->order($cart, $context, $data);
        } catch (\Throwable $e) {
            // the scheduled task no longer knows this PayPal order, so nothing else would report it
            $this->logger->warning('The buyer approved PayPal order {paypalOrderId}, but placing the order for it failed: {errorCode}', Log::context(
                code: LogCode::CART_ORDER_MISSING,
                exception: $e,
                paypalOrderId: $paypalOrderId,
                salesChannelId: $context->getSalesChannelId(),
                customerId: $context->getCustomerId(),
            ));

            throw $e;
        }
    }

    private function isStillClaimed(string $paypalOrderId): bool
    {
        $deadline = $this->clock->now()->getTimestamp() + self::MAX_WAIT_SECONDS;

        while ($this->pendingCartOrderService->isClaimed($paypalOrderId)) {
            if ($this->clock->now()->getTimestamp() >= $deadline) {
                return true;
            }

            $this->clock->sleep(self::POLL_INTERVAL_SECONDS);
        }

        return false;
    }

    private function getExistingOrder(string $transactionId, SalesChannelContext $context): OrderEntity
    {
        $criteria = (new Criteria())
            ->addFilter(new EqualsFilter('transactions.id', $transactionId))
            ->addFilter(new EqualsFilter('orderCustomer.customerId', $context->getCustomerId()))
            // what clients of the Store API get for a new order
            ->addAssociations([
                'orderCustomer.customer',
                'orderCustomer.salutation',
                'deliveries.shippingMethod',
                'deliveries.shippingOrderAddress.country',
                'deliveries.shippingOrderAddress.countryState',
                'deliveries.stateMachineState',
                'transactions.paymentMethod',
                'transactions.stateMachineState',
                'lineItems.cover',
                'lineItems.downloads.media',
                'currency',
                'addresses.country',
                'addresses.countryState',
                'stateMachineState',
            ]);
        $criteria->getAssociation('transactions')->addSorting(new FieldSorting('createdAt'));

        $order = $this->orderRepository->search($criteria, $context->getContext())->getEntities()->first();
        if ($order === null) {
            // the order of another customer
            throw CheckoutException::paypalOrderInProgress();
        }

        $state = $order->getTransactions()?->last()?->getStateMachineState()?->getTechnicalName();
        if (\in_array($state, [OrderTransactionStates::STATE_FAILED, OrderTransactionStates::STATE_CANCELLED], true)) {
            // the storefront offers to pay the order again
            throw CartException::invalidPaymentButOrderStored($order->getId());
        }

        return $order;
    }
}
