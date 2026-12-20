<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Integration\Webhook\Handler;

use PHPUnit\Framework\Attributes\DataProvider;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionStateHandler;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionStates;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\PayPalSDK\Struct\V1\Webhook\Event;
use Shopware\PayPalSDK\Struct\V2\Order\PurchaseUnit\Payments\Authorization;
use Swag\PayPal\SwagPayPal;
use Swag\PayPal\Webhook\Exception\WebhookException;
use Swag\PayPal\Webhook\Handler\AuthorizationVoided;
use Swag\PayPal\Webhook\WebhookEventTypes;

/**
 * @internal
 */
#[Package('checkout')]
class AuthorizationVoidedV2Test extends AbstractWebhookHandlerTestCase
{
    public function testGetEventType(): void
    {
        $this->assertEventType(WebhookEventTypes::PAYMENT_AUTHORIZATION_VOIDED);
    }

    public function testInvokeCancelsTheTransaction(): void
    {
        $webhook = $this->createWebhookV2(Event::RESOURCE_TYPE_AUTHORIZATION);
        $this->assertInvoke(OrderTransactionStates::STATE_CANCELLED, $webhook);
    }

    public function testInvokeWithoutResource(): void
    {
        $webhook = $this->createWebhookV2('no-valid-resource-type');
        $context = Context::createDefaultContext();

        $this->expectException(WebhookException::class);
        $this->expectExceptionMessageMatches('/\A' . \preg_quote('Order transaction could not be resolved', '/') . '\z/');
        $this->webhookHandler->invoke($webhook, $context);
    }

    public function testInvokeWithoutCustomId(): void
    {
        $this->assertInvokeWithoutCustomId(Event::RESOURCE_TYPE_AUTHORIZATION);
    }

    public function testInvokeWithoutTransaction(): void
    {
        $orderTransactionId = Uuid::randomHex();
        $webhook = $this->createWebhookV2(Event::RESOURCE_TYPE_AUTHORIZATION, $orderTransactionId);
        $reason = \sprintf('with custom ID "%s" (order transaction ID)', $orderTransactionId);
        $this->assertInvokeWithoutTransaction(WebhookEventTypes::PAYMENT_AUTHORIZATION_VOIDED, $webhook, $reason);
    }

    public function testInvokeWithStaleResourceId(): void
    {
        $context = Context::createDefaultContext();
        $container = $this->getContainer();
        $transactionId = $this->getTransactionId($context, $container);

        $this->orderTransactionRepository->update([[
            'id' => $transactionId,
            'customFields' => [
                SwagPayPal::ORDER_TRANSACTION_CUSTOM_FIELDS_PAYPAL_RESOURCE_ID => 'stored-auth-id',
            ],
        ]], $context);

        $webhook = $this->createWebhookV2(Event::RESOURCE_TYPE_AUTHORIZATION);
        $resource = $webhook->getResource();
        static::assertInstanceOf(Authorization::class, $resource);
        $resource->setCustomId(\json_encode(['orderTransactionId' => $transactionId]) ?: null);
        $resource->assign(['id' => 'different-auth-id']);

        $this->webhookHandler->invoke($webhook, $context);

        $this->assertOrderTransactionState(OrderTransactionStates::STATE_OPEN, $transactionId, $context);
    }

    public function testInvokeWithMatchingResourceId(): void
    {
        $context = Context::createDefaultContext();
        $container = $this->getContainer();
        $transactionId = $this->getTransactionId($context, $container, OrderTransactionStates::STATE_AUTHORIZED);

        $this->orderTransactionRepository->update([[
            'id' => $transactionId,
            'customFields' => [
                SwagPayPal::ORDER_TRANSACTION_CUSTOM_FIELDS_PAYPAL_RESOURCE_ID => 'matching-auth-id',
            ],
        ]], $context);

        $webhook = $this->createWebhookV2(Event::RESOURCE_TYPE_AUTHORIZATION);
        $resource = $webhook->getResource();
        static::assertInstanceOf(Authorization::class, $resource);
        $resource->setCustomId(\json_encode(['orderTransactionId' => $transactionId]) ?: null);
        $resource->assign(['id' => 'matching-auth-id']);

        $this->webhookHandler->invoke($webhook, $context);

        $this->assertOrderTransactionState(OrderTransactionStates::STATE_CANCELLED, $transactionId, $context);
    }

    public function testInvokeWithSameInitialState(): void
    {
        $webhook = $this->createWebhookV2(Event::RESOURCE_TYPE_AUTHORIZATION);
        $this->assertInvoke(OrderTransactionStates::STATE_CANCELLED, $webhook, OrderTransactionStates::STATE_CANCELLED);
    }

    #[DataProvider('cancellationProtectedStates')]
    public function testInvokeDoesNotCancelCapturedTransaction(string $state): void
    {
        $webhook = $this->createWebhookV2(Event::RESOURCE_TYPE_AUTHORIZATION);
        $this->assertInvoke($state, $webhook, $state);
    }

    protected function createWebhookHandler(): AuthorizationVoided
    {
        return new AuthorizationVoided(
            $this->orderTransactionRepository,
            new OrderTransactionStateHandler($this->stateMachineRegistry)
        );
    }
}
