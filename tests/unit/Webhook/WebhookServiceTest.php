<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Unit\Webhook;

use Monolog\Level;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Test\TestDefaults;
use Shopware\PayPalSDK\Struct\V1\Webhook;
use Shopware\PayPalSDK\Struct\V1\Webhook\Event;
use Shopware\PayPalSDK\Struct\V1\Webhook\WebhookCollection;
use Swag\PayPal\RestApi\V1\Resource\WebhookResource;
use Swag\PayPal\Setting\Service\CredentialsUtil;
use Swag\PayPal\Setting\Settings;
use Swag\PayPal\Test\Unit\Mock\Setting\Service\SystemConfigServiceMock;
use Swag\PayPal\Test\Unit\Util\Log\PayPalLogTrait;
use Swag\PayPal\Util\Log\Log;
use Swag\PayPal\Util\Log\LogCode;
use Swag\PayPal\Webhook\Exception\WebhookAlreadyExistsException;
use Swag\PayPal\Webhook\Exception\WebhookAppUrlMissingException;
use Swag\PayPal\Webhook\Exception\WebhookIdInvalidException;
use Swag\PayPal\Webhook\Registration\WebhookRegistrationChecker;
use Swag\PayPal\Webhook\Registration\WebhookUrlBuilder;
use Swag\PayPal\Webhook\WebhookHandler;
use Swag\PayPal\Webhook\WebhookRegistry;
use Swag\PayPal\Webhook\WebhookService;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Routing\Loader\ClosureLoader;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;
use Symfony\Component\Routing\Router;
use Symfony\Component\Routing\RouterInterface;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(WebhookService::class)]
class WebhookServiceTest extends TestCase
{
    use PayPalLogTrait;

    public const THROW_WEBHOOK_ID_INVALID = 'webhookIdInvalid';

    public const ALREADY_EXISTING_WEBHOOK_ID = 'alreadyExistingTestWebhookId';
    public const ALREADY_EXISTING_WEBHOOK_EXECUTE_TOKEN = 'testWebhookExecuteToken';

    private const WEBHOOK_URL = 'testWebhookUrl';
    private const WEBHOOK_ID = 'testWebhookId';
    private const WEBHOOK_EVENT_TYPE = 'PAYPAL_TEST_WEBHOOK';

    private WebhookHandler&MockObject $webhookHandler;

    private SystemConfigServiceMock $systemConfig;

    private RouterInterface&MockObject $router;

    /**
     * @var WebhookResource&MockObject
     */
    private WebhookResource $webhookResource;

    private WebhookService $webhookService;

    protected function setUp(): void
    {
        $this->webhookHandler = $this->createMock(WebhookHandler::class);
        $this->webhookHandler->method('getEventType')->willReturn(self::WEBHOOK_EVENT_TYPE);
        $this->systemConfig = SystemConfigServiceMock::createWithCredentials();

        $this->router = $this->createMock(RouterInterface::class);

        $this->webhookResource = $this->createMock(WebhookResource::class);

        $urlBuilder = new WebhookUrlBuilder($this->router, new RequestStack(), $this->systemConfig, '');
        $this->webhookService = new WebhookService(
            $this->webhookResource,
            new WebhookRegistry([$this->webhookHandler]),
            $this->systemConfig,
            new WebhookRegistrationChecker($this->webhookResource, $this->systemConfig, $urlBuilder, new CredentialsUtil($this->systemConfig)),
            $urlBuilder,
            new CredentialsUtil($this->systemConfig),
            $this->createPayPalLogger(),
        );
    }

    public function testStatusWebhookWithoutId(): void
    {
        $result = $this->webhookService->getStatus(null);

        static::assertSame(WebhookService::STATUS_WEBHOOK_MISSING, $result);
    }

    public function testStatusWebhookWithoutRegisteredWebhook(): void
    {
        $this->systemConfig->set(Settings::WEBHOOK_ID, self::THROW_WEBHOOK_ID_INVALID);

        $this->webhookResource
            ->expects($this->once())
            ->method('getWebhookUrl')
            ->with(self::THROW_WEBHOOK_ID_INVALID, null)
            ->willThrowException(new WebhookIdInvalidException(self::THROW_WEBHOOK_ID_INVALID));

        $result = $this->webhookService->getStatus(null);

        static::assertSame(WebhookService::STATUS_WEBHOOK_MISSING, $result);
    }

    public function testStatusWebhookRegisteredWebhookEqualsPayPals(): void
    {
        $this->systemConfig->set(Settings::WEBHOOK_ID, 'someId');
        $this->systemConfig->set(Settings::WEBHOOK_EXECUTE_TOKEN, 'someToken');

        $localUrl = 'https://unit.test/webhook?' . WebhookService::PAYPAL_WEBHOOK_TOKEN_NAME . '=someToken';

        $this->router
            ->expects($this->once())
            ->method('generate')
            ->with('api.action.paypal.webhook.execute', [WebhookService::PAYPAL_WEBHOOK_TOKEN_NAME => 'someToken'], RouterInterface::ABSOLUTE_URL)
            ->willReturn($localUrl);

        $this->webhookResource
            ->expects($this->once())
            ->method('getWebhookUrl')
            ->with('someId', null)
            ->willReturn($localUrl);

        $result = $this->webhookService->getStatus(null);

        static::assertSame(WebhookService::STATUS_WEBHOOK_VALID, $result);
    }

    public function testStatusWebhookRegisteredWebhookNotEqualsPayPals(): void
    {
        $this->systemConfig->set(Settings::WEBHOOK_ID, 'someId');
        $this->systemConfig->set(Settings::WEBHOOK_EXECUTE_TOKEN, 'someToken');

        $localUrl = 'https://unit.test/webhook?' . WebhookService::PAYPAL_WEBHOOK_TOKEN_NAME . '=someToken';
        $remoteUrlWithDifferentToken = 'https://unit.test/webhook?' . WebhookService::PAYPAL_WEBHOOK_TOKEN_NAME . '=differentToken';

        $this->router
            ->expects($this->once())
            ->method('generate')
            ->with('api.action.paypal.webhook.execute', [WebhookService::PAYPAL_WEBHOOK_TOKEN_NAME => 'someToken'], RouterInterface::ABSOLUTE_URL)
            ->willReturn($localUrl);

        $this->webhookResource
            ->expects($this->once())
            ->method('getWebhookUrl')
            ->with('someId', null)
            ->willReturn($remoteUrlWithDifferentToken);

        $result = $this->webhookService->getStatus(null);

        static::assertSame(WebhookService::STATUS_WEBHOOK_INVALID, $result);
    }

    public function testRegisterWebhookWithAlreadyExistingTokenAndId(): void
    {
        $this->router
            ->expects($this->once())
            ->method('generate')
            ->with('api.action.paypal.webhook.execute', [WebhookService::PAYPAL_WEBHOOK_TOKEN_NAME => 'someToken'], RouterInterface::ABSOLUTE_URL)
            ->willReturn(self::WEBHOOK_URL);

        $this->webhookResource
            ->expects($this->once())
            ->method('getWebhookUrl')
            ->with('someId', null)
            ->willReturn(self::WEBHOOK_URL);

        $this->systemConfig->set(Settings::WEBHOOK_ID, 'someId');
        $this->systemConfig->set(Settings::WEBHOOK_EXECUTE_TOKEN, 'someToken');

        $result = $this->webhookService->registerWebhook(null);

        static::assertSame(WebhookService::NO_WEBHOOK_ACTION_REQUIRED, $result);
    }

    public function testRegisterWebhookWithoutTokenButWithId(): void
    {
        $this->systemConfig->set(Settings::WEBHOOK_ID, self::THROW_WEBHOOK_ID_INVALID);
        $this->router->method('generate')->willReturn(self::WEBHOOK_URL);

        $this->webhookResource
            ->expects($this->once())
            ->method('getWebhookUrl')
            ->with(self::THROW_WEBHOOK_ID_INVALID, null)
            ->willThrowException(new WebhookIdInvalidException('someId'));

        $this->webhookResource
            ->expects($this->once())
            ->method('updateWebhook')
            ->with(self::WEBHOOK_URL, self::THROW_WEBHOOK_ID_INVALID, null)
            ->willThrowException(new WebhookIdInvalidException('someId'));

        $this->webhookResource
            ->expects($this->once())
            ->method('createWebhook')
            ->with(self::WEBHOOK_URL, static::anything(), null)
            ->willThrowException(new WebhookAlreadyExistsException(self::WEBHOOK_URL));

        $this->webhookResource
            ->expects($this->once())
            ->method('getAllWebhooks')
            ->with(null)
            ->willReturn(
                new WebhookCollection([(new Webhook())->assign([
                    'id' => 'someId',
                    'url' => self::WEBHOOK_URL,
                ])])
            );

        $result = $this->webhookService->registerWebhook(null);

        static::assertSame(WebhookService::NO_WEBHOOK_ACTION_REQUIRED, $result);
        static::assertSame('someId', $this->systemConfig->getString(Settings::WEBHOOK_ID));
    }

    public function testRegisterWebhookWithInvalidId(): void
    {
        $this->systemConfig->set(Settings::WEBHOOK_ID, self::THROW_WEBHOOK_ID_INVALID);
        $this->router->method('generate')->willReturn(self::WEBHOOK_URL);

        $this->webhookResource
            ->expects($this->once())
            ->method('updateWebhook')
            ->with(static::anything(), self::THROW_WEBHOOK_ID_INVALID, null);

        $result = $this->webhookService->registerWebhook(null);

        static::assertSame(WebhookService::WEBHOOK_UPDATED, $result);
        $this->assertSingleLog('Updated the URL of PayPal webhook {webhookId}', LogCode::WEBHOOK_UPDATED, self::THROW_WEBHOOK_ID_INVALID);
    }

    public function testRegisterWebhookWithoutTokenAndId(): void
    {
        $this->webhookResource
            ->expects($this->once())
            ->method('createWebhook')
            ->with(static::anything(), static::anything(), null)
            ->willReturn(self::WEBHOOK_ID);

        $result = $this->webhookService->registerWebhook(null);

        static::assertSame(WebhookService::WEBHOOK_CREATED, $result);
        static::assertSame(self::WEBHOOK_ID, $this->systemConfig->getString(Settings::WEBHOOK_ID));
        static::assertSame(WebhookService::PAYPAL_WEBHOOK_TOKEN_LENGTH, \mb_strlen($this->systemConfig->getString(Settings::WEBHOOK_EXECUTE_TOKEN)));
        $this->assertSingleLog('Registered PayPal webhook {webhookId}', LogCode::WEBHOOK_REGISTERED, self::WEBHOOK_ID);
    }

    public function testRegisterWebhookCreatesForTheConfiguredSource(): void
    {
        [$service] = $this->createServiceWithAppUrl('https://app.example');
        $this->systemConfig->set(Settings::WEBHOOK_EXECUTE_TOKEN, 't');
        $this->systemConfig->set(Settings::WEBHOOK_URL_SOURCE, 'app_url');

        $this->webhookResource
            ->expects($this->once())
            ->method('createWebhook')
            ->with('https://app.example/api/_action/paypal/webhook/execute?sw-token=t')
            ->willReturn(self::WEBHOOK_ID);

        static::assertSame(WebhookService::WEBHOOK_CREATED, $service->registerWebhook(null));
    }

    public function testRegisterWebhookUpdatesAnOwnWebhookOfASalesChannelForTheRootSource(): void
    {
        [$service] = $this->createServiceWithAppUrl('https://app.example');
        $this->systemConfig->set(Settings::WEBHOOK_ID, 'rootId');
        $this->systemConfig->set(Settings::WEBHOOK_EXECUTE_TOKEN, 'rootToken');
        $this->systemConfig->set(Settings::WEBHOOK_URL_SOURCE, 'app_url');
        $this->systemConfig->set(Settings::WEBHOOK_ID, 'ownId', TestDefaults::SALES_CHANNEL);
        $this->systemConfig->set(Settings::WEBHOOK_EXECUTE_TOKEN, 'ownToken', TestDefaults::SALES_CHANNEL);
        $this->systemConfig->set(Settings::WEBHOOK_URL_SOURCE, 'administration', TestDefaults::SALES_CHANNEL);

        $this->webhookResource->method('getWebhookUrl')->willReturn('https://shop.example/api/_action/paypal/webhook/execute?sw-token=ownToken');
        $this->webhookResource->expects($this->never())->method('createWebhook');
        $this->webhookResource->expects($this->never())->method('deleteWebhook');
        $this->webhookResource
            ->expects($this->once())
            ->method('updateWebhook')
            ->with('https://app.example/api/_action/paypal/webhook/execute?sw-token=ownToken', 'ownId', TestDefaults::SALES_CHANNEL);

        static::assertSame(WebhookService::WEBHOOK_UPDATED, $service->registerWebhook(TestDefaults::SALES_CHANNEL));
    }

    public function testRegisterWebhookUpdatesTheRootWebhookForAnInheritingSalesChannel(): void
    {
        [$service] = $this->createServiceWithAppUrl('https://app.example');
        $this->systemConfig->set(Settings::WEBHOOK_ID, 'rootId');
        $this->systemConfig->set(Settings::WEBHOOK_EXECUTE_TOKEN, 'rootToken');
        $this->systemConfig->set(Settings::WEBHOOK_URL_SOURCE, 'app_url');

        $this->webhookResource->method('getWebhookUrl')->willReturn('https://shop.example/api/_action/paypal/webhook/execute?sw-token=rootToken');
        $this->webhookResource->expects($this->never())->method('createWebhook');
        $this->webhookResource
            ->expects($this->once())
            ->method('updateWebhook')
            ->with('https://app.example/api/_action/paypal/webhook/execute?sw-token=rootToken', 'rootId', null);

        static::assertSame(WebhookService::WEBHOOK_UPDATED, $service->registerWebhook(TestDefaults::SALES_CHANNEL));
        static::assertSame([], $this->systemConfig->getDomain(Settings::SYSTEM_CONFIG_DOMAIN, TestDefaults::SALES_CHANNEL));
    }

    public function testRegisterWebhookCreatesTheMissingRootWebhookForAnInheritingSalesChannel(): void
    {
        $this->webhookResource
            ->expects($this->once())
            ->method('createWebhook')
            ->with(static::anything(), static::anything(), null)
            ->willReturn(self::WEBHOOK_ID);

        static::assertSame(WebhookService::WEBHOOK_CREATED, $this->webhookService->registerWebhook(TestDefaults::SALES_CHANNEL));
        static::assertSame(self::WEBHOOK_ID, $this->systemConfig->getString(Settings::WEBHOOK_ID));
        static::assertSame([], $this->systemConfig->getDomain(Settings::SYSTEM_CONFIG_DOMAIN, TestDefaults::SALES_CHANNEL));
    }

    /**
     * @param array<string, bool|string> $rootSettings
     * @param array<string, bool|string> $salesChannelSettings
     */
    #[DataProvider('ownWebhookProvider')]
    public function testRegisterWebhookCreatesAnOwnWebhookForASalesChannel(array $rootSettings, array $salesChannelSettings): void
    {
        $this->systemConfig->set(Settings::WEBHOOK_ID, 'rootId');
        $this->systemConfig->set(Settings::WEBHOOK_EXECUTE_TOKEN, 'rootToken');
        foreach ($rootSettings as $key => $value) {
            $this->systemConfig->set($key, $value);
        }
        foreach ($salesChannelSettings as $key => $value) {
            $this->systemConfig->set($key, $value, TestDefaults::SALES_CHANNEL);
        }

        $this->webhookResource->expects($this->never())->method('updateWebhook');
        $this->webhookResource
            ->expects($this->once())
            ->method('createWebhook')
            ->with(static::anything(), static::anything(), TestDefaults::SALES_CHANNEL)
            ->willReturn(self::WEBHOOK_ID);

        static::assertSame(WebhookService::WEBHOOK_CREATED, $this->webhookService->registerWebhook(TestDefaults::SALES_CHANNEL));
        static::assertSame('rootId', $this->systemConfig->getString(Settings::WEBHOOK_ID));
        static::assertSame(self::WEBHOOK_ID, $this->systemConfig->getString(Settings::WEBHOOK_ID, TestDefaults::SALES_CHANNEL));
        static::assertNotSame('rootToken', $this->systemConfig->getString(Settings::WEBHOOK_EXECUTE_TOKEN, TestDefaults::SALES_CHANNEL));
    }

    /**
     * @return iterable<string, array{array<string, bool|string>, array<string, bool|string>}>
     */
    public static function ownWebhookProvider(): iterable
    {
        yield 'own client ID' => [[], [Settings::CLIENT_ID => 'ownClientId']];
        yield 'own sandbox mode' => [[Settings::CLIENT_ID_SANDBOX => 'sandboxClientId'], [Settings::SANDBOX => true]];
        yield 'root in a local environment' => [[Settings::IS_LOCAL_ENVIRONMENT => true], [Settings::IS_LOCAL_ENVIRONMENT => false]];
    }

    public function testRegisterWebhookUpdatesTheUrlForAChangedSource(): void
    {
        [$service] = $this->createServiceWithAppUrl('https://app.example');
        $this->systemConfig->set(Settings::WEBHOOK_ID, 'someId');
        $this->systemConfig->set(Settings::WEBHOOK_EXECUTE_TOKEN, 't');
        $this->systemConfig->set(Settings::WEBHOOK_URL_SOURCE, 'app_url');

        $this->webhookResource->method('getWebhookUrl')->willReturn('https://shop.example/api/_action/paypal/webhook/execute?sw-token=t');
        $this->webhookResource
            ->expects($this->once())
            ->method('updateWebhook')
            ->with('https://app.example/api/_action/paypal/webhook/execute?sw-token=t', 'someId', null);

        static::assertSame(WebhookService::WEBHOOK_UPDATED, $service->registerWebhook(null));
    }

    public function testRegisterWebhookDoesNothingForAnUpToDateRegistration(): void
    {
        [$service] = $this->createServiceWithAppUrl('https://app.example');
        $this->systemConfig->set(Settings::WEBHOOK_ID, 'someId');
        $this->systemConfig->set(Settings::WEBHOOK_EXECUTE_TOKEN, 't');

        $this->webhookResource->method('getWebhookUrl')->willReturn('https://shop.example/api/_action/paypal/webhook/execute?sw-token=t');
        $this->webhookResource->expects($this->never())->method('updateWebhook');

        static::assertSame(WebhookService::NO_WEBHOOK_ACTION_REQUIRED, $service->registerWebhook(null));
    }

    public function testRegisterWebhookWithoutAppUrlFails(): void
    {
        [$service] = $this->createServiceWithAppUrl('');
        $this->systemConfig->set(Settings::WEBHOOK_URL_SOURCE, 'app_url');

        $this->webhookResource->expects($this->never())->method('createWebhook');

        $this->expectException(WebhookAppUrlMissingException::class);

        $service->registerWebhook(null);
    }

    public function testGetStatusChecksTheConfiguredUrl(): void
    {
        [$service] = $this->createServiceWithAppUrl('https://app.example');
        $this->systemConfig->set(Settings::WEBHOOK_ID, 'someId');
        $this->systemConfig->set(Settings::WEBHOOK_EXECUTE_TOKEN, 't');
        $this->webhookResource->method('getWebhookUrl')->willReturn('https://app.example/api/_action/paypal/webhook/execute?sw-token=t');

        static::assertSame(WebhookService::STATUS_WEBHOOK_INVALID, $service->getStatus(null));

        $this->systemConfig->set(Settings::WEBHOOK_URL_SOURCE, 'app_url');

        static::assertSame(WebhookService::STATUS_WEBHOOK_VALID, $service->getStatus(null));
    }

    public function testDeregisterWebhookWithExistingInheritedId(): void
    {
        $this->systemConfig->set(Settings::WEBHOOK_ID, self::ALREADY_EXISTING_WEBHOOK_ID);
        $this->systemConfig->set(Settings::WEBHOOK_EXECUTE_TOKEN, self::ALREADY_EXISTING_WEBHOOK_EXECUTE_TOKEN);

        // No deletion on inherited id
        $this->webhookResource->expects($this->never())->method('deleteWebhook');

        $result = $this->webhookService->deregisterWebhook(TestDefaults::SALES_CHANNEL);

        static::assertSame(WebhookService::NO_WEBHOOK_ACTION_REQUIRED, $result);
        static::assertSame(self::ALREADY_EXISTING_WEBHOOK_ID, $this->systemConfig->get(Settings::WEBHOOK_ID));
        static::assertSame(self::ALREADY_EXISTING_WEBHOOK_EXECUTE_TOKEN, $this->systemConfig->get(Settings::WEBHOOK_EXECUTE_TOKEN));
    }

    public function testDeregisterWebhookWithExistingId(): void
    {
        [$service] = $this->createServiceWithAppUrl('https://app.example');
        $this->systemConfig->set(Settings::WEBHOOK_ID, self::ALREADY_EXISTING_WEBHOOK_ID);
        $this->systemConfig->set(Settings::WEBHOOK_EXECUTE_TOKEN, self::ALREADY_EXISTING_WEBHOOK_EXECUTE_TOKEN);

        $this->webhookResource->method('getWebhookUrl')->willReturn('https://shop.example/api/_action/paypal/webhook/execute?sw-token=previousToken');
        $this->webhookResource
            ->expects($this->once())
            ->method('deleteWebhook')
            ->with(self::ALREADY_EXISTING_WEBHOOK_ID, null);

        $result = $service->deregisterWebhook(null);

        static::assertSame(WebhookService::WEBHOOK_DELETED, $result);
        static::assertNull($this->systemConfig->get(Settings::WEBHOOK_ID));
        static::assertNull($this->systemConfig->get(Settings::WEBHOOK_EXECUTE_TOKEN));
        $this->assertSingleLog('Removed PayPal webhook {webhookId}', LogCode::WEBHOOK_DEREGISTERED, self::ALREADY_EXISTING_WEBHOOK_ID);
    }

    #[DataProvider('provideWebhooksOfAnotherShop')]
    public function testDeregisterWebhookOnlyForgetsTheWebhookOfAnotherShop(string $appUrl, string $urlSource, string $registeredUrl): void
    {
        [$service] = $this->createServiceWithAppUrl($appUrl);
        $this->systemConfig->set(Settings::WEBHOOK_URL_SOURCE, $urlSource);
        $this->systemConfig->set(Settings::WEBHOOK_ID, self::ALREADY_EXISTING_WEBHOOK_ID);
        $this->systemConfig->set(Settings::WEBHOOK_EXECUTE_TOKEN, self::ALREADY_EXISTING_WEBHOOK_EXECUTE_TOKEN);

        $this->webhookResource->method('getWebhookUrl')->willReturn($registeredUrl);
        $this->webhookResource->expects($this->never())->method('deleteWebhook');

        $result = $service->deregisterWebhook(null);

        static::assertSame(WebhookService::NO_WEBHOOK_ACTION_REQUIRED, $result);
        static::assertNull($this->systemConfig->get(Settings::WEBHOOK_ID));
        static::assertNull($this->systemConfig->get(Settings::WEBHOOK_EXECUTE_TOKEN));
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function provideWebhooksOfAnotherShop(): iterable
    {
        yield 'another host' => ['https://app.example', 'administration', 'https://original.example/api/_action/paypal/webhook/execute?sw-token=t'];
        yield 'another path on the same host' => ['https://app.example/staging', 'app_url', 'https://app.example/api/_action/paypal/webhook/execute?sw-token=t'];
        yield 'own URL unknown' => ['', 'app_url', 'https://app.example/api/_action/paypal/webhook/execute?sw-token=t'];
    }

    public function testDeregisterWebhookWithoutExistingId(): void
    {
        $result = $this->webhookService->deregisterWebhook(TestDefaults::SALES_CHANNEL);

        static::assertSame(WebhookService::NO_WEBHOOK_ACTION_REQUIRED, $result);
    }

    public function testExecuteWebhookPassesTheEventToTheHandlerOnce(): void
    {
        $context = Context::createDefaultContext();

        $webhook = new Event();
        $webhook->assign(['event_type' => self::WEBHOOK_EVENT_TYPE]);

        $this->webhookHandler->expects($this->once())->method('invoke')->with($webhook, $context);

        $this->webhookService->executeWebhook($webhook, $context);
    }

    public function testDeregisterWebhookWithInvalidIdThrowsException(): void
    {
        $this->systemConfig->set(Settings::WEBHOOK_ID, self::THROW_WEBHOOK_ID_INVALID);
        $this->systemConfig->set(Settings::WEBHOOK_EXECUTE_TOKEN, self::ALREADY_EXISTING_WEBHOOK_EXECUTE_TOKEN);

        $this->webhookResource
            ->expects($this->once())
            ->method('getWebhookUrl')
            ->with(self::THROW_WEBHOOK_ID_INVALID, null)
            ->willThrowException(new WebhookIdInvalidException(self::THROW_WEBHOOK_ID_INVALID));
        $this->webhookResource->expects($this->never())->method('deleteWebhook');

        $result = $this->webhookService->deregisterWebhook(null);

        static::assertSame(WebhookService::NO_WEBHOOK_ACTION_REQUIRED, $result);
        static::assertNull($this->systemConfig->get(Settings::WEBHOOK_ID, TestDefaults::SALES_CHANNEL));
        static::assertNull($this->systemConfig->get(Settings::WEBHOOK_EXECUTE_TOKEN, TestDefaults::SALES_CHANNEL));
    }

    private function assertSingleLog(string $message, string $code, string $webhookId): void
    {
        static::assertCount(1, $this->getPayPalLogRecords());
        $record = $this->assertPayPalLogged($code, Level::Info, [Log::WEBHOOK_ID => $webhookId], $message);

        $encoded = \json_encode($record->context, \JSON_THROW_ON_ERROR);
        static::assertStringNotContainsString(self::WEBHOOK_URL, $encoded);
        static::assertStringNotContainsString(WebhookService::PAYPAL_WEBHOOK_TOKEN_NAME, $encoded);
    }

    /**
     * @return array{WebhookService, WebhookUrlBuilder}
     */
    private function createServiceWithAppUrl(string $appUrl): array
    {
        $routes = new RouteCollection();
        $routes->add('api.action.paypal.webhook.execute', new Route('/api/_action/paypal/webhook/execute'));
        $router = new Router(new ClosureLoader(), static fn () => $routes, [], new RequestContext(host: 'shop.example', scheme: 'http'));
        $requestStack = new RequestStack();
        $requestStack->push(new Request());
        $urlBuilder = new WebhookUrlBuilder($router, $requestStack, $this->systemConfig, $appUrl);

        return [
            new WebhookService(
                $this->webhookResource,
                new WebhookRegistry([$this->webhookHandler]),
                $this->systemConfig,
                new WebhookRegistrationChecker($this->webhookResource, $this->systemConfig, $urlBuilder, new CredentialsUtil($this->systemConfig)),
                $urlBuilder,
                new CredentialsUtil($this->systemConfig),
                $this->createPayPalLogger(),
            ),
            $urlBuilder,
        ];
    }
}
