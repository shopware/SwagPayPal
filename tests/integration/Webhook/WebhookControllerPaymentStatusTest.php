<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Integration\Webhook;

use Monolog\Level;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionStateHandler;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionStates;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\DatabaseTransactionBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\StateMachine\StateMachineRegistry;
use Shopware\Core\System\SystemConfig\SystemConfigCollection;
use Shopware\Core\System\SystemConfig\SystemConfigDefinition;
use Shopware\Core\System\SystemConfig\SystemConfigEntity;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;
use Shopware\PayPalSDK\Struct\V1\Webhook\Event;
use Swag\PayPal\Checkout\Payment\Service\TransactionDataService;
use Swag\PayPal\Checkout\PUI\Service\PUIInstructionsFetchService;
use Swag\PayPal\Checkout\TestMode\TestModeScope;
use Swag\PayPal\Diagnostics\Webhook\Recording\WebhookStorage;
use Swag\PayPal\RestApi\V2\Resource\OrderResource;
use Swag\PayPal\Setting\Settings;
use Swag\PayPal\Test\Integration\Helper\OrderTransactionTrait;
use Swag\PayPal\Test\Integration\Webhook\_fixtures\WebhookDataFixture;
use Swag\PayPal\Test\Unit\Mock\KeyValueStorageMock;
use Swag\PayPal\Test\Unit\Mock\Setting\Service\SystemConfigServiceMock;
use Swag\PayPal\Test\Unit\Util\Log\PayPalLogTrait;
use Swag\PayPal\Test\Unit\Webhook\WebhookServiceTest;
use Swag\PayPal\Util\Lifecycle\Method\PaymentMethodDataRegistry;
use Swag\PayPal\Util\Log\Log;
use Swag\PayPal\Util\Log\LogCode;
use Swag\PayPal\Util\Log\PaymentStatusChangeSubscriber;
use Swag\PayPal\Util\PaymentStatusUtilV2;
use Swag\PayPal\Webhook\Handler\CaptureCompleted;
use Swag\PayPal\Webhook\Registration\WebhookSystemConfigHelper;
use Swag\PayPal\Webhook\Registration\WebhookUrlBuilder;
use Swag\PayPal\Webhook\Validation\WebhookSignatureValidator;
use Swag\PayPal\Webhook\WebhookController;
use Swag\PayPal\Webhook\WebhookService;
use Swag\PayPal\Webhook\WebhookServiceInterface;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\RouterInterface;

/**
 * @internal
 */
#[Package('checkout')]
class WebhookControllerPaymentStatusTest extends TestCase
{
    use DatabaseTransactionBehaviour;

    use KernelTestBehaviour;
    use OrderTransactionTrait;
    use PayPalLogTrait;

    private WebhookController $controller;

    private PaymentStatusChangeSubscriber $subscriber;

    protected function setUp(): void
    {
        $container = $this->getContainer();
        /** @var EntityRepository $orderTransactionRepository */
        $orderTransactionRepository = $container->get('order_transaction.repository');

        $handler = new CaptureCompleted(
            $orderTransactionRepository,
            new OrderTransactionStateHandler($container->get(StateMachineRegistry::class)),
            $container->get(PaymentStatusUtilV2::class),
            $container->get(PaymentMethodDataRegistry::class),
            $container->get(PUIInstructionsFetchService::class),
            static::createStub(TransactionDataService::class),
            static::createStub(OrderResource::class),
            new TestModeScope(),
        );

        $webhookService = static::createStub(WebhookServiceInterface::class);
        $webhookService->method('executeWebhook')->willReturnCallback(
            static fn (Event $webhook, Context $context) => $handler->invoke($webhook, $context)
        );

        $executeToken = new SystemConfigEntity();
        $executeToken->setId(Uuid::randomHex());
        $executeToken->setConfigurationKey(Settings::WEBHOOK_EXECUTE_TOKEN);
        $executeToken->setConfigurationValue(WebhookServiceTest::ALREADY_EXISTING_WEBHOOK_EXECUTE_TOKEN);
        $systemConfigRepo = new StaticEntityRepository([new SystemConfigCollection([$executeToken])], new SystemConfigDefinition());

        $logger = $this->createPayPalLogger();
        $this->subscriber = new PaymentStatusChangeSubscriber($logger, $orderTransactionRepository, $container->get(PaymentMethodDataRegistry::class));
        $this->getContainer()->get('event_dispatcher')->addSubscriber($this->subscriber);
        $systemConfig = SystemConfigServiceMock::createWithoutCredentials();
        $urlBuilder = new WebhookUrlBuilder(static::createStub(RouterInterface::class), new RequestStack(), $systemConfig, '');
        // the signature validation is covered by WebhookControllerTest
        $this->controller = new WebhookController(
            $logger,
            $webhookService,
            $systemConfigRepo,
            $systemConfig,
            static::createStub(WebhookSignatureValidator::class),
            new WebhookStorage(new KeyValueStorageMock(), new MockClock(), new NullLogger()),
            $urlBuilder,
            static::createStub(WebhookSystemConfigHelper::class),
        );
    }

    protected function tearDown(): void
    {
        $this->getContainer()->get('event_dispatcher')->removeSubscriber($this->subscriber);
    }

    public function testLogsPaymentStatusChange(): void
    {
        $context = Context::createDefaultContext();
        $transactionId = $this->getTransactionId($context, $this->getContainer());

        $response = $this->controller->executeWebhook($this->createRequest($transactionId), $context);

        static::assertSame(Response::HTTP_OK, $response->getStatusCode());
        $this->assertOrderTransactionState(OrderTransactionStates::STATE_PAID, $transactionId, $context);

        $record = $this->assertPayPalLogged(LogCode::PAYMENT_STATUS_CHANGED, Level::Info, [
            Log::ORDER_TRANSACTION_ID => $transactionId,
            Log::FROM_STATE => OrderTransactionStates::STATE_OPEN,
            Log::TO_STATE => OrderTransactionStates::STATE_PAID,
        ]);
        static::assertArrayHasKey(Log::ORDER_NUMBER, $record->context);
        static::assertCount(1, $this->getPayPalLogRecords(LogCode::WEBHOOK_EVENT_PROCESSED));
    }

    public function testLogsNoPaymentStatusChangeWhenNothingChanged(): void
    {
        $context = Context::createDefaultContext();
        $transactionId = $this->getTransactionId($context, $this->getContainer(), OrderTransactionStates::STATE_PAID);

        $response = $this->controller->executeWebhook($this->createRequest($transactionId), $context);

        static::assertSame(Response::HTTP_OK, $response->getStatusCode());
        $this->assertPayPalNotLogged(LogCode::PAYMENT_STATUS_CHANGED);
        static::assertCount(1, $this->getPayPalLogRecords(LogCode::WEBHOOK_EVENT_PROCESSED));
    }

    public function testKeepsPaymentStatusWhenEventBelongsToAnotherTransaction(): void
    {
        $context = Context::createDefaultContext();
        $transactionId = $this->getTransactionId($context, $this->getContainer());

        $response = $this->controller->executeWebhook($this->createRequest(Uuid::randomHex()), $context);

        static::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        $this->assertOrderTransactionState(OrderTransactionStates::STATE_OPEN, $transactionId, $context);
        $this->assertPayPalLogged(LogCode::WEBHOOK_TRANSACTION_UNKNOWN, Level::Warning);
        $this->assertPayPalNotLogged(LogCode::PAYMENT_STATUS_CHANGED);
    }

    private function createRequest(string $transactionId): Request
    {
        return new Request(
            [WebhookService::PAYPAL_WEBHOOK_TOKEN_NAME => WebhookServiceTest::ALREADY_EXISTING_WEBHOOK_EXECUTE_TOKEN],
            [
                'id' => WebhookDataFixture::get()['id'],
                'event_type' => 'PAYMENT.CAPTURE.COMPLETED',
                'resource_type' => Event::RESOURCE_TYPE_CAPTURE,
                'resource_version' => '2.0',
                'resource' => [
                    'custom_id' => \json_encode(['orderTransactionId' => $transactionId], \JSON_THROW_ON_ERROR),
                    'final_capture' => true,
                ],
            ],
        );
    }
}
