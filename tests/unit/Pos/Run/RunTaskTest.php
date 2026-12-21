<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Unit\Pos\Run;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Test\Stub\MessageBus\CollectingMessageBus;
use Swag\PayPal\Pos\MessageQueue\Handler\SyncManagerHandler;
use Swag\PayPal\Pos\MessageQueue\Message\SyncManagerMessage;
use Swag\PayPal\Pos\MessageQueue\MessageDispatcher;
use Swag\PayPal\Pos\Run\RunService;
use Swag\PayPal\Pos\Run\Task\AbstractTask;
use Swag\PayPal\Pos\Run\Task\CompleteTask;
use Swag\PayPal\Pos\Run\Task\ImageTask;
use Swag\PayPal\Pos\Run\Task\InventoryTask;
use Swag\PayPal\Pos\Run\Task\ProductTask;
use Swag\PayPal\Test\Unit\Pos\Helper\PosSalesChannelFactory;
use Symfony\Component\Clock\NativeClock;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(AbstractTask::class)]
#[CoversClass(CompleteTask::class)]
#[CoversClass(ImageTask::class)]
#[CoversClass(InventoryTask::class)]
#[CoversClass(ProductTask::class)]
class RunTaskTest extends TestCase
{
    private CollectingMessageBus $messageBus;

    private MockObject $runService;

    /**
     * @var array<class-string<AbstractTask>, AbstractTask>
     */
    private array $tasks;

    protected function setUp(): void
    {
        $this->messageBus = new CollectingMessageBus();
        $this->runService = $this->createMock(RunService::class);

        $messageDispatcher = new MessageDispatcher($this->messageBus, static::createStub(Connection::class), new NativeClock());
        $this->tasks = [
            CompleteTask::class => new CompleteTask($messageDispatcher, $this->runService),
            ProductTask::class => new ProductTask($messageDispatcher, $this->runService),
            ImageTask::class => new ImageTask($messageDispatcher, $this->runService),
            InventoryTask::class => new InventoryTask($messageDispatcher, $this->runService),
        ];
    }

    public static function dataProviderRunTaskName(): array
    {
        return [
            [CompleteTask::class, 'complete'],
            [ProductTask::class, 'product'],
            [ImageTask::class, 'image'],
            [InventoryTask::class, 'inventory'],
        ];
    }

    /**
     * @param class-string<AbstractTask> $taskName
     */
    #[DataProvider('dataProviderRunTaskName')]
    public function testTaskHasItsRunTaskName(string $taskName, string $expectedName): void
    {
        $task = $this->getMockBuilder($taskName)
            ->disableOriginalConstructor()
            ->onlyMethods(['execute'])
            ->getMock();

        static::assertSame($expectedName, $task->getRunTaskName());
    }

    public static function dataProviderExecution(): array
    {
        return [
            [
                CompleteTask::class,
                [
                    SyncManagerHandler::SYNC_PRODUCT,
                    SyncManagerHandler::SYNC_IMAGE,
                    SyncManagerHandler::SYNC_PRODUCT,
                    SyncManagerHandler::SYNC_INVENTORY,
                ],
            ],
            [
                ProductTask::class,
                [
                    SyncManagerHandler::SYNC_PRODUCT,
                ],
            ],
            [
                ImageTask::class,
                [
                    SyncManagerHandler::SYNC_IMAGE,
                ],
            ],
            [
                InventoryTask::class,
                [
                    SyncManagerHandler::SYNC_INVENTORY,
                ],
            ],
        ];
    }

    /**
     * @param class-string<AbstractTask> $taskName
     */
    #[DataProvider('dataProviderExecution')]
    public function testExecutionStartsARunWithTheStepsOfTheTask(string $taskName, array $serviceCalls): void
    {
        $context = Context::createDefaultContext();

        $salesChannel = PosSalesChannelFactory::create();

        $task = $this->tasks[$taskName];

        $this->runService->expects($this->once())->method('startRun');

        $task->execute($salesChannel, $context);

        $envelope = \current($this->messageBus->getMessages());
        static::assertNotFalse($envelope);
        $message = $envelope->getMessage();
        static::assertInstanceOf(SyncManagerMessage::class, $message);
        static::assertSame($serviceCalls, $message->getSteps());
    }
}
