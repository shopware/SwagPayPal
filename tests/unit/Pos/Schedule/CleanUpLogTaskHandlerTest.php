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
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\MessageQueue\ScheduledTask\ScheduledTaskCollection;
use Shopware\Core\Framework\MessageQueue\ScheduledTask\ScheduledTaskDefinition;
use Shopware\Core\System\SalesChannel\SalesChannelCollection;
use Shopware\Core\System\SalesChannel\SalesChannelDefinition;
use Shopware\Core\System\SalesChannel\SalesChannelEntity;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;
use Shopware\Core\Test\TestDefaults;
use Swag\PayPal\Pos\Run\Administration\LogCleaner;
use Swag\PayPal\Pos\Schedule\CleanUpLogTaskHandler;
use Swag\PayPal\Test\Unit\Pos\Helper\PosSalesChannelFactory;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(CleanUpLogTaskHandler::class)]
class CleanUpLogTaskHandlerTest extends TestCase
{
    public function testRunCleansUpTheLogOfEachPosSalesChannel(): void
    {
        $logCleaner = $this->createMock(LogCleaner::class);
        $logCleaner->expects($this->once())->method('cleanUpLog')->with(TestDefaults::SALES_CHANNEL);

        /** @var StaticEntityRepository<ScheduledTaskCollection> $scheduledTaskRepository */
        $scheduledTaskRepository = new StaticEntityRepository([], new ScheduledTaskDefinition());

        $handler = new CleanUpLogTaskHandler(
            $scheduledTaskRepository,
            new NullLogger(),
            $this->createSalesChannelRepository(PosSalesChannelFactory::create()),
            $logCleaner,
        );
        $handler->run();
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
