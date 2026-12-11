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
use Swag\PayPal\Webhook\Exception\WebhookAlreadyExistsException;
use Symfony\Component\HttpFoundation\Response;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(WebhookAlreadyExistsException::class)]
class WebhookAlreadyExistsExceptionTest extends TestCase
{
    public function testGetStatusCode(): void
    {
        $webhookUrl = 'www.test.de';
        $exception = new WebhookAlreadyExistsException($webhookUrl);

        static::assertSame(\sprintf('WebhookUrl "%s" already exists', $webhookUrl), $exception->getMessage());
        static::assertSame(Response::HTTP_BAD_REQUEST, $exception->getStatusCode());
    }
}
