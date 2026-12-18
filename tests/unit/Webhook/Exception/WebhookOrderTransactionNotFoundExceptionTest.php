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
use Swag\PayPal\Webhook\Exception\WebhookOrderTransactionNotFoundException;
use Symfony\Component\HttpFoundation\Response;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(WebhookOrderTransactionNotFoundException::class)]
class WebhookOrderTransactionNotFoundExceptionTest extends TestCase
{
    public function testGetStatusCode(): void
    {
        $webhookType = 'testType';
        $reason = 'with the PayPal ID "testPayPalTransactionId"';
        $exception = new WebhookOrderTransactionNotFoundException($reason, $webhookType);

        static::assertSame(
            \sprintf(
                '[PayPal %s Webhook] Could not find associated order transaction with the PayPal ID "%s"',
                $webhookType,
                'testPayPalTransactionId'
            ),
            $exception->getMessage()
        );
        static::assertSame(Response::HTTP_NOT_FOUND, $exception->getStatusCode());
    }
}
