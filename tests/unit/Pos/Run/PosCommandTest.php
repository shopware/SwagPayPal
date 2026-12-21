<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Unit\Pos\Run;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\SalesChannelCollection;
use Shopware\Core\System\SalesChannel\SalesChannelDefinition;
use Shopware\Core\System\SalesChannel\SalesChannelEntity;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;
use Swag\PayPal\Pos\Command\AbstractPosCommand;
use Swag\PayPal\Pos\Command\PosImageSyncCommand;
use Swag\PayPal\Pos\Command\PosInventorySyncCommand;
use Swag\PayPal\Pos\Command\PosLogCleanupCommand;
use Swag\PayPal\Pos\Command\PosProductSyncCommand;
use Swag\PayPal\Pos\Command\PosSyncCommand;
use Swag\PayPal\Pos\Command\PosSyncResetCommand;
use Swag\PayPal\Pos\DataAbstractionLayer\Entity\PosSalesChannelEntity;
use Swag\PayPal\Pos\Run\Administration\LogCleaner;
use Swag\PayPal\Pos\Run\Administration\SyncResetter;
use Swag\PayPal\Pos\Run\Task\AbstractTask;
use Swag\PayPal\Pos\Run\Task\CompleteTask;
use Swag\PayPal\Pos\Run\Task\ImageTask;
use Swag\PayPal\Pos\Run\Task\InventoryTask;
use Swag\PayPal\Pos\Run\Task\ProductTask;
use Swag\PayPal\SwagPayPal;
use Swag\PayPal\Test\Unit\Pos\_fixtures\ConstantsForTesting;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(AbstractPosCommand::class)]
class PosCommandTest extends TestCase
{
    private const INVALID_CHANNEL_ID = 'notASalesChannelId';

    /**
     * @var StaticEntityRepository<SalesChannelCollection>
     */
    private StaticEntityRepository $salesChannelRepository;

    /**
     * @var AbstractPosCommand[]
     */
    private array $commands;

    protected function setUp(): void
    {
        $this->salesChannelRepository = new StaticEntityRepository([], new SalesChannelDefinition());
        $this->commands = $this->createCommands();
    }

    /**
     * @return list<array{class-string<AbstractPosCommand>, class-string<AbstractTask>}>
     */
    public static function dataProviderSyncFunctions(): array
    {
        return [
            [PosSyncCommand::class, CompleteTask::class],
            [PosInventorySyncCommand::class, InventoryTask::class],
            [PosProductSyncCommand::class, ProductTask::class],
            [PosImageSyncCommand::class, ImageTask::class],
        ];
    }

    /**
     * @return \Generator<int, array{string}>
     */
    public static function dataProviderFunctions(): \Generator
    {
        foreach (static::dataProviderSyncFunctions() as [$function]) {
            yield [$function];
        }

        yield [PosLogCleanupCommand::class];
        yield [PosSyncResetCommand::class];
    }

    #[DataProvider('dataProviderFunctions')]
    public function testSyncWithInvalidId(string $commandClassName): void
    {
        $this->salesChannelRepository->addSearch(new SalesChannelCollection());
        $input = new ArrayInput(['salesChannelId' => self::INVALID_CHANNEL_ID]);
        static::assertSame(1, $this->commands[$commandClassName]->run($input, new NullOutput()));
    }

    #[DataProvider('dataProviderFunctions')]
    public function testSyncWithValidId(string $commandClassName): void
    {
        $salesChannel = $this->createPosSalesChannel();
        $this->salesChannelRepository->addSearch(new SalesChannelCollection([$salesChannel]));
        $input = new ArrayInput(['salesChannelId' => $salesChannel->getId()]);
        static::assertSame(0, $this->commands[$commandClassName]->run($input, new NullOutput()));
    }

    /**
     * @param class-string<AbstractTask> $taskClass
     */
    #[DataProvider('dataProviderSyncFunctions')]
    public function testCommandExecutesItsTaskForTheSalesChannel(string $commandClassName, string $taskClass): void
    {
        $salesChannel = $this->createPosSalesChannel();
        $this->salesChannelRepository->addSearch(new SalesChannelCollection([$salesChannel]));
        $task = $this->createMock($taskClass);
        $task->expects($this->once())->method('execute')->with($salesChannel);

        static::assertSame(0, $this->createCommands($task)[$commandClassName]->run(new ArrayInput([]), new NullOutput()));
    }

    public function testLogCleanupCleansEverySalesChannel(): void
    {
        $this->salesChannelRepository->addSearch(new SalesChannelCollection([$this->createPosSalesChannel(), $this->createPosSalesChannel()]));
        $logCleaner = $this->createMock(LogCleaner::class);
        $logCleaner->expects($this->exactly(2))->method('cleanUpLog');
        $command = new PosLogCleanupCommand($this->salesChannelRepository, $logCleaner);

        static::assertSame(0, $command->run(new ArrayInput([]), new NullOutput()));
    }

    public function testLogCleanupOfOneSalesChannel(): void
    {
        $salesChannelId = Uuid::randomHex();
        $this->salesChannelRepository->addSearch(new SalesChannelCollection([$this->createPosSalesChannel($salesChannelId)]));
        $logCleaner = $this->createMock(LogCleaner::class);
        $logCleaner->expects($this->once())->method('cleanUpLog')->with($salesChannelId);
        $command = new PosLogCleanupCommand($this->salesChannelRepository, $logCleaner);

        static::assertSame(0, $command->run(new ArrayInput(['salesChannelId' => $salesChannelId]), new NullOutput()));
    }

    public function testSyncResetResetsEverySalesChannel(): void
    {
        $this->salesChannelRepository->addSearch(new SalesChannelCollection([$this->createPosSalesChannel(), $this->createPosSalesChannel()]));
        $syncResetter = $this->createMock(SyncResetter::class);
        $syncResetter->expects($this->exactly(2))->method('resetSync');
        $command = new PosSyncResetCommand($this->salesChannelRepository, $syncResetter);

        static::assertSame(0, $command->run(new ArrayInput([]), new NullOutput()));
    }

    public function testSyncResetOfOneSalesChannel(): void
    {
        $salesChannelId = Uuid::randomHex();
        $this->salesChannelRepository->addSearch(new SalesChannelCollection([$this->createPosSalesChannel($salesChannelId)]));
        $syncResetter = $this->createMock(SyncResetter::class);
        $syncResetter->expects($this->once())->method('resetSync')->with(
            static::callback(static fn (SalesChannelEntity $salesChannel): bool => $salesChannel->getId() === $salesChannelId)
        );
        $command = new PosSyncResetCommand($this->salesChannelRepository, $syncResetter);

        static::assertSame(0, $command->run(new ArrayInput(['salesChannelId' => $salesChannelId]), new NullOutput()));
    }

    /**
     * @return array<class-string<AbstractPosCommand>, AbstractPosCommand>
     */
    private function createCommands(?AbstractTask $task = null): array
    {
        return [
            PosSyncCommand::class => new PosSyncCommand($this->salesChannelRepository, $task instanceof CompleteTask ? $task : static::createStub(CompleteTask::class)),
            PosImageSyncCommand::class => new PosImageSyncCommand($this->salesChannelRepository, $task instanceof ImageTask ? $task : static::createStub(ImageTask::class)),
            PosInventorySyncCommand::class => new PosInventorySyncCommand($this->salesChannelRepository, $task instanceof InventoryTask ? $task : static::createStub(InventoryTask::class)),
            PosProductSyncCommand::class => new PosProductSyncCommand($this->salesChannelRepository, $task instanceof ProductTask ? $task : static::createStub(ProductTask::class)),
            PosLogCleanupCommand::class => new PosLogCleanupCommand($this->salesChannelRepository, static::createStub(LogCleaner::class)),
            PosSyncResetCommand::class => new PosSyncResetCommand($this->salesChannelRepository, static::createStub(SyncResetter::class)),
        ];
    }

    private function createPosSalesChannel(?string $id = null): SalesChannelEntity
    {
        $salesChannel = new SalesChannelEntity();
        $salesChannel->setId($id ?? Uuid::randomHex());
        $salesChannel->setTypeId(SwagPayPal::SALES_CHANNEL_TYPE_POS);
        $salesChannel->setActive(true);
        $salesChannel->addExtension(SwagPayPal::SALES_CHANNEL_POS_EXTENSION, (new PosSalesChannelEntity())->assign(['apiKey' => ConstantsForTesting::VALID_API_KEY]));

        return $salesChannel;
    }
}
