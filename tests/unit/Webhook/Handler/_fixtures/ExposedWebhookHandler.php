<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Unit\Webhook\Handler\_fixtures;

use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionEntity;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\PayPalSDK\Struct\V1\Webhook\Event;
use Shopware\PayPalSDK\Struct\V2\Order\PurchaseUnit\Payments\Payment;
use Swag\PayPal\Webhook\Handler\AbstractWebhookHandler;

/**
 * @internal
 */
#[Package('checkout')]
class ExposedWebhookHandler extends AbstractWebhookHandler
{
    public function getEventType(): string
    {
        return 'TEST.EVENT';
    }

    public function invoke(Event $webhook, Context $context): void
    {
    }

    public function fetchV2(Payment $payment, ?Context $context = null): OrderTransactionEntity
    {
        return $this->getOrderTransactionV2($payment, $context ?? Context::createDefaultContext());
    }

    public function changeAllowed(OrderTransactionEntity $transaction, string $invalidStatus): bool
    {
        return $this->isChangeAllowed($transaction, $invalidStatus);
    }
}
