<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Integration\Pos\Webhook;

use Monolog\Handler\TestHandler;
use Monolog\Level;
use Monolog\Logger;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\SalesChannelCollection;
use Shopware\Core\System\SalesChannel\SalesChannelDefinition;
use Shopware\Core\System\SalesChannel\SalesChannelEntity;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;
use Shopware\Core\Test\TestDefaults;
use Swag\PayPal\Pos\Api\Service\Converter\UuidConverter;
use Swag\PayPal\Pos\Api\Webhook\Subscription\CreateSubscription;
use Swag\PayPal\Pos\Api\Webhook\Subscription\UpdateSubscription;
use Swag\PayPal\Pos\Resource\SubscriptionResource;
use Swag\PayPal\Pos\Util\PosSalesChannelTrait;
use Swag\PayPal\Pos\Webhook\Exception\WebhookIdInvalidException;
use Swag\PayPal\Pos\Webhook\Exception\WebhookNotRegisteredException;
use Swag\PayPal\Pos\Webhook\WebhookController;
use Swag\PayPal\Pos\Webhook\WebhookRegistry;
use Swag\PayPal\Pos\Webhook\WebhookService;
use Swag\PayPal\SwagPayPal;
use Swag\PayPal\Test\Integration\Pos\Mock\Client\_fixtures\WebhookRegisterFixture;
use Swag\PayPal\Test\Integration\Pos\Mock\Client\PosClientFactoryMock;
use Swag\PayPal\Test\Integration\Pos\Webhook\_fixtures\InventoryChangeFixture;
use Swag\PayPal\Test\Integration\Pos\Webhook\_fixtures\TestMessageFixture;
use Swag\PayPal\Test\Unit\Pos\Helper\PosSalesChannelFactory;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException;
use Symfony\Component\Routing\RouterInterface;

/**
 * @internal
 */
#[Package('checkout')]
class WebhookControllerTest extends TestCase
{
    use KernelTestBehaviour;
    use PosSalesChannelTrait;

    private const INVALID_EVENT_NAME = 'ThisIsNotAnEvent';

    private Context $context;

    private SalesChannelEntity $salesChannel;

    /**
     * @var StaticEntityRepository<SalesChannelCollection>
     */
    private StaticEntityRepository $salesChannelRepository;

    private WebhookController $webhookController;

    private TestHandler $logger;

    private PosClientFactoryMock $posClientFactory;

    protected function setUp(): void
    {
        $this->context = Context::createDefaultContext();

        $this->salesChannel = PosSalesChannelFactory::create();

        $webhookRegistry = new WebhookRegistry(new \ArrayObject([]));
        $this->salesChannelRepository = new StaticEntityRepository([], new SalesChannelDefinition());

        $router = self::getContainer()->get('router');
        static::assertInstanceOf(RouterInterface::class, $router);

        $this->posClientFactory = new PosClientFactoryMock();

        $webhookService = new WebhookService(
            new SubscriptionResource($this->posClientFactory),
            $webhookRegistry,
            $this->salesChannelRepository,
            self::getContainer()->get(SystemConfigService::class),
            new UuidConverter(),
            $router
        );

        $this->logger = new TestHandler();

        $this->webhookController = new WebhookController(
            new Logger('testlogger', [$this->logger]),
            $webhookService,
            $this->salesChannelRepository
        );
    }

    public function testExecuteInvalidSignature(): void
    {
        $this->queueSalesChannel();
        $request = new Request([], InventoryChangeFixture::getWebhookFixture());
        $request->headers->add(['x-izettle-signature' => Uuid::randomHex()]);

        $this->expectException(UnauthorizedHttpException::class);
        $this->webhookController->executeWebhook(TestDefaults::SALES_CHANNEL, $request, $this->context);
    }

    public function testExecuteNoSignature(): void
    {
        $this->queueSalesChannel();
        $request = new Request([], InventoryChangeFixture::getWebhookFixture());

        $this->expectException(UnauthorizedHttpException::class);
        $this->webhookController->executeWebhook(TestDefaults::SALES_CHANNEL, $request, $this->context);
    }

    public function testExecuteUnknownEventName(): void
    {
        $this->queueSalesChannel();
        $request = new Request([], InventoryChangeFixture::getWebhookFixture(self::INVALID_EVENT_NAME));
        $request->headers->add(['x-izettle-signature' => InventoryChangeFixture::getSignature()]);

        $response = $this->webhookController->executeWebhook(TestDefaults::SALES_CHANNEL, $request, $this->context);
        static::assertSame(Response::HTTP_NO_CONTENT, $response->getStatusCode());

        static::assertTrue(
            $this->logger->hasRecordThatContains('Ignored PayPal POS webhook event {webhookEventType}: the plugin doesn\'t handle this event type', Level::Debug),
            'Expected "Ignored Zettle webhook event" log entry not found',
        );
        static::assertTrue(
            $this->logger->hasRecordThatContains('Received a PayPal POS webhook event', Level::Debug),
            'Expected "Received a PayPal POS webhook event" log entry not found',
        );
    }

    public function testExecuteTestMessage(): void
    {
        $this->queueSalesChannel();
        $request = new Request([], TestMessageFixture::getWebhookFixture());

        $response = $this->webhookController->executeWebhook(TestDefaults::SALES_CHANNEL, $request, $this->context);
        static::assertSame(Response::HTTP_NO_CONTENT, $response->getStatusCode());
    }

    public function testExecuteInvalidSalesChannel(): void
    {
        $this->salesChannelRepository->addSearch(new SalesChannelCollection());
        $request = new Request([], InventoryChangeFixture::getWebhookFixture());
        $request->headers->add(['x-izettle-signature' => InventoryChangeFixture::getSignature()]);

        $this->expectException(WebhookIdInvalidException::class);
        $this->webhookController->executeWebhook(Uuid::randomHex(), $request, $this->context);
    }

    public function testExecuteUnregisteredSalesChannel(): void
    {
        $this->getPosSalesChannel($this->salesChannel)->setWebhookSigningKey(null);
        $this->queueSalesChannel();

        $request = new Request([], InventoryChangeFixture::getWebhookFixture());
        $request->headers->add(['x-izettle-signature' => InventoryChangeFixture::getSignature()]);

        $this->expectException(WebhookNotRegisteredException::class);
        $this->webhookController->executeWebhook(TestDefaults::SALES_CHANNEL, $request, $this->context);
    }

    public function testRegisterCreatesTheSubscriptionAndStoresTheSigningKey(): void
    {
        $this->getPosSalesChannel($this->salesChannel)->setWebhookSigningKey(null);
        $this->queueSalesChannel();
        $this->posClientFactory->addResponse(WebhookRegisterFixture::get());

        $this->webhookController->registerWebhook(TestDefaults::SALES_CHANNEL, $this->context);

        $subscriptions = $this->posClientFactory->getJsonBodies('POST');
        static::assertCount(1, $subscriptions);
        $subscription = (new CreateSubscription())->assign($subscriptions[0]);
        static::assertSame((new UuidConverter())->convertUuidToV1(TestDefaults::SALES_CHANNEL), $subscription->getUuid());
        static::assertSame(['InventoryBalanceChanged'], $subscription->getEventNames());
        static::assertStringContainsString(TestDefaults::SALES_CHANNEL, $subscription->getDestination());
        static::assertSame(WebhookRegisterFixture::WEBHOOK_SIGNING_KEY, $this->salesChannelRepository->updates[0][0][SwagPayPal::SALES_CHANNEL_POS_EXTENSION]['webhookSigningKey']);
    }

    public function testRegisterUpdatesTheExistingSubscription(): void
    {
        $this->queueSalesChannel();
        $this->queueSalesChannel();
        $this->posClientFactory->addResponse([]);

        $this->webhookController->registerWebhook(TestDefaults::SALES_CHANNEL, $this->context);

        $requests = $this->posClientFactory->getRequests('PUT');
        static::assertCount(1, $requests);
        static::assertStringContainsString((new UuidConverter())->convertUuidToV1(TestDefaults::SALES_CHANNEL), (string) $requests[0]->getUri());
        $subscription = (new UpdateSubscription())->assign($this->posClientFactory->getJsonBodies('PUT')[0]);
        static::assertSame(['InventoryBalanceChanged'], $subscription->getEventNames());
        static::assertStringContainsString(TestDefaults::SALES_CHANNEL, $subscription->getDestination());
    }

    public function testUnregisterDeletesTheSubscriptionAndClearsTheSigningKey(): void
    {
        $this->queueSalesChannel();
        $this->posClientFactory->addResponse([]);

        $this->webhookController->unregisterWebhook(TestDefaults::SALES_CHANNEL, $this->context);

        $requests = $this->posClientFactory->getRequests('DELETE');
        static::assertCount(1, $requests);
        static::assertStringContainsString((new UuidConverter())->convertUuidToV1(TestDefaults::SALES_CHANNEL), (string) $requests[0]->getUri());
        static::assertNull($this->salesChannelRepository->updates[0][0][SwagPayPal::SALES_CHANNEL_POS_EXTENSION]['webhookSigningKey']);
    }

    private function queueSalesChannel(): void
    {
        $this->salesChannelRepository->addSearch(new SalesChannelCollection([$this->salesChannel]));
    }
}
