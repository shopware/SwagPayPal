<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Unit\Pos\Run;

use Doctrine\DBAL\Connection;
use Monolog\Logger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\SalesChannelCollection;
use Shopware\Core\System\SalesChannel\SalesChannelDefinition;
use Shopware\Core\System\SalesChannel\SalesChannelEntity;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;
use Shopware\Core\Test\TestDefaults;
use Swag\PayPal\Pos\DataAbstractionLayer\Entity\PosSalesChannelEntity;
use Swag\PayPal\Pos\DataAbstractionLayer\Entity\PosSalesChannelRunCollection;
use Swag\PayPal\Pos\DataAbstractionLayer\Entity\PosSalesChannelRunDefinition;
use Swag\PayPal\Pos\DataAbstractionLayer\Entity\PosSalesChannelRunEntity;
use Swag\PayPal\Pos\DataAbstractionLayer\Entity\PosSalesChannelRunLogCollection;
use Swag\PayPal\Pos\DataAbstractionLayer\Entity\PosSalesChannelRunLogDefinition;
use Swag\PayPal\Pos\MessageQueue\Message\SyncManagerMessage;
use Swag\PayPal\Pos\MessageQueue\MessageDispatcher;
use Swag\PayPal\Pos\Run\Administration\LogCleaner;
use Swag\PayPal\Pos\Run\Task\CompleteTask;
use Swag\PayPal\Pos\Run\Task\InventoryTask;
use Swag\PayPal\Pos\Schedule\CleanUpLogTaskHandler;
use Swag\PayPal\Pos\Schedule\CompleteSyncTaskHandler;
use Swag\PayPal\Pos\Schedule\InventorySyncTaskHandler;
use Swag\PayPal\SwagPayPal;
use Swag\PayPal\Test\Pos\ConstantsForTesting;
use Swag\PayPal\Test\Pos\Mock\MessageBusMock;
use Swag\PayPal\Test\Pos\Mock\RunServiceMock;
use Symfony\Component\Clock\NativeClock;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(CleanUpLogTaskHandler::class)]
#[CoversClass(CompleteSyncTaskHandler::class)]
#[CoversClass(InventorySyncTaskHandler::class)]
class ScheduledTaskTest extends TestCase
{
    public function testCompleteSync(): void
    {
        $salesChannelRepository = $this->createSalesChannelRepository(2);
        $scheduledTaskRepository = $this->createMock(EntityRepository::class);

        $messageBus = new MessageBusMock();
        $runRepository = new StaticEntityRepository([], new PosSalesChannelRunDefinition());
        $runService = new RunServiceMock($runRepository, new StaticEntityRepository([], new PosSalesChannelRunLogDefinition()), $this->createMock(Connection::class), new Logger('test'), new NativeClock());
        $completeTask = new CompleteTask(new MessageDispatcher($messageBus, $this->createMock(Connection::class), new NativeClock()), $runService);

        $taskHandler = new CompleteSyncTaskHandler($scheduledTaskRepository, new NullLogger(), $salesChannelRepository, $completeTask);

        $taskHandler->run();

        static::assertCount(2, $runRepository->creates);

        $envelope = \current($messageBus->getEnvelopes());
        static::assertNotFalse($envelope);
        /** @var SyncManagerMessage $message */
        $message = $envelope->getMessage();
        static::assertSame($completeTask->getSteps(), $message->getSteps());
    }

    public function testInventorySync(): void
    {
        $salesChannelRepository = $this->createSalesChannelRepository(2);
        $scheduledTaskRepository = $this->createMock(EntityRepository::class);

        $messageBus = new MessageBusMock();
        $runRepository = new StaticEntityRepository([], new PosSalesChannelRunDefinition());
        $runService = new RunServiceMock($runRepository, new StaticEntityRepository([], new PosSalesChannelRunLogDefinition()), $this->createMock(Connection::class), new Logger('test'), new NativeClock());
        $inventoryTask = new InventoryTask(new MessageDispatcher($messageBus, $this->createMock(Connection::class), new NativeClock()), $runService);

        $taskHandler = new InventorySyncTaskHandler($scheduledTaskRepository, new NullLogger(), $salesChannelRepository, $inventoryTask);

        $taskHandler->run();

        static::assertCount(2, $runRepository->creates);

        $envelope = \current($messageBus->getEnvelopes());
        static::assertNotFalse($envelope);
        /** @var SyncManagerMessage $message */
        $message = $envelope->getMessage();
        static::assertSame($inventoryTask->getSteps(), $message->getSteps());
    }

    public function testCleanUpLog(): void
    {
        $salesChannelRepository = $this->createSalesChannelRepository(1);
        $scheduledTaskRepository = $this->createMock(EntityRepository::class);

        $runA = new PosSalesChannelRunEntity();
        $runA->setId(Uuid::randomHex());
        $runA->setSalesChannelId(TestDefaults::SALES_CHANNEL);
        $runA->setLogs(new PosSalesChannelRunLogCollection());
        $runB = new PosSalesChannelRunEntity();
        $runB->setId(Uuid::randomHex());
        $runB->setSalesChannelId(TestDefaults::SALES_CHANNEL);
        $runB->setLogs(new PosSalesChannelRunLogCollection());
        $runRepository = new StaticEntityRepository([new PosSalesChannelRunCollection([$runA, $runB])], new PosSalesChannelRunDefinition());
        $logCleaner = new LogCleaner($runRepository, new NativeClock());

        $taskHandler = new CleanUpLogTaskHandler($scheduledTaskRepository, new NullLogger(), $salesChannelRepository, $logCleaner);

        $taskHandler->run();

        static::assertSame([[['id' => $runB->getId()]]], $runRepository->deletes);
    }

    /**
     * @return StaticEntityRepository<SalesChannelCollection>
     */
    private function createSalesChannelRepository(int $count): StaticEntityRepository
    {
        $salesChannels = new SalesChannelCollection();
        for ($i = 0; $i < $count; ++$i) {
            $salesChannel = new SalesChannelEntity();
            $salesChannel->setId(Uuid::randomHex());
            $salesChannel->setTypeId(SwagPayPal::SALES_CHANNEL_TYPE_POS);
            $salesChannel->setActive(true);
            $salesChannel->addExtension(SwagPayPal::SALES_CHANNEL_POS_EXTENSION, (new PosSalesChannelEntity())->assign(['apiKey' => ConstantsForTesting::VALID_API_KEY]));
            $salesChannels->add($salesChannel);
        }

        /** @var StaticEntityRepository<SalesChannelCollection> $repository */
        $repository = new StaticEntityRepository([$salesChannels], new SalesChannelDefinition());

        return $repository;
    }
}
