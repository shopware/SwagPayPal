<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Integration\Webhook\Handler;

use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionStates;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\DatabaseTransactionBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\System\StateMachine\StateMachineRegistry;
use Shopware\PayPalSDK\Struct\V1\Webhook\Event;
use Shopware\PayPalSDK\Struct\V2\Order\PurchaseUnit\Payments\Capture;
use Shopware\PayPalSDK\Struct\V2\Order\PurchaseUnit\Payments\Payment;
use Shopware\PayPalSDK\Struct\V2\Order\PurchaseUnit\Payments\Refund;
use Swag\PayPal\Test\Integration\Helper\OrderTransactionTrait;
use Swag\PayPal\Test\Integration\Helper\StateMachineStateTrait;
use Swag\PayPal\Webhook\Exception\ParentPaymentNotFoundException;
use Swag\PayPal\Webhook\Exception\WebhookException;
use Swag\PayPal\Webhook\Exception\WebhookOrderTransactionNotFoundException;
use Swag\PayPal\Webhook\Handler\AbstractWebhookHandler;

/**
 * @internal
 */
#[Package('checkout')]
abstract class AbstractWebhookHandlerTestCase extends TestCase
{
    use DatabaseTransactionBehaviour;
    use KernelTestBehaviour;
    use OrderTransactionTrait;
    use StateMachineStateTrait;

    protected const WEBHOOK_WITHOUT_TRANSACTION = 'webhookIdWithoutTransaction';

    protected EntityRepository $orderTransactionRepository;

    protected StateMachineRegistry $stateMachineRegistry;

    protected AbstractWebhookHandler $webhookHandler;

    protected function setUp(): void
    {
        /** @var EntityRepository $orderTransactionRepository */
        $orderTransactionRepository = $this->getContainer()->get('order_transaction.repository');
        $this->orderTransactionRepository = $orderTransactionRepository;
        $this->stateMachineRegistry = $this->getContainer()->get(StateMachineRegistry::class);
        $this->webhookHandler = $this->createWebhookHandler();
    }

    /**
     * @return \Generator<string, array{string}>
     */
    public static function cancellationProtectedStates(): \Generator
    {
        yield 'paid' => [OrderTransactionStates::STATE_PAID];
        yield 'partially paid' => [OrderTransactionStates::STATE_PARTIALLY_PAID];
        yield 'partially refunded' => [OrderTransactionStates::STATE_PARTIALLY_REFUNDED];
        yield 'refunded' => [OrderTransactionStates::STATE_REFUNDED];
    }

    protected function assertEventType(string $type): void
    {
        static::assertSame($type, $this->webhookHandler->getEventType());
    }

    protected function assertInvoke(
        string $expectedStateName,
        Event $webhook,
        string $initialStateName = OrderTransactionStates::STATE_OPEN,
    ): void {
        $context = Context::createDefaultContext();
        $container = $this->getContainer();
        $transactionId = $this->getTransactionId($context, $container, $initialStateName);
        $resource = $webhook->getResource();
        if ($resource instanceof Payment) {
            $resource->setCustomId(\json_encode(['orderTransactionId' => $transactionId]) ?: null);
        }
        $this->webhookHandler->invoke($webhook, $context);

        $expectedStateId = $this->getOrderTransactionStateIdByTechnicalName(
            $expectedStateName,
            $container,
            $context
        );

        $transaction = $this->getTransaction($transactionId, $container, $context);
        static::assertNotNull($transaction);
        static::assertNotNull($expectedStateId);
        static::assertSame($expectedStateId, $transaction->getStateId());
    }

    protected function assertInvokeWithoutParentPayment(string $webhookName): void
    {
        $webhook = $this->createWebhookV1(null);
        $context = Context::createDefaultContext();

        $this->expectException(ParentPaymentNotFoundException::class);
        $this->expectExceptionMessageMatches('/\A' . \preg_quote(\sprintf('[PayPal %s Webhook] Could not find parent payment ID', $webhookName), '/') . '\z/');
        $this->webhookHandler->invoke($webhook, $context);
    }

    protected function assertInvokeWithoutTransaction(string $webhookName, Event $webhook, string $reason): void
    {
        $context = Context::createDefaultContext();

        $this->expectException(WebhookOrderTransactionNotFoundException::class);
        $this->expectExceptionMessageMatches('/\A' . \preg_quote(
            \sprintf('[PayPal %s Webhook] Could not find associated order transaction %s', $webhookName, $reason),
            '/'
        ) . '\z/');
        $this->webhookHandler->invoke($webhook, $context);
    }

    protected function assertInvokeWithoutResource(): void
    {
        $webhook = $this->createWebhookV2('no-valid-resource-type');
        $context = Context::createDefaultContext();

        $this->expectException(WebhookException::class);
        $this->expectExceptionMessageMatches('/\A' . \preg_quote('Given webhook does not have needed resource data', '/') . '\z/');
        $this->webhookHandler->invoke($webhook, $context);
    }

    protected function assertInvokeWithoutCustomId(string $resourceType): void
    {
        $webhook = $this->createWebhookV2($resourceType);
        $context = Context::createDefaultContext();

        $this->expectException(WebhookException::class);
        $this->expectExceptionMessageMatches('/\A' . \preg_quote(\sprintf('[PayPal %s Webhook] Could not handle order transaction id Given webhook resource data does not contain needed custom ID', $this->webhookHandler->getEventType()), '/') . '\z/');
        $this->webhookHandler->invoke($webhook, $context);
    }

    protected function assertInvokeWithoutOrderTransactionIdInCustomId(string $resourceType): void
    {
        $webhook = $this->createWebhookV2WithoutOrderTransactionId($resourceType);
        $context = Context::createDefaultContext();

        $this->expectException(WebhookException::class);
        $this->expectExceptionMessageMatches('/\A' . \preg_quote(\sprintf('[PayPal %s Webhook] Could not handle order transaction id Given webhook resource data does not contain needed custom ID', $this->webhookHandler->getEventType()), '/') . '\z/');
        $this->webhookHandler->invoke($webhook, $context);
    }

    protected function createWebhookV1(?string $parentPayment = self::WEBHOOK_PAYMENT_ID): Event
    {
        return (new Event())->assign(['resource' => ['parent_payment' => $parentPayment]]);
    }

    protected function createWebhookV2(string $resourceType, ?string $orderTransactionId = null): Event
    {
        $customId = \json_encode(['orderTransactionId' => $orderTransactionId]);

        return $this->createWebhookV2WithCustomId($resourceType, $customId ?: '{}');
    }

    protected function createWebhookV2WithoutOrderTransactionId(string $resourceType): Event
    {
        return $this->createWebhookV2WithCustomId($resourceType, '{}');
    }

    /**
     * @return AbstractWebhookHandler
     */
    abstract protected function createWebhookHandler();

    private function createWebhookV2WithCustomId(string $resourceType, string $customId): Event
    {
        $webhook = new Event();
        $webhook->assign(['resource_type' => $resourceType, 'resource_version' => '2.0', 'resource' => ['custom_id' => $customId]]);
        $resource = $webhook->getResource();
        if ($resource instanceof Capture) {
            $resource->setFinalCapture(true);
        } elseif ($resource instanceof Refund) {
            $resource->assign([
                'seller_payable_breakdown' => [
                    'total_refunded_amount' => ['currency_code' => 'EUR', 'value' => '40.00'],
                ],
            ]);
        }

        return $webhook;
    }
}
