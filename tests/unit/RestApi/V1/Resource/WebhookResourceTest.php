<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Unit\RestApi\V1\Resource;

use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Test\TestDefaults;
use Shopware\PayPalSDK\Struct\V1\PatchCollection;
use Shopware\PayPalSDK\Struct\V1\Webhook;
use Shopware\PayPalSDK\Test\Gateway\TestGateways;
use Shopware\PayPalSDK\Test\Request\TestClient;
use Swag\PayPal\RestApi\Exception\PayPalApiException;
use Swag\PayPal\RestApi\RequestService;
use Swag\PayPal\RestApi\V1\Resource\WebhookResource;
use Swag\PayPal\Test\Unit\Mock\RestApi\ApiContextFactoryMock;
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
    private const WEBHOOK_ID = 'testWebhookId';

    private const TEST_URL = 'testUrl';

    private const ERROR_MESSAGE = 'generalClientExceptionMessage';

    private TestClient $client;

    protected function setUp(): void
    {
        $this->client = new TestClient();
    }

    public function testCreateWebhookReturnsTheIdOfTheCreatedWebhook(): void
    {
        $webhookId = $this->createWebHookResource(200, ['id' => self::WEBHOOK_ID])->createWebhook('url', new Webhook(), TestDefaults::SALES_CHANNEL);

        static::assertSame(self::WEBHOOK_ID, $webhookId);
    }

    public function testCreateWebhookThrowsExceptionWithResponse(): void
    {
        $createWebhooks = new Webhook();
        $createWebhooks->assign(['url' => self::TEST_URL]);

        $this->expectException(PayPalApiException::class);
        $this->expectExceptionMessageMatches('/\A' . \preg_quote('The error "TEST" occurred with the following message: ' . self::ERROR_MESSAGE, '/') . '\z/');
        $this->createWebHookResource(400, self::createError('TEST'))->createWebhook(self::TEST_URL, $createWebhooks, TestDefaults::SALES_CHANNEL);
    }

    public function testCreateWebhookThrowsInvalidWebhookException(): void
    {
        $createWebhooks = new Webhook();
        $createWebhooks->assign(['url' => self::TEST_URL]);

        $this->expectException(WebhookValidationError::class);
        $this->expectExceptionMessageMatches('/\A' . \preg_quote(\sprintf('Provided webhook URL "%s" is invalid', self::TEST_URL), '/') . '\z/');
        $this->createWebHookResource(400, self::createError('VALIDATION_ERROR'))->createWebhook(self::TEST_URL, $createWebhooks, TestDefaults::SALES_CHANNEL);
    }

    public function testCreateWebhookThrowsExceptionWebhookAlreadyExists(): void
    {
        $createWebhooks = new Webhook();
        $createWebhooks->assign(['url' => self::TEST_URL]);

        $this->expectException(WebhookAlreadyExistsException::class);
        $this->expectExceptionMessageMatches('/\A' . \preg_quote(\sprintf('WebhookUrl "%s" already exists', self::TEST_URL), '/') . '\z/');
        $this->createWebHookResource(400, self::createError('WEBHOOK_URL_ALREADY_EXISTS'))->createWebhook(self::TEST_URL, $createWebhooks, TestDefaults::SALES_CHANNEL);
    }

    public function testGetWebhookUrl(): void
    {
        $webhookUrl = $this->createWebHookResource(200, ['url' => self::TEST_URL])->getWebhookUrl(self::WEBHOOK_ID, TestDefaults::SALES_CHANNEL);

        static::assertSame(self::TEST_URL, $webhookUrl);
    }

    public function testGetWebhookUrlThrowsExceptionInvalidId(): void
    {
        $this->expectException(WebhookIdInvalidException::class);
        $this->expectExceptionMessageMatches('/\A' . \preg_quote(\sprintf('Webhook with ID "%s" is invalid', self::WEBHOOK_ID), '/') . '\z/');
        $this->createWebHookResource(400, self::createError('INVALID_RESOURCE_ID'))->getWebhookUrl(self::WEBHOOK_ID, TestDefaults::SALES_CHANNEL);
    }

    public function testGetWebhookUrlThrowsExceptionWithResponse(): void
    {
        $this->expectException(PayPalApiException::class);
        $this->expectExceptionMessageMatches('/\A' . \preg_quote('The error "TEST" occurred with the following message: ' . self::ERROR_MESSAGE, '/') . '\z/');
        $this->createWebHookResource(400, self::createError('TEST'))->getWebhookUrl(self::WEBHOOK_ID, TestDefaults::SALES_CHANNEL);
    }

    public function testDeleteWebhookSendsADeleteRequestForTheWebhookId(): void
    {
        $this->createWebHookResource(204, null)->deleteWebhook(self::WEBHOOK_ID, TestDefaults::SALES_CHANNEL);

        $request = $this->client->getLast()?->getRequest();
        static::assertNotNull($request);
        static::assertSame('DELETE', $request->getMethod());
        static::assertStringEndsWith('/webhooks/' . self::WEBHOOK_ID, $request->getUri()->getPath());
    }

    public function testDeleteWebhookThrowsExceptionInvalidId(): void
    {
        $this->expectException(WebhookIdInvalidException::class);
        $this->expectExceptionMessageMatches('/\A' . \preg_quote(\sprintf('Webhook with ID "%s" is invalid', self::WEBHOOK_ID), '/') . '\z/');
        $this->createWebHookResource(400, self::createError('INVALID_RESOURCE_ID'))->deleteWebhook(self::WEBHOOK_ID, TestDefaults::SALES_CHANNEL);
    }

    public function testUpdateWebhookSendsASinglePatchWithTheNewUrl(): void
    {
        $this->createWebHookResource(200, [])->updateWebhook(self::TEST_URL, '', TestDefaults::SALES_CHANNEL);

        $body = $this->client->getLastWhere(static fn ($context) => $context->getRequest()->getMethod() === 'PATCH')?->getRequestBody();
        static::assertIsArray($body);
        $patches = PatchCollection::createFromAssociative($body);
        static::assertCount(1, $patches);
        static::assertSame(self::TEST_URL, $patches->getAt(0)?->getValue());
    }

    public function testUpdateWebhookWithInvalidResourceId(): void
    {
        $this->expectException(WebhookIdInvalidException::class);
        $this->expectExceptionMessageMatches('/\A' . \preg_quote(\sprintf('Webhook with ID "%s" is invalid', self::WEBHOOK_ID), '/') . '\z/');
        $this->createWebHookResource(400, self::createError('INVALID_RESOURCE_ID'))->updateWebhook('', self::WEBHOOK_ID, TestDefaults::SALES_CHANNEL);
    }

    public function testUpdateWebhookThrowsInvalidUrlException(): void
    {
        $createWebhooks = new Webhook();
        $createWebhooks->assign(['url' => self::TEST_URL]);

        $this->expectException(PayPalApiException::class);
        $this->expectExceptionMessageMatches('/\A' . \preg_quote('The error "TEST" occurred with the following message: ' . self::ERROR_MESSAGE, '/') . '\z/');
        $this->createWebHookResource(400, self::createError('TEST'))->updateWebhook('', self::WEBHOOK_ID, TestDefaults::SALES_CHANNEL);
    }

    public function testUpdateWebhookThrowsExceptionWithResponse(): void
    {
        $createWebhooks = new Webhook();
        $createWebhooks->assign(['url' => self::TEST_URL]);

        $this->expectException(WebhookValidationError::class);
        $this->expectExceptionMessageMatches('/\A' . \preg_quote(\sprintf('Provided webhook URL "%s" is invalid', self::TEST_URL), '/') . '\z/');
        $this->createWebHookResource(400, self::createError('VALIDATION_ERROR'))->updateWebhook(self::TEST_URL, self::WEBHOOK_ID, TestDefaults::SALES_CHANNEL);
    }

    /**
     * @param array<mixed>|null $body
     */
    private function createWebHookResource(int $status, ?array $body): WebhookResource
    {
        $this->client->addResponse(new Response($status, [], $body === null ? null : \json_encode($body, \JSON_THROW_ON_ERROR)));
        $contextFactory = new ApiContextFactoryMock();
        $gateways = new TestGateways($this->client, new RequestService());
        $gateways->setCachedToken($contextFactory->getApiContext(TestDefaults::SALES_CHANNEL));

        return new WebhookResource($gateways->webhookGateway(), $contextFactory);
    }

    /**
     * @return array{name: string, message: string}
     */
    private static function createError(string $name): array
    {
        return ['name' => $name, 'message' => self::ERROR_MESSAGE];
    }
}
