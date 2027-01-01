<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Webhook\Handler;

use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionStateHandler;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\PayPalSDK\Struct\V1\Webhook\Event;
use Shopware\PayPalSDK\Struct\V1\Webhook\Resource;
use Shopware\PayPalSDK\Struct\V2\Order\PurchaseUnit\Payments\Payment;
use Swag\PayPal\Checkout\TestMode\TestModeScope;
use Swag\PayPal\SwagPayPal;
use Swag\PayPal\Util\CancellationPolicy;
use Swag\PayPal\Webhook\Exception\ParentPaymentNotFoundException;
use Swag\PayPal\Webhook\Exception\WebhookOrderTransactionInvalidIdException;
use Swag\PayPal\Webhook\Exception\WebhookOrderTransactionNotFoundException;
use Swag\PayPal\Webhook\WebhookHandler;

#[Package('checkout')]
abstract class AbstractWebhookHandler implements WebhookHandler
{
    /**
     * Context states of an event: it came to a webhook in the live environment, or to the sandbox webhook of a live sales channel
     */
    public const LIVE_WEBHOOK = 'swag-paypal-live-webhook';
    public const SANDBOX_WEBHOOK = 'swag-paypal-sandbox-webhook';

    /**
     * @param EntityRepository<OrderTransactionCollection> $orderTransactionRepository
     *
     * @internal
     */
    public function __construct(
        protected readonly EntityRepository $orderTransactionRepository,
        protected readonly OrderTransactionStateHandler $orderTransactionStateHandler,
    ) {
    }

    abstract public function getEventType(): string;

    abstract public function invoke(Event $webhook, Context $context): void;

    /**
     * @throws ParentPaymentNotFoundException
     * @throws WebhookOrderTransactionNotFoundException
     */
    protected function getOrderTransaction(Resource $resource, Context $context): OrderTransactionEntity
    {
        $payPalTransactionId = $resource->getParentPayment();

        if ($payPalTransactionId === null) {
            throw new ParentPaymentNotFoundException($this->getEventType());
        }

        $criteria = new Criteria();
        $criteria->addAssociation('order');
        $criteria->addAssociation('stateMachineState');
        $criteria->addFilter(
            new EqualsFilter(
                \sprintf('customFields.%s', SwagPayPal::ORDER_TRANSACTION_CUSTOM_FIELDS_PAYPAL_TRANSACTION_ID),
                $payPalTransactionId
            )
        );
        /** @var OrderTransactionEntity|null $orderTransaction */
        $orderTransaction = $this->orderTransactionRepository->search($criteria, $context)->getEntities()->first();

        if ($orderTransaction === null) {
            throw new WebhookOrderTransactionNotFoundException(
                \sprintf('with the PayPal ID "%s"', $payPalTransactionId),
                $this->getEventType()
            );
        }

        $this->checkEnvironment($orderTransaction, $context);

        return $orderTransaction;
    }

    protected function getOrderTransactionV2(Payment $resource, Context $context): OrderTransactionEntity
    {
        $customId = $resource->getCustomId() ?? '[]';
        $customIdArray = \json_decode($customId, true);
        if (!\is_array($customIdArray)) {
            $orderTransactionId = $customId;
        } else {
            $orderTransactionId = $customIdArray['orderTransactionId'] ?? null;
        }

        if ($orderTransactionId === null) {
            throw new WebhookOrderTransactionInvalidIdException('Given webhook resource data does not contain needed custom ID', $this->getEventType());
        }

        if (!Uuid::isValid($orderTransactionId)) {
            throw new WebhookOrderTransactionInvalidIdException(
                \sprintf('Given custom ID "%s" is not a valid UUID', $orderTransactionId),
                $this->getEventType()
            );
        }

        $criteria = new Criteria([$orderTransactionId]);
        $criteria->addAssociations(['order', 'stateMachineState']);
        /** @var OrderTransactionEntity|null $orderTransaction */
        $orderTransaction = $this->orderTransactionRepository->search($criteria, $context)->getEntities()->first();

        if ($orderTransaction === null) {
            throw new WebhookOrderTransactionNotFoundException(
                \sprintf('with custom ID "%s" (order transaction ID)', $orderTransactionId),
                $this->getEventType()
            );
        }

        $this->checkEnvironment($orderTransaction, $context);

        return $orderTransaction;
    }

    /**
     * An event never changes an order paid in the other PayPal environment, and nothing retries it in the other one
     *
     * @throws WebhookOrderTransactionInvalidIdException
     */
    protected function checkEnvironment(OrderTransactionEntity $orderTransaction, Context $context): void
    {
        $isTestPayment = TestModeScope::isTestPayment($orderTransaction);
        if (!$context->hasState($isTestPayment ? self::LIVE_WEBHOOK : self::SANDBOX_WEBHOOK)) {
            return;
        }

        throw new WebhookOrderTransactionInvalidIdException(
            \sprintf(
                '"%s": %s',
                $orderTransaction->getId(),
                $isTestPayment ? 'a test order only takes events from the PayPal sandbox' : 'the sandbox webhook only updates test orders',
            ),
            $this->getEventType()
        );
    }

    protected function isChangeAllowed(OrderTransactionEntity $orderTransaction, string $invalidStatus): bool
    {
        $state = $orderTransaction->getStateMachineState();
        if ($state === null) {
            return true;
        }

        return $state->getTechnicalName() !== $invalidStatus;
    }

    protected function isCancellationAllowed(OrderTransactionEntity $orderTransaction): bool
    {
        return CancellationPolicy::isAllowed($orderTransaction);
    }
}
