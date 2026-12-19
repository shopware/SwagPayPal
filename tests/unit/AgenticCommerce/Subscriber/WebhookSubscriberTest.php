<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Unit\AgenticCommerce\Subscriber;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Api\Context\AdminApiSource;
use Shopware\Core\Framework\Api\Context\SystemSource;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\EntityWriteResult;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWrittenContainerEvent;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWrittenEvent;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\IdSearchResult;
use Shopware\Core\Framework\Event\NestedEventCollection;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\SalesChannelDefinition;
use Swag\PayPal\AgenticCommerce\Exception\HoneyWebhookException;
use Swag\PayPal\AgenticCommerce\HoneyWebhookResult;
use Swag\PayPal\AgenticCommerce\HoneyWebhookService;
use Swag\PayPal\AgenticCommerce\Subscriber\WebhookSubscriber;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(WebhookSubscriber::class)]
class WebhookSubscriberTest extends TestCase
{
    public function testTest(): void
    {
        $deleteResult = new EntityWriteResult(
            $deleteId = Uuid::randomHex(),
            [],
            SalesChannelDefinition::ENTITY_NAME,
            EntityWriteResult::OPERATION_DELETE
        );

        $noPayloadResult = new EntityWriteResult(
            Uuid::randomHex(),
            ['other' => 'properties'],
            SalesChannelDefinition::ENTITY_NAME,
            EntityWriteResult::OPERATION_UPDATE
        );

        $activateResult = new EntityWriteResult(
            $activateId = Uuid::randomHex(),
            ['active' => true],
            SalesChannelDefinition::ENTITY_NAME,
            EntityWriteResult::OPERATION_UPDATE
        );

        $deactivateResult = new EntityWriteResult(
            $deactiveId = Uuid::randomHex(),
            ['active' => false],
            SalesChannelDefinition::ENTITY_NAME,
            EntityWriteResult::OPERATION_UPDATE
        );

        $event = new EntityWrittenEvent(
            SalesChannelDefinition::ENTITY_NAME,
            [$deleteResult, $noPayloadResult, $activateResult, $deactivateResult],
            Context::createCLIContext(new AdminApiSource(Uuid::randomHex())),
            []
        );

        $salesChannelRepository = $this->createMock(EntityRepository::class);
        $salesChannelRepository
            ->expects($this->once())
            ->method('searchIds')
            ->willReturnCallback(static function (Criteria $criteria) use ($deleteId, $activateId, $deactiveId) {
                static::assertSame([$deleteId, $activateId, $deactiveId], $criteria->getIds());

                $data = [
                    $activateId => ['primaryKey' => $activateId, 'data' => []],
                    $deactiveId => ['primaryKey' => $deactiveId, 'data' => []],
                ];

                return new IdSearchResult(2, $data, $criteria, Context::createCLIContext());
            });

        $webhookResult = new HoneyWebhookResult(true, 'success message', null);
        $webhook = $this->createMock(HoneyWebhookService::class);
        $webhook
            ->expects($this->once())
            ->method('register')
            ->with($activateId)
            ->willReturn($webhookResult);
        $webhook
            ->expects($this->exactly(2))
            ->method('deregister')
            ->willReturn($webhookResult);

        $notificationRepository = $this->createMock(EntityRepository::class);
        $notificationRepository
            ->expects($this->exactly(3))
            ->method('create');

        $subscriber = new WebhookSubscriber(
            $salesChannelRepository,
            $webhook,
            $notificationRepository,
        );

        $subscriber->handleWebhookLifecycle($event);
    }

    public function testEmptyWriteResult(): void
    {
        $salesChannelRepository = $this->createMock(EntityRepository::class);
        $salesChannelRepository
            ->expects($this->never())
            ->method('searchIds');

        $webhook = $this->createMock(HoneyWebhookService::class);
        $webhook
            ->expects($this->never())
            ->method('register');
        $webhook
            ->expects($this->never())
            ->method('deregister');

        $notificationRepository = $this->createMock(EntityRepository::class);
        $notificationRepository
            ->expects($this->never())
            ->method('create');

        $subscriber = new WebhookSubscriber(
            $salesChannelRepository,
            $webhook,
            $notificationRepository,
        );

        $event = new EntityWrittenEvent(SalesChannelDefinition::ENTITY_NAME, [], Context::createCLIContext(), []);

        $subscriber->handleWebhookLifecycle($event);
    }

    public function testNotRegisteredExceptionIsSkipped(): void
    {
        $id = Uuid::randomHex();
        $webhook = static::createStub(HoneyWebhookService::class);
        $webhook->method('deregister')->willThrowException(HoneyWebhookException::salesChannelNotRegistered());

        $notificationRepository = $this->createMock(EntityRepository::class);
        $notificationRepository
            ->expects($this->never())
            ->method('create');

        $this->createSubscriber($webhook, $notificationRepository, [])
            ->handleWebhookLifecycle($this->createDeactivationEvent($id, true));
    }

    public function testOtherExceptionCreatesErrorNotification(): void
    {
        $id = Uuid::randomHex();
        $userId = Uuid::randomHex();
        $webhook = static::createStub(HoneyWebhookService::class);
        $webhook->method('deregister')->willThrowException(HoneyWebhookException::invalidSalesChannel());

        $notifications = [];
        $notificationRepository = $this->createMock(EntityRepository::class);
        $notificationRepository
            ->expects($this->once())
            ->method('create')
            ->willReturnCallback(static function (array $data) use (&$notifications): EntityWrittenContainerEvent {
                $notifications = $data;

                return new EntityWrittenContainerEvent(Context::createDefaultContext(), new NestedEventCollection(), []);
            });

        $this->createSubscriber($webhook, $notificationRepository, [])
            ->handleWebhookLifecycle($this->createDeactivationEvent($id, true, $userId));

        static::assertCount(1, $notifications);
        static::assertIsArray($notifications[0]);
        static::assertSame('error', $notifications[0]['status']);
        static::assertSame('PayPal agentic commerce: ' . HoneyWebhookException::SALES_CHANNEL_NOT_FOUND, $notifications[0]['message']);
        static::assertSame($userId, $notifications[0]['createdByUserId']);
    }

    public function testFailedResultCreatesErrorNotification(): void
    {
        $id = Uuid::randomHex();
        $userId = Uuid::randomHex();
        $webhook = static::createStub(HoneyWebhookService::class);
        $webhook->method('deregister')->willReturn(new HoneyWebhookResult(false, 'failure message', 'ERROR'));

        $notifications = [];
        $notificationRepository = $this->createMock(EntityRepository::class);
        $notificationRepository
            ->expects($this->once())
            ->method('create')
            ->willReturnCallback(static function (array $data) use (&$notifications): EntityWrittenContainerEvent {
                $notifications = $data;

                return new EntityWrittenContainerEvent(Context::createDefaultContext(), new NestedEventCollection(), []);
            });

        $this->createSubscriber($webhook, $notificationRepository, [])
            ->handleWebhookLifecycle($this->createDeactivationEvent($id, true, $userId));

        static::assertIsArray($notifications[0]);
        static::assertSame('error', $notifications[0]['status']);
        static::assertSame('PayPal agentic commerce: failure message', $notifications[0]['message']);
    }

    public function testNoNotificationWithoutAdminUser(): void
    {
        $webhook = static::createStub(HoneyWebhookService::class);
        $webhook->method('deregister')->willReturn(new HoneyWebhookResult(true, 'success message', null));

        $notificationRepository = $this->createMock(EntityRepository::class);
        $notificationRepository
            ->expects($this->never())
            ->method('create');

        $this->createSubscriber($webhook, $notificationRepository, [])
            ->handleWebhookLifecycle($this->createDeactivationEvent(Uuid::randomHex(), false));
    }

    public function testActiveNonAgenticSalesChannelIsDeregistered(): void
    {
        $id = Uuid::randomHex();
        $webhook = $this->createMock(HoneyWebhookService::class);
        $webhook
            ->expects($this->never())
            ->method('register');
        $webhook
            ->expects($this->once())
            ->method('deregister')
            ->with($id)
            ->willReturn(new HoneyWebhookResult(true, 'success message', null));

        $event = new EntityWrittenEvent(
            SalesChannelDefinition::ENTITY_NAME,
            [new EntityWriteResult($id, ['active' => true], SalesChannelDefinition::ENTITY_NAME, EntityWriteResult::OPERATION_UPDATE)],
            Context::createCLIContext(),
            []
        );

        $this->createSubscriber($webhook, static::createStub(EntityRepository::class), [])
            ->handleWebhookLifecycle($event);
    }

    public function testGetSubscribedEvents(): void
    {
        static::assertSame(['sales_channel.written' => 'handleWebhookLifecycle'], WebhookSubscriber::getSubscribedEvents());
    }

    /**
     * @param list<string> $agenticSalesChannelIds
     */
    private function createSubscriber(HoneyWebhookService $webhook, EntityRepository $notificationRepository, array $agenticSalesChannelIds): WebhookSubscriber
    {
        $salesChannelRepository = static::createStub(EntityRepository::class);
        $salesChannelRepository
            ->method('searchIds')
            ->willReturnCallback(static function (Criteria $criteria, Context $context) use ($agenticSalesChannelIds): IdSearchResult {
                $data = [];
                foreach ($agenticSalesChannelIds as $id) {
                    $data[$id] = ['primaryKey' => $id, 'data' => []];
                }

                return new IdSearchResult(\count($data), $data, $criteria, $context);
            });

        return new WebhookSubscriber($salesChannelRepository, $webhook, $notificationRepository);
    }

    private function createDeactivationEvent(string $id, bool $withUser, ?string $userId = null): EntityWrittenEvent
    {
        $source = $withUser ? new AdminApiSource($userId ?? Uuid::randomHex()) : new SystemSource();

        return new EntityWrittenEvent(
            SalesChannelDefinition::ENTITY_NAME,
            [new EntityWriteResult($id, ['active' => false], SalesChannelDefinition::ENTITY_NAME, EntityWriteResult::OPERATION_UPDATE)],
            Context::createCLIContext($source),
            []
        );
    }
}
