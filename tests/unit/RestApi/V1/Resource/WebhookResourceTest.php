<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Unit\RestApi\V1\Resource;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Test\TestDefaults;
use Shopware\PayPalSDK\Struct\V1\PatchCollection;
use Shopware\PayPalSDK\Struct\V1\Webhook;
use Shopware\PayPalSDK\Test\Request\TestClient;
use Swag\PayPal\RestApi\Exception\PayPalApiException;
use Swag\PayPal\RestApi\V1\Resource\WebhookResource;
use Swag\PayPal\Test\Mock\PayPalSDK\ApiContextFactoryMock;
use Swag\PayPal\Test\Mock\PayPalSDK\MockRequestHandler;
use Swag\PayPal\Webhook\Exception\WebhookAlreadyExistsException;
use Swag\PayPal\Webhook\Exception\WebhookIdInvalidException;
use Swag\PayPal\Webhook\Exception\WebhookValidationError;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(WebhookResource::class)]
class WebhookResourceTest extends TestCase
{
    public const THROW_EXCEPTION_WITH_RESPONSE = 'getWebhookUrlShouldThrowExceptionWithResponse';

    public const THROW_EXCEPTION_INVALID_ID = 'getWebhookUrlShouldThrowExceptionWithInvalidResourceId';

    public const THROW_EXCEPTION_INVALID_URL = 'updateWebhookUrlShouldThrowExceptionWithInvalidWebhookUrl';

    public const TEST_URL = 'testUrl';

    public const TEST_URL_ALREADY_EXISTS = 'alreadyExistingTestUrl';

    public const TEST_URL_INVALID = 'invalidTestUrl';

    private TestClient $client;

    protected function setUp(): void
    {
        $this->client = MockRequestHandler::createClient();
    }

    public function testCreateWebhook(): void
    {
        $webhookId = $this->createWebHookResource()->createWebhook('url', new Webhook(), TestDefaults::SALES_CHANNEL);

        static::assertSame(MockRequestHandler::TEST_WEBHOOK_ID, $webhookId);
    }

    public function testCreateWebhookThrowsExceptionWithResponse(): void
    {
        $createWebhooks = new Webhook();
        $createWebhooks->assign(['url' => self::TEST_URL]);

        $this->expectException(PayPalApiException::class);
        $this->expectExceptionMessageMatches('/\A' . \preg_quote('The error "TEST" occurred with the following message: ' . MockRequestHandler::GENERAL_CLIENT_EXCEPTION_MESSAGE, '/') . '\z/');
        $this->createWebHookResource()->createWebhook(self::TEST_URL, $createWebhooks, TestDefaults::SALES_CHANNEL);
    }

    public function testCreateWebhookThrowsInvalidWebhookException(): void
    {
        $createWebhooks = new Webhook();
        $createWebhooks->assign(['url' => self::TEST_URL_INVALID]);

        $this->expectException(WebhookValidationError::class);
        $this->expectExceptionMessageMatches('/\A' . \preg_quote(\sprintf('Provided webhook URL "%s" is invalid', self::TEST_URL_INVALID), '/') . '\z/');
        $this->createWebHookResource()->createWebhook(self::TEST_URL_INVALID, $createWebhooks, TestDefaults::SALES_CHANNEL);
    }

    public function testCreateWebhookThrowsExceptionWebhookAlreadyExists(): void
    {
        $createWebhooks = new Webhook();
        $createWebhooks->assign(['url' => self::TEST_URL_ALREADY_EXISTS]);

        $this->expectException(WebhookAlreadyExistsException::class);
        $this->expectExceptionMessageMatches('/\A' . \preg_quote(\sprintf('WebhookUrl "%s" already exists', self::TEST_URL_ALREADY_EXISTS), '/') . '\z/');
        $this->createWebHookResource()->createWebhook(self::TEST_URL_ALREADY_EXISTS, $createWebhooks, TestDefaults::SALES_CHANNEL);
    }

    public function testGetWebhookUrl(): void
    {
        $webhookUrl = $this->createWebHookResource()->getWebhookUrl(MockRequestHandler::TEST_WEBHOOK_ID, TestDefaults::SALES_CHANNEL);

        static::assertSame(MockRequestHandler::GET_WEBHOOK_URL, $webhookUrl);
    }

    public function testGetWebhookUrlThrowsExceptionInvalidId(): void
    {
        $this->expectException(WebhookIdInvalidException::class);
        $this->expectExceptionMessageMatches('/\A' . \preg_quote(\sprintf('Webhook with ID "%s" is invalid', self::THROW_EXCEPTION_INVALID_ID), '/') . '\z/');
        $this->createWebHookResource()->getWebhookUrl(self::THROW_EXCEPTION_INVALID_ID, TestDefaults::SALES_CHANNEL);
    }

    public function testGetWebhookUrlThrowsExceptionWithResponse(): void
    {
        $this->expectException(PayPalApiException::class);
        $this->expectExceptionMessageMatches('/\A' . \preg_quote('The error "TEST" occurred with the following message: ' . MockRequestHandler::GENERAL_CLIENT_EXCEPTION_MESSAGE, '/') . '\z/');
        $this->createWebHookResource()->getWebhookUrl(self::THROW_EXCEPTION_WITH_RESPONSE, TestDefaults::SALES_CHANNEL);
    }

    public function testDeleteWebhook(): void
    {
        $this->createWebHookResource()->deleteWebhook(MockRequestHandler::TEST_WEBHOOK_ID, TestDefaults::SALES_CHANNEL);

        $request = $this->client->getLast()?->getRequest();
        static::assertNotNull($request);
        static::assertSame('DELETE', $request->getMethod());
        static::assertStringEndsWith('/webhooks/' . MockRequestHandler::TEST_WEBHOOK_ID, $request->getUri()->getPath());
    }

    public function testDeleteWebhookThrowsExceptionInvalidId(): void
    {
        $this->expectException(WebhookIdInvalidException::class);
        $this->expectExceptionMessageMatches('/\A' . \preg_quote(\sprintf('Webhook with ID "%s" is invalid', self::THROW_EXCEPTION_INVALID_ID), '/') . '\z/');
        $this->createWebHookResource()->deleteWebhook(self::THROW_EXCEPTION_INVALID_ID, TestDefaults::SALES_CHANNEL);
    }

    public function testUpdateWebhook(): void
    {
        $this->createWebHookResource()->updateWebhook(self::TEST_URL, '', TestDefaults::SALES_CHANNEL);

        $body = $this->client->getLastWhere(static fn ($context) => $context->getRequest()->getMethod() === 'PATCH')?->getRequestBody();
        static::assertIsArray($body);
        $patches = PatchCollection::createFromAssociative($body);
        static::assertCount(1, $patches);
        static::assertSame(self::TEST_URL, $patches->getAt(0)?->getValue());
    }

    public function testUpdateWebhookWithInvalidResourceId(): void
    {
        $this->expectException(WebhookIdInvalidException::class);
        $this->expectExceptionMessageMatches('/\A' . \preg_quote(\sprintf('Webhook with ID "%s" is invalid', self::THROW_EXCEPTION_INVALID_ID), '/') . '\z/');
        $this->createWebHookResource()->updateWebhook('', self::THROW_EXCEPTION_INVALID_ID, TestDefaults::SALES_CHANNEL);
    }

    public function testUpdateWebhookThrowsInvalidUrlException(): void
    {
        $createWebhooks = new Webhook();
        $createWebhooks->assign(['url' => self::TEST_URL]);

        $this->expectException(PayPalApiException::class);
        $this->expectExceptionMessageMatches('/\A' . \preg_quote('The error "TEST" occurred with the following message: ' . MockRequestHandler::GENERAL_CLIENT_EXCEPTION_MESSAGE, '/') . '\z/');
        $this->createWebHookResource()->updateWebhook('', MockRequestHandler::TEST_WEBHOOK_ID, TestDefaults::SALES_CHANNEL);
    }

    public function testUpdateWebhookThrowsExceptionWithResponse(): void
    {
        $createWebhooks = new Webhook();
        $createWebhooks->assign(['url' => self::TEST_URL]);

        $this->expectException(WebhookValidationError::class);
        $this->expectExceptionMessageMatches('/\A' . \preg_quote(\sprintf('Provided webhook URL "%s" is invalid', self::TEST_URL), '/') . '\z/');
        $this->createWebHookResource()->updateWebhook(self::TEST_URL, self::THROW_EXCEPTION_INVALID_URL, TestDefaults::SALES_CHANNEL);
    }

    private function createWebHookResource(): WebhookResource
    {
        return new WebhookResource(MockRequestHandler::createGateways($this->client)->webhookGateway(), new ApiContextFactoryMock());
    }
}
