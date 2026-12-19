<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Unit\Webhook;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Swag\PayPal\Webhook\Exception\WebhookException;
use Swag\PayPal\Webhook\WebhookHandler;
use Swag\PayPal\Webhook\WebhookRegistry;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(WebhookRegistry::class)]
class WebhookRegistryTest extends TestCase
{
    private const EVENT_TYPE = 'PAYPAL_TEST_WEBHOOK';

    public function testGetWebhookHandler(): void
    {
        $handler = self::createWebhookHandler();
        $registry = new WebhookRegistry([$handler]);

        static::assertSame($handler, $registry->getWebhookHandler(self::EVENT_TYPE));
    }

    public function testGetUnknownWebhookHandler(): void
    {
        $registry = new WebhookRegistry([self::createWebhookHandler()]);

        $this->expectException(WebhookException::class);
        $this->expectExceptionMessageMatches('/\A' . \preg_quote('No webhook handler found for event "Foo". Shopware does not need to handle this event.', '/') . '\z/');
        $registry->getWebhookHandler('Foo');
    }

    public function testRegisterAlreadyRegisteredWebhook(): void
    {
        $this->expectException(WebhookException::class);
        $this->expectExceptionMessageMatches('/\A' . \preg_quote('The specified event is already registered.', '/') . '\z/');
        new WebhookRegistry([self::createWebhookHandler(), self::createWebhookHandler()]);
    }

    private static function createWebhookHandler(): WebhookHandler
    {
        $handler = static::createStub(WebhookHandler::class);
        $handler->method('getEventType')->willReturn(self::EVENT_TYPE);

        return $handler;
    }
}
