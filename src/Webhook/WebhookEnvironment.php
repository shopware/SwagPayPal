<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Webhook;

use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Struct\Struct;
use Swag\PayPal\Checkout\TestMode\TestModeScope;

/**
 * The PayPal environment a webhook event comes from, known by the token of the webhook it was sent to
 *
 * @internal
 */
#[Package('checkout')]
final class WebhookEnvironment extends Struct
{
    public const EXTENSION_NAME = 'swagPayPalWebhookEnvironment';

    /**
     * @param bool $sandbox whether the event comes from the sandbox
     * @param bool $sandboxWebhook whether it was sent to the sandbox webhook of a live sales channel
     */
    public function __construct(
        private readonly bool $sandbox,
        private readonly bool $sandboxWebhook,
    ) {
    }

    public function isSandbox(): bool
    {
        return $this->sandbox;
    }

    /**
     * Whether the event may change the order: test orders are paid in the sandbox, so only sandbox events concern them,
     * and events for the sandbox account of a live sales channel concern only its test orders
     */
    public function accepts(OrderEntity $order): bool
    {
        // see TestModeScope::isTestOrder()
        $testOrder = $order->has(TestModeScope::ORDER_PROPERTY) && $order->get(TestModeScope::ORDER_PROPERTY) === true;

        return $testOrder ? $this->sandbox : !$this->sandboxWebhook;
    }
}
