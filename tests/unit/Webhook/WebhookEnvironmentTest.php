<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Unit\Webhook;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionEntity;
use Shopware\Core\Framework\Log\Package;
use Swag\PayPal\SwagPayPal;
use Swag\PayPal\Test\Unit\_fixtures\TestOrderFactory;
use Swag\PayPal\Webhook\WebhookEnvironment;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(WebhookEnvironment::class)]
class WebhookEnvironmentTest extends TestCase
{
    #[DataProvider('provideEvents')]
    public function testAccepts(WebhookEnvironment $environment, bool $testOrder, bool $expected, ?bool $recordedSandbox = null): void
    {
        $transaction = new OrderTransactionEntity();
        $transaction->setOrder(TestOrderFactory::createOrder($testOrder));
        if ($recordedSandbox !== null) {
            $transaction->setCustomFields([SwagPayPal::ORDER_TRANSACTION_CUSTOM_FIELDS_PAYPAL_IS_SANDBOX => $recordedSandbox]);
        }

        static::assertSame($expected, $environment->accepts($transaction));
    }

    public static function provideEvents(): \Generator
    {
        $liveWebhook = new WebhookEnvironment(false, false);
        $webhookOfASandboxSalesChannel = new WebhookEnvironment(true, false);
        $sandboxWebhookOfALiveSalesChannel = new WebhookEnvironment(true, true);

        yield 'live event, live order' => [$liveWebhook, false, true];
        yield 'live event, test order' => [$liveWebhook, true, false];
        yield 'sandbox sales channel, live order' => [$webhookOfASandboxSalesChannel, false, true];
        yield 'sandbox sales channel, test order' => [$webhookOfASandboxSalesChannel, true, true];
        yield 'sandbox webhook of a live sales channel, live order' => [$sandboxWebhookOfALiveSalesChannel, false, false];
        yield 'sandbox webhook of a live sales channel, test order' => [$sandboxWebhookOfALiveSalesChannel, true, true];
        // paid by a plugin version before test orders
        yield 'live event, test order paid live' => [$liveWebhook, true, true, false];
        yield 'sandbox webhook of a live sales channel, test order paid live' => [$sandboxWebhookOfALiveSalesChannel, true, false, false];
    }
}
