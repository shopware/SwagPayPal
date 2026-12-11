<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Unit\Webhook\Exception;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Swag\PayPal\Test\Mock\PayPalSDK\MockRequestHandler;
use Swag\PayPal\Webhook\Exception\WebhookIdInvalidException;
use Symfony\Component\HttpFoundation\Response;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(WebhookIdInvalidException::class)]
class WebhookIdInvalidExceptionTest extends TestCase
{
    public function testGetStatusCode(): void
    {
        $webhookId = MockRequestHandler::TEST_WEBHOOK_ID;
        $exception = new WebhookIdInvalidException($webhookId);

        static::assertSame(\sprintf('Webhook with ID "%s" is invalid', $webhookId), $exception->getMessage());
        static::assertSame(Response::HTTP_BAD_REQUEST, $exception->getStatusCode());
    }
}
