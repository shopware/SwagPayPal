<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Unit\Pos\Schedule;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\MessageQueue\ScheduledTask\ScheduledTaskCollection;
use Shopware\Core\Framework\MessageQueue\ScheduledTask\ScheduledTaskDefinition;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\SalesChannelCollection;
use Shopware\Core\System\SalesChannel\SalesChannelDefinition;
use Shopware\Core\System\SalesChannel\SalesChannelEntity;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;
use Swag\PayPal\Pos\Run\Task\CompleteTask;
use Swag\PayPal\Pos\Schedule\CompleteSyncTaskHandler;
use Swag\PayPal\Test\Unit\Pos\Helper\PosSalesChannelFactory;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(CompleteSyncTaskHandler::class)]
class CompleteSyncTaskHandlerTest extends TestCase
{
    public function testRunExecutesTheTaskForEachPosSalesChannel(): void
    {
        $first = PosSalesChannelFactory::create();
        $second = PosSalesChannelFactory::create();
        $second->setId(Uuid::randomHex());

        $executed = [];
        $completeTask = $this->createMock(CompleteTask::class);
        $completeTask->expects($this->exactly(2))
            ->method('execute')
            ->willReturnCallback(static function (SalesChannelEntity $salesChannel, Context $context) use (&$executed): string {
                $executed[] = $salesChannel->getId();

                return Uuid::randomHex();
            });

        /** @var StaticEntityRepository<ScheduledTaskCollection> $scheduledTaskRepository */
        $scheduledTaskRepository = new StaticEntityRepository([], new ScheduledTaskDefinition());

        $handler = new CompleteSyncTaskHandler(
            $scheduledTaskRepository,
            new NullLogger(),
            $this->createSalesChannelRepository($first, $second),
            $completeTask,
        );
        $handler->run();

        static::assertSame([$first->getId(), $second->getId()], $executed);
    }

    /**
     * @return StaticEntityRepository<SalesChannelCollection>
     */
    private function createSalesChannelRepository(SalesChannelEntity ...$salesChannels): StaticEntityRepository
    {
        /** @var StaticEntityRepository<SalesChannelCollection> $repository */
        $repository = new StaticEntityRepository([new SalesChannelCollection($salesChannels)], new SalesChannelDefinition());

        return $repository;
    }
}
