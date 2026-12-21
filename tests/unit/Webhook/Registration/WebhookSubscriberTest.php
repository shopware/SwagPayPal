<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Unit\Webhook\Registration;

use Monolog\Level;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityWriteResult;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityDeletedEvent;
use Shopware\Core\Framework\DataAbstractionLayer\Write\EntityExistence;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\System\SalesChannel\SalesChannelDefinition;
use Shopware\Core\System\SalesChannel\SalesChannelEvents;
use Shopware\Core\System\SystemConfig\Event\BeforeSystemConfigMultipleChangedEvent;
use Shopware\Core\System\SystemConfig\Event\SystemConfigMultipleChangedEvent;
use Shopware\Core\System\SystemConfig\SystemConfigCollection;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;
use Shopware\Core\Test\TestDefaults;
use Swag\PayPal\Checkout\TestMode\TestModeScope;
use Swag\PayPal\Setting\Service\SettingsValidationService;
use Swag\PayPal\Setting\Settings;
use Swag\PayPal\Test\Unit\Mock\Setting\Service\SystemConfigServiceMock;
use Swag\PayPal\Test\Unit\Util\Log\PayPalLogTrait;
use Swag\PayPal\Util\Log\Log;
use Swag\PayPal\Util\Log\LogCode;
use Swag\PayPal\Webhook\Registration\WebhookSubscriber;
use Swag\PayPal\Webhook\Registration\WebhookSystemConfigHelper;
use Swag\PayPal\Webhook\WebhookServiceInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(WebhookSubscriber::class)]
class WebhookSubscriberTest extends TestCase
{
    use PayPalLogTrait;

    private const WEBHOOK_ID = 'someWebhookId';

    private SystemConfigService $systemConfigService;

    private WebhookSystemConfigHelper&MockObject $webhookSystemConfigHelper;

    private RequestStack $requestStack;

    protected function setUp(): void
    {
        $this->systemConfigService = SystemConfigServiceMock::createWithCredentials();
        $this->webhookSystemConfigHelper = $this->createMock(WebhookSystemConfigHelper::class);
        $this->requestStack = new RequestStack();
    }

    public function testRemoveWebhookAlsoRemovesTheSandboxWebhook(): void
    {
        $this->systemConfigService->set(Settings::WEBHOOK_ID, self::WEBHOOK_ID, TestDefaults::SALES_CHANNEL);

        $this->webhookSystemConfigHelper
            ->expects($this->once())
            ->method('deregisterSandboxWebhook')
            ->with(TestDefaults::SALES_CHANNEL);

        $this->createWebhookSubscriber()->removeSalesChannelWebhookConfiguration($this->createEvent());
    }

    public function testRemoveWebhookWithInheritedConfiguration(): void
    {
        $this->systemConfigService->set(Settings::WEBHOOK_ID, self::WEBHOOK_ID);

        $webhookService = $this->createMock(WebhookServiceInterface::class);
        $webhookService->expects($this->never())->method('deregisterWebhook');

        $this->createWebhookSubscriber($webhookService)->removeSalesChannelWebhookConfiguration($this->createEvent());
    }

    public function testRemoveWebhookWithOwnConfiguration(): void
    {
        $this->systemConfigService->set(Settings::WEBHOOK_ID, self::WEBHOOK_ID, TestDefaults::SALES_CHANNEL);

        $webhookService = $this->createMock(WebhookServiceInterface::class);
        $webhookService->expects($this->once())->method('deregisterWebhook')->with(TestDefaults::SALES_CHANNEL);

        $this->createWebhookSubscriber($webhookService)->removeSalesChannelWebhookConfiguration($this->createEvent());
    }

    public function testRemoveWebhookWithNoConfiguration(): void
    {
        $webhookService = $this->createMock(WebhookServiceInterface::class);
        $webhookService->expects($this->never())->method('deregisterWebhook');

        $this->createWebhookSubscriber($webhookService)->removeSalesChannelWebhookConfiguration($this->createEvent());
    }

    public function testRemoveWebhookLogsFailure(): void
    {
        $this->systemConfigService->set(Settings::WEBHOOK_ID, null);
        $this->systemConfigService->set(Settings::WEBHOOK_ID, self::WEBHOOK_ID, TestDefaults::SALES_CHANNEL);

        $exception = new \RuntimeException('PayPal is down');
        $webhookService = static::createStub(WebhookServiceInterface::class);
        $webhookService->method('deregisterWebhook')->willThrowException($exception);

        $subscriber = new WebhookSubscriber(
            $this->createPayPalLogger(),
            $this->systemConfigService,
            $webhookService,
            $this->webhookSystemConfigHelper,
            $this->requestStack,
        );

        $subscriber->removeSalesChannelWebhookConfiguration($this->createEvent());

        $record = $this->assertPayPalLogged(
            LogCode::WEBHOOK_DEREGISTRATION_FAILED,
            Level::Warning,
            [
                Log::WEBHOOK_ID => self::WEBHOOK_ID,
                Log::SALES_CHANNEL_ID => TestDefaults::SALES_CHANNEL,
            ],
            'Could not remove the PayPal webhook, it stays registered at PayPal',
        );
        static::assertSame($exception::class, $record->context[Log::EXCEPTION]['class'] ?? null);
        static::assertSame($exception->getMessage(), $record->context[Log::EXCEPTION]['message'] ?? null);
    }

    public function testCheckWebhookBefore(): void
    {
        $event = new BeforeSystemConfigMultipleChangedEvent(['some-key' => 'some-value'], null);

        $this->webhookSystemConfigHelper
            ->expects($this->once())
            ->method('checkWebhookBefore')
            ->with(['' => ['some-key' => 'some-value']]);

        $this->webhookSystemConfigHelper
            ->expects($this->once())
            ->method('needsCheck')
            ->with(['some-key' => 'some-value'])
            ->willReturn(true);

        $this->createWebhookSubscriber()
            ->checkWebhookBefore($event);
    }

    public function testCheckWebhookBeforeWithSalesChannelId(): void
    {
        $event = new BeforeSystemConfigMultipleChangedEvent(['some-key' => 'some-value'], 'some-sales-channel-id');

        $this->webhookSystemConfigHelper
            ->expects($this->once())
            ->method('checkWebhookBefore')
            ->with(['some-sales-channel-id' => ['some-key' => 'some-value']]);

        $this->webhookSystemConfigHelper
            ->expects($this->once())
            ->method('needsCheck')
            ->with(['some-key' => 'some-value'])
            ->willReturn(true);

        $this->createWebhookSubscriber()
            ->checkWebhookBefore($event);
    }

    public function testCheckWebhookBeforeWithSaveRoute(): void
    {
        $request = new Request(attributes: ['_route' => 'api.action.paypal.settings.save']);
        $this->requestStack->push($request);

        $event = new BeforeSystemConfigMultipleChangedEvent(['some-key' => 'some-value'], 'some-sales-channel-id');

        $this->webhookSystemConfigHelper
            ->expects($this->never())
            ->method('checkWebhookBefore');

        $this->webhookSystemConfigHelper
            ->expects($this->never())
            ->method('needsCheck');

        $this->createWebhookSubscriber()
            ->checkWebhookBefore($event);
    }

    public function testCheckWebhookBeforeWithNoCheckNeeded(): void
    {
        $event = new BeforeSystemConfigMultipleChangedEvent(['some-key' => 'some-value'], 'some-sales-channel-id');

        $this->webhookSystemConfigHelper
            ->expects($this->never())
            ->method('checkWebhookBefore');

        $this->webhookSystemConfigHelper
            ->expects($this->once())
            ->method('needsCheck')
            ->with(['some-key' => 'some-value'])
            ->willReturn(false);

        $this->createWebhookSubscriber()
            ->checkWebhookBefore($event);
    }

    public function testCheckWebhookAfter(): void
    {
        $event = new SystemConfigMultipleChangedEvent(['some-key' => 'some-value'], null);

        $this->webhookSystemConfigHelper
            ->expects($this->once())
            ->method('checkWebhookAfter')
            ->with(['']);

        $this->webhookSystemConfigHelper
            ->expects($this->once())
            ->method('needsCheck')
            ->with(['some-key' => 'some-value'])
            ->willReturn(true);

        $this->createWebhookSubscriber()
            ->checkWebhookAfter($event);
    }

    public function testCheckWebhookAfterWithSalesChannelId(): void
    {
        $event = new SystemConfigMultipleChangedEvent(['some-key' => 'some-value'], 'some-sales-channel-id');

        $this->webhookSystemConfigHelper
            ->expects($this->once())
            ->method('checkWebhookAfter')
            ->with(['some-sales-channel-id']);

        $this->webhookSystemConfigHelper
            ->expects($this->once())
            ->method('needsCheck')
            ->with(['some-key' => 'some-value'])
            ->willReturn(true);

        $this->createWebhookSubscriber()
            ->checkWebhookAfter($event);
    }

    public function testCheckWebhookAfterWithSaveRoute(): void
    {
        $request = new Request(attributes: ['_route' => 'api.action.paypal.settings.save']);
        $this->requestStack->push($request);

        $event = new SystemConfigMultipleChangedEvent(['some-key' => 'some-value'], 'some-sales-channel-id');

        $this->webhookSystemConfigHelper
            ->expects($this->never())
            ->method('checkWebhookAfter');

        $this->webhookSystemConfigHelper
            ->expects($this->never())
            ->method('needsCheck');

        $this->createWebhookSubscriber()
            ->checkWebhookAfter($event);
    }

    public function testCheckWebhookAfterWithNoCheckNeeded(): void
    {
        $event = new SystemConfigMultipleChangedEvent(['some-key' => 'some-value'], 'some-sales-channel-id');

        $this->webhookSystemConfigHelper
            ->expects($this->never())
            ->method('checkWebhookAfter');

        $this->webhookSystemConfigHelper
            ->expects($this->once())
            ->method('needsCheck')
            ->with(['some-key' => 'some-value'])
            ->willReturn(false);

        $this->createWebhookSubscriber()
            ->checkWebhookAfter($event);
    }

    public function testWritingTheUrlSourceDoesNotTouchTheWebhook(): void
    {
        $this->systemConfigService->set(Settings::WEBHOOK_ID, self::WEBHOOK_ID);

        $webhookService = $this->createMock(WebhookServiceInterface::class);
        $webhookService->expects($this->never())->method('deregisterWebhook');
        $webhookService->expects($this->never())->method('registerWebhook');

        /** @var StaticEntityRepository<SystemConfigCollection> $systemConfigRepository */
        $systemConfigRepository = new StaticEntityRepository([new SystemConfigCollection()]);
        $subscriber = new WebhookSubscriber(
            new NullLogger(),
            $this->systemConfigService,
            $webhookService,
            new WebhookSystemConfigHelper(
                new NullLogger(),
                $webhookService,
                $this->systemConfigService,
                new SettingsValidationService($this->systemConfigService, new NullLogger(), new TestModeScope()),
                $systemConfigRepository,
                static::createStub(WebhookServiceInterface::class),
                new TestModeScope(),
            ),
            $this->requestStack,
        );

        $config = [Settings::WEBHOOK_URL_SOURCE => 'administration'];
        $subscriber->checkWebhookBefore(new BeforeSystemConfigMultipleChangedEvent($config, null));
        $subscriber->checkWebhookAfter(new SystemConfigMultipleChangedEvent($config, null));
    }

    public function testSubscribedEvents(): void
    {
        static::assertSame([
            SalesChannelEvents::SALES_CHANNEL_DELETED => 'removeSalesChannelWebhookConfiguration',
            BeforeSystemConfigMultipleChangedEvent::class => 'checkWebhookBefore',
            SystemConfigMultipleChangedEvent::class => 'checkWebhookAfter',
        ], WebhookSubscriber::getSubscribedEvents());
    }

    private function createWebhookSubscriber(?WebhookServiceInterface $webhookService = null): WebhookSubscriber
    {
        return new WebhookSubscriber(
            new NullLogger(),
            $this->systemConfigService,
            $webhookService ?? static::createStub(WebhookServiceInterface::class),
            $this->webhookSystemConfigHelper,
            $this->requestStack,
        );
    }

    private function createEvent(): EntityDeletedEvent
    {
        $writeResult = new EntityWriteResult(
            TestDefaults::SALES_CHANNEL,
            ['id' => TestDefaults::SALES_CHANNEL],
            SalesChannelDefinition::ENTITY_NAME,
            EntityWriteResult::OPERATION_DELETE,
            new EntityExistence(
                SalesChannelDefinition::ENTITY_NAME,
                ['id' => TestDefaults::SALES_CHANNEL],
                true,
                false,
                false,
                ['exists' => '1']
            )
        );

        return new EntityDeletedEvent(
            SalesChannelDefinition::ENTITY_NAME,
            [$writeResult],
            Context::createDefaultContext()
        );
    }
}
