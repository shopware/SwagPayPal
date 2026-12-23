<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Checkout\Payment\ScheduledTask;

use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\MessageQueue\ScheduledTask\ScheduledTaskHandler;
use Shopware\PayPalSDK\Struct\ConstantsV2;
use Shopware\PayPalSDK\Struct\V2\Order;
use Swag\PayPal\Checkout\Payment\Service\CartOrderCompletionService;
use Swag\PayPal\Checkout\Payment\Service\OrderTransactionService;
use Swag\PayPal\Checkout\Payment\Service\PendingCartOrderService;
use Swag\PayPal\RestApi\Exception\PayPalApiException;
use Swag\PayPal\RestApi\V2\Resource\OrderResource;
use Swag\PayPal\Util\Log\Log;
use Swag\PayPal\Util\Log\LogCode;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Completes PayPal orders the buyer approved without returning to the shop, e.g. after switching to the app of their bank.
 * Without an order in the shop nothing captures them, and PayPal returns the money hours later.
 *
 * @internal
 *
 * @phpstan-import-type PendingCartOrder from PendingCartOrderService
 */
#[Package('checkout')]
#[AsMessageHandler(handles: PendingCartOrderTask::class)]
class PendingCartOrderTaskHandler extends ScheduledTaskHandler
{
    // how long a slow browser may still finish the checkout itself, also the shortest time between two checks
    private const GRACE_PERIOD = 300;

    // PayPal drops orders that aren't approved or captured after 3 hours by default
    private const MAX_AGE = 21600;

    public function __construct(
        EntityRepository $scheduledTaskRepository,
        private readonly LoggerInterface $logger,
        private readonly PendingCartOrderService $pendingCartOrderService,
        private readonly OrderTransactionService $orderTransactionService,
        private readonly OrderResource $orderResource,
        private readonly CartOrderCompletionService $completionService,
        private readonly ClockInterface $clock,
    ) {
        parent::__construct($scheduledTaskRepository, $logger);
    }

    public function run(): void
    {
        foreach ($this->pendingCartOrderService->handleInterruptedClaims(self::MAX_AGE) as $interruptedOrder) {
            $this->logger->error(
                'Placing the order for PayPal order {paypalOrderId} was interrupted or failed. Check whether the order exists and is paid, it isn\'t tried again',
                Log::context(...$interruptedOrder, code: LogCode::CART_ORDER_COMPLETION_INTERRUPTED),
            );
        }

        foreach ($this->pendingCartOrderService->getDue() as $pendingOrder) {
            try {
                $this->check($pendingOrder);
            } catch (\Throwable $e) {
                $this->logger->warning('Could not check PayPal order {paypalOrderId}, which has no order in the shop yet', Log::context(
                    code: LogCode::CART_ORDER_CHECK_FAILED,
                    exception: $e,
                    paypalOrderId: $pendingOrder['paypalOrderId'],
                    salesChannelId: $pendingOrder['salesChannelId'],
                ));

                $this->checkAgain($pendingOrder);
            }
        }
    }

    /**
     * @param PendingCartOrder $pendingOrder
     */
    private function check(array $pendingOrder): void
    {
        $paypalOrderId = $pendingOrder['paypalOrderId'];

        if ($this->orderTransactionService->isReserved($paypalOrderId)) {
            $this->pendingCartOrderService->take($paypalOrderId);

            return;
        }

        if (!$this->pendingCartOrderService->isEnabled($pendingOrder['salesChannelId'])) {
            $this->forgetUnfinished($pendingOrder);

            return;
        }

        $paypalOrder = $this->fetchPayPalOrder($paypalOrderId, $pendingOrder['salesChannelId']);
        if ($paypalOrder === null || \in_array($paypalOrder->getStatus(), [ConstantsV2::ORDER_COMPLETED, ConstantsV2::ORDER_VOIDED], true)) {
            $this->forgetUnfinished($pendingOrder, $paypalOrder?->getStatus() === ConstantsV2::ORDER_COMPLETED);

            return;
        }

        if ($paypalOrder->getStatus() !== ConstantsV2::ORDER_APPROVED) {
            $this->checkAgain($pendingOrder);

            return;
        }

        if ($pendingOrder['approvedAt'] === null) {
            $this->pendingCartOrderService->markApproved($paypalOrderId, self::GRACE_PERIOD);

            return;
        }

        if ($this->hasNewerPayment($pendingOrder)) {
            $this->pendingCartOrderService->postpone($paypalOrderId, self::GRACE_PERIOD);

            return;
        }

        $this->completionService->complete($pendingOrder, $paypalOrder);
    }

    /**
     * Both would pay the same cart. The newest approved PayPal order wins, and one the buyer abandoned blocks nothing.
     *
     * @param PendingCartOrder $pendingOrder
     */
    private function hasNewerPayment(array $pendingOrder): bool
    {
        foreach ($this->pendingCartOrderService->getNewer($pendingOrder, self::GRACE_PERIOD) as $newerOrder) {
            if ($newerOrder['isInProgress']) {
                return true;
            }

            // may be approved since its last check
            $status = $this->fetchPayPalOrder($newerOrder['paypalOrderId'], $pendingOrder['salesChannelId'])?->getStatus();
            if (\in_array($status, [ConstantsV2::ORDER_APPROVED, ConstantsV2::ORDER_COMPLETED], true)) {
                return true;
            }
        }

        return false;
    }

    private function fetchPayPalOrder(string $paypalOrderId, string $salesChannelId): ?Order
    {
        try {
            return $this->orderResource->get($paypalOrderId, $salesChannelId);
        } catch (PayPalApiException $e) {
            if ($e->getStatusCode() === Response::HTTP_NOT_FOUND || $e->is(PayPalApiException::ISSUE_INVALID_RESOURCE_ID)) {
                return null;
            }

            throw $e;
        }
    }

    /**
     * @param PendingCartOrder $pendingOrder
     */
    private function checkAgain(array $pendingOrder): void
    {
        $age = $this->clock->now()->getTimestamp() - (new \DateTimeImmutable($pendingOrder['createdAt'], new \DateTimeZone('UTC')))->getTimestamp();
        if ($age >= self::MAX_AGE) {
            $this->forgetUnfinished($pendingOrder);

            return;
        }

        // most unapproved orders are abandoned, so the older they are, the less often PayPal is asked
        $this->pendingCartOrderService->postpone($pendingOrder['paypalOrderId'], \max(self::GRACE_PERIOD, \intdiv($age, 3)));
    }

    /**
     * @param PendingCartOrder $pendingOrder
     */
    private function forgetUnfinished(array $pendingOrder, bool $isPaid = false): void
    {
        if (!$this->pendingCartOrderService->take($pendingOrder['paypalOrderId'])) {
            return;
        }

        if ($isPaid || $pendingOrder['approvedAt'] !== null) {
            $this->logger->warning('The buyer approved PayPal order {paypalOrderId}, but the shop has no order for it', Log::context(
                code: LogCode::CART_ORDER_MISSING,
                paypalOrderId: $pendingOrder['paypalOrderId'],
                salesChannelId: $pendingOrder['salesChannelId'],
                customerId: $pendingOrder['customerId'],
            ));

            return;
        }

        $this->logger->debug('Stopped waiting for the approval of PayPal order {paypalOrderId}', Log::context(
            paypalOrderId: $pendingOrder['paypalOrderId'],
            salesChannelId: $pendingOrder['salesChannelId'],
        ));
    }
}
