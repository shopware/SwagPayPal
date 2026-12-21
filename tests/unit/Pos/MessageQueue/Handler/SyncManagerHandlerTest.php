<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Unit\Pos\MessageQueue\Handler;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\SalesChannelEntity;
use Shopware\Core\Test\Stub\MessageBus\CollectingMessageBus;
use Swag\PayPal\Pos\DataAbstractionLayer\Entity\PosSalesChannelRunDefinition;
use Swag\PayPal\Pos\Exception\UnknownSyncStepException;
use Swag\PayPal\Pos\MessageQueue\Handler\SyncManagerHandler;
use Swag\PayPal\Pos\MessageQueue\Manager\ImageSyncManager;
use Swag\PayPal\Pos\MessageQueue\Manager\InventorySyncManager;
use Swag\PayPal\Pos\MessageQueue\Manager\ProductSyncManager;
use Swag\PayPal\Pos\MessageQueue\Message\Sync\ProductSingleSyncMessage;
use Swag\PayPal\Pos\MessageQueue\Message\SyncManagerMessage;
use Swag\PayPal\Pos\MessageQueue\MessageDispatcher;
use Swag\PayPal\Pos\MessageQueue\MessageHydrator;
use Swag\PayPal\Pos\Run\RunService;
use Swag\PayPal\Util\Log\Log;
use Symfony\Component\Clock\MockClock;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(SyncManagerHandler::class)]
class SyncManagerHandlerTest extends TestCase
{
    private string $runId;

    private CollectingMessageBus $messageBus;

    private MessageHydrator&MockObject $messageHydrator;

    private RunService&MockObject $runService;

    private LoggerInterface&MockObject $logger;

    private ImageSyncManager&MockObject $imageSyncManager;

    private InventorySyncManager&MockObject $inventorySyncManager;

    private ProductSyncManager&MockObject $productSyncManager;

    protected function setUp(): void
    {
        $this->runId = Uuid::randomHex();
        $this->messageBus = new CollectingMessageBus();
        $this->messageHydrator = $this->createMock(MessageHydrator::class);
        $this->runService = $this->createMock(RunService::class);
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->imageSyncManager = $this->createMock(ImageSyncManager::class);
        $this->inventorySyncManager = $this->createMock(InventorySyncManager::class);
        $this->productSyncManager = $this->createMock(ProductSyncManager::class);
    }

    public function testInactiveRunIsIgnored(): void
    {
        $this->runService->method('isRunActive')->willReturn(false);
        $this->messageHydrator->expects($this->never())->method('hydrateMessage');
        $this->runService->expects($this->never())->method('writeLog');
        $this->runService->expects($this->never())->method('finishRun');

        $this->invoke($this->createMessage(['product'], 0));

        static::assertSame([], $this->messageBus->getMessages());
    }

    public function testWaitsWhileMessagesAreStillQueued(): void
    {
        $this->runService->method('isRunActive')->willReturn(true);
        $this->runService->method('getActualMessageCount')->willReturn(3);
        $this->productSyncManager->expects($this->never())->method('createMessages');
        $this->runService->expects($this->never())->method('increaseStep');
        $this->runService->expects($this->never())->method('finishRun');
        $this->runService->expects($this->once())->method('writeLog')->with($this->runId);

        $this->invoke($this->createMessage(['product'], 0));

        static::assertSame([], $this->messageBus->getMessages());
    }

    public function testFinishesRunAfterLastStep(): void
    {
        $message = $this->createMessage(['product'], 1);
        $this->runService->method('isRunActive')->willReturn(true);
        $this->runService->method('getActualMessageCount')->willReturn(0);
        $this->productSyncManager->expects($this->never())->method('createMessages');
        $this->logger->expects($this->never())->method('error');
        $this->runService->expects($this->once())->method('finishRun')->with($this->runId, $message->getContext());
        $this->runService->expects($this->once())->method('writeLog')->with($this->runId);

        $this->invoke($message);

        static::assertSame([], $this->messageBus->getMessages());
    }

    public function testStepWithoutMessagesAdvancesToNextStep(): void
    {
        $message = $this->createMessage(['product', 'image'], 0);
        $this->runService->method('isRunActive')->willReturn(true);
        $this->runService->method('getActualMessageCount')->willReturn(0);
        $this->productSyncManager->method('createMessages')->willReturn([]);
        $this->runService->expects($this->once())->method('increaseStep')->with($this->runId, 0, $message->getContext());
        $this->runService->expects($this->never())->method('finishRun');

        $this->invoke($message);

        static::assertSame(1, $message->getCurrentStep());
        $envelopes = $this->messageBus->getMessages();
        static::assertCount(1, $envelopes);
        static::assertSame($message, $envelopes[0]->getMessage());
    }

    public function testStepWithMessagesDispatchesThemAndStays(): void
    {
        $message = $this->createMessage(['product', 'image'], 0);
        $syncMessages = [new ProductSingleSyncMessage(), new ProductSingleSyncMessage()];
        $this->runService->method('isRunActive')->willReturn(true);
        $this->runService->method('getActualMessageCount')->willReturn(0);
        $this->productSyncManager->method('createMessages')->willReturn($syncMessages);
        $this->runService->expects($this->never())->method('increaseStep');
        $this->runService->expects($this->never())->method('finishRun');

        $this->invoke($message);

        static::assertSame(0, $message->getCurrentStep());
        $dispatched = \array_map(static fn ($envelope) => $envelope->getMessage(), $this->messageBus->getMessages());
        static::assertSame($syncMessages, $dispatched);
    }

    #[DataProvider('stepProvider')]
    public function testCreatesMessagesWithTheManagerOfTheStep(string $step, string $manager): void
    {
        $message = $this->createMessage([$step], 0);
        $this->runService->method('isRunActive')->willReturn(true);
        $this->runService->method('getActualMessageCount')->willReturn(0);

        $this->imageSyncManager->expects($this->exactly((int) ($manager === 'image')))
            ->method('createMessages')
            ->with($message->getSalesChannel(), $message->getContext(), $this->runId)
            ->willReturn([new ProductSingleSyncMessage()]);
        $this->inventorySyncManager->expects($this->exactly((int) ($manager === 'inventory')))
            ->method('createMessages')
            ->with($message->getSalesChannel(), $message->getContext(), $this->runId)
            ->willReturn([new ProductSingleSyncMessage()]);
        $this->productSyncManager->expects($this->exactly((int) ($manager === 'product')))
            ->method('createMessages')
            ->with($message->getSalesChannel(), $message->getContext(), $this->runId)
            ->willReturn([new ProductSingleSyncMessage()]);

        $this->invoke($message);

        static::assertCount(1, $this->messageBus->getMessages());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function stepProvider(): iterable
    {
        yield 'image' => [SyncManagerHandler::SYNC_IMAGE, 'image'];
        yield 'inventory' => [SyncManagerHandler::SYNC_INVENTORY, 'inventory'];
        yield 'product' => [SyncManagerHandler::SYNC_PRODUCT, 'product'];
    }

    public function testUnknownStepFailsTheRun(): void
    {
        $message = $this->createMessage(['unknown'], 0);
        $this->runService->method('isRunActive')->willReturn(true);
        $this->runService->method('getActualMessageCount')->willReturn(0);
        $this->expectFailure($message, new UnknownSyncStepException('unknown'));

        $this->invoke($message);

        static::assertSame([], $this->messageBus->getMessages());
    }

    public function testHydrationErrorFailsTheRun(): void
    {
        $message = $this->createMessage(['product'], 0);
        $error = new \RuntimeException('hydration failed');
        $this->runService->method('isRunActive')->willReturn(true);
        $this->messageHydrator->method('hydrateMessage')->willThrowException($error);
        $this->expectFailure($message, $error);

        $this->invoke($message);

        static::assertSame([], $this->messageBus->getMessages());
    }

    private function expectFailure(SyncManagerMessage $message, \Throwable $error): void
    {
        $this->logger->expects($this->once())
            ->method('error')
            ->with('Could not start the PayPal POS sync', [Log::EXCEPTION => $error]);
        $this->runService->expects($this->once())
            ->method('finishRun')
            ->with($this->runId, $message->getContext(), PosSalesChannelRunDefinition::STATUS_FAILED);
        $this->runService->expects($this->once())->method('writeLog')->with($this->runId);
    }

    /**
     * @param list<string> $steps
     */
    private function createMessage(array $steps, int $currentStep): SyncManagerMessage
    {
        $salesChannel = new SalesChannelEntity();
        $salesChannel->setId(Uuid::randomHex());

        $message = new SyncManagerMessage();
        $message->setRunId($this->runId);
        $message->setSalesChannel($salesChannel);
        $message->setSteps($steps);
        $message->setCurrentStep($currentStep);

        return $message;
    }

    private function invoke(SyncManagerMessage $message): void
    {
        $handler = new SyncManagerHandler(
            new MessageDispatcher($this->messageBus, static::createStub(Connection::class), new MockClock()),
            $this->messageHydrator,
            $this->runService,
            $this->logger,
            $this->imageSyncManager,
            $this->inventorySyncManager,
            $this->productSyncManager,
        );

        $handler($message);
    }
}
