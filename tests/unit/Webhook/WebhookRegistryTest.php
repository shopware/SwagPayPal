<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Unit\Webhook;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionDefinition;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;
use Swag\PayPal\Test\Unit\Mock\Webhook\Handler\DummyWebhook;
use Swag\PayPal\Webhook\Exception\WebhookException;
use Swag\PayPal\Webhook\WebhookRegistry;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(WebhookRegistry::class)]
class WebhookRegistryTest extends TestCase
{
    public function testGetWebhookHandler(): void
    {
        $registry = new WebhookRegistry([$this->createDummyWebhook()]);
        $webhook = $registry->getWebhookHandler(DummyWebhook::EVENT_TYPE);

        static::assertInstanceOf(DummyWebhook::class, $webhook);
    }

    public function testGetUnknownWebhookHandler(): void
    {
        $registry = new WebhookRegistry([$this->createDummyWebhook()]);

        $this->expectException(WebhookException::class);
        $this->expectExceptionMessageMatches('/\A' . \preg_quote('No webhook handler found for event "Foo". Shopware does not need to handle this event.', '/') . '\z/');
        $registry->getWebhookHandler('Foo');
    }

    public function testRegisterAlreadyRegisteredWebhook(): void
    {
        $this->expectException(WebhookException::class);
        $this->expectExceptionMessageMatches('/\A' . \preg_quote('The specified event is already registered.', '/') . '\z/');
        new WebhookRegistry([$this->createDummyWebhook(), $this->createDummyWebhook()]);
    }

    private function createDummyWebhook(): DummyWebhook
    {
        /** @var StaticEntityRepository<OrderTransactionCollection> $orderTransactionRepo */
        $orderTransactionRepo = new StaticEntityRepository([], new OrderTransactionDefinition());

        return new DummyWebhook($orderTransactionRepo);
    }
}
