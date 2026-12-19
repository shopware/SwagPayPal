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
use Shopware\Core\Framework\Api\Exception\InvalidSalesChannelIdException;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\SalesChannelCollection;
use Shopware\Core\System\SalesChannel\SalesChannelDefinition;
use Shopware\Core\System\SalesChannel\SalesChannelEntity;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;
use Swag\PayPal\Pos\DataAbstractionLayer\Entity\PosSalesChannelEntity;
use Swag\PayPal\Pos\PosSyncController;
use Swag\PayPal\Pos\Run\Administration\LogCleaner;
use Swag\PayPal\Pos\Run\Administration\SyncResetter;
use Swag\PayPal\Pos\Run\RunService;
use Swag\PayPal\Pos\Run\Task\AbstractTask;
use Swag\PayPal\Pos\Run\Task\CompleteTask;
use Swag\PayPal\Pos\Run\Task\ImageTask;
use Swag\PayPal\Pos\Run\Task\InventoryTask;
use Swag\PayPal\Pos\Run\Task\ProductTask;
use Swag\PayPal\Pos\Sync\ProductSelection;
use Swag\PayPal\SwagPayPal;
use Swag\PayPal\Test\Unit\Pos\_fixtures\ConstantsForTesting;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(PosSyncController::class)]
class PosSyncControllerTest extends TestCase
{
    private const INVALID_CHANNEL_ID = 'notASalesChannelId';

    private PosSyncController $posSyncController;

    /**
     * @var StaticEntityRepository<SalesChannelCollection>
     */
    private StaticEntityRepository $salesChannelRepository;

    private ?Criteria $salesChannelCriteria = null;

    protected function setUp(): void
    {
        $this->salesChannelRepository = new StaticEntityRepository([], new SalesChannelDefinition());
        $this->posSyncController = $this->createController();
    }

    /**
     * @return list<array{string, class-string<AbstractTask>}>
     */
    public static function dataProviderSyncFunctions(): array
    {
        return [
            ['syncAll', CompleteTask::class],
            ['syncInventory', InventoryTask::class],
            ['syncProducts', ProductTask::class],
            ['syncImages', ImageTask::class],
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

        yield ['cleanUpLog'];
        yield ['resetSync'];
    }

    #[DataProvider('dataProviderFunctions')]
    public function testSyncWithInvalidId(string $syncFunction): void
    {
        $context = Context::createDefaultContext();
        $this->salesChannelRepository->addSearch(new SalesChannelCollection());
        $this->expectException(InvalidSalesChannelIdException::class);

        // @phpstan-ignore method.dynamicName
        $this->posSyncController->{$syncFunction}(self::INVALID_CHANNEL_ID, $context);
    }

    /**
     * @param class-string<AbstractTask> $taskClass
     */
    #[DataProvider('dataProviderSyncFunctions')]
    public function testSyncExecutesTheTaskAndReturnsItsRunId(string $syncFunction, string $taskClass): void
    {
        $context = Context::createDefaultContext();
        $salesChannel = $this->queuePosSalesChannel();
        $task = $this->createMock($taskClass);
        $task->expects($this->once())->method('execute')->with($salesChannel, $context)->willReturn('runId');

        // @phpstan-ignore method.dynamicName
        $response = $this->createController(task: $task)->{$syncFunction}($salesChannel->getId(), $context);

        static::assertInstanceOf(JsonResponse::class, $response);
        static::assertSame('{"runId":"runId"}', $response->getContent());
        static::assertNotNull($this->salesChannelCriteria);
        static::assertSame([$salesChannel->getId()], $this->salesChannelCriteria->getIds());
        static::assertEquals([
            new EqualsFilter('typeId', SwagPayPal::SALES_CHANNEL_TYPE_POS),
            new EqualsFilter('active', true),
        ], $this->salesChannelCriteria->getFilters());
        static::assertTrue($this->salesChannelCriteria->hasAssociation(SwagPayPal::SALES_CHANNEL_POS_EXTENSION));
        static::assertTrue($this->salesChannelCriteria->hasAssociation('currency'));
    }

    public function testAbortSyncAbortsTheRun(): void
    {
        $runId = Uuid::randomHex();
        $context = Context::createDefaultContext();
        $runService = $this->createMock(RunService::class);
        $runService->expects($this->once())->method('abortRun')->with($runId, $context);

        $response = $this->createController(runService: $runService)->abortSync($runId, $context);

        static::assertSame(Response::HTTP_NO_CONTENT, $response->getStatusCode());
    }

    public function testCleanUpLog(): void
    {
        $context = Context::createDefaultContext();
        $salesChannel = $this->queuePosSalesChannel();
        $logCleaner = $this->createMock(LogCleaner::class);
        $logCleaner->expects($this->once())->method('clearLog')->with($salesChannel->getId(), $context);

        $response = $this->createController(logCleaner: $logCleaner)->cleanUpLog($salesChannel->getId(), $context);

        static::assertSame(Response::HTTP_NO_CONTENT, $response->getStatusCode());
        $this->assertDeactivatedPosSalesChannelsAreFound();
    }

    public function testResetSyncResetsTheSyncOfTheSalesChannel(): void
    {
        $context = Context::createDefaultContext();
        $salesChannel = $this->queuePosSalesChannel();
        $syncResetter = $this->createMock(SyncResetter::class);
        $syncResetter->expects($this->once())->method('resetSync')->with($salesChannel, $context);

        $response = $this->createController(syncResetter: $syncResetter)->resetSync($salesChannel->getId(), $context);

        static::assertSame(Response::HTTP_NO_CONTENT, $response->getStatusCode());
        $this->assertDeactivatedPosSalesChannelsAreFound();
    }

    public function testProductLogLoadsTheFirstTenEntriesByDefault(): void
    {
        $productSelection = $this->createMock(ProductSelection::class);
        $productSelection->expects($this->once())->method('getProductLogCollection')->with(
            static::isInstanceOf(SalesChannelEntity::class),
            0,
            10
        );
        $salesChannel = $this->queuePosSalesChannel();

        $this->createController(productSelection: $productSelection)->getProductLog($salesChannel->getId(), new Request(), Context::createDefaultContext());

        $this->assertDeactivatedPosSalesChannelsAreFound();
    }

    public function testProductLogPaginated(): void
    {
        $productSelection = $this->createMock(ProductSelection::class);
        $productSelection->expects($this->once())->method('getProductLogCollection')->with(
            static::isInstanceOf(SalesChannelEntity::class),
            40,
            20
        );
        $salesChannel = $this->queuePosSalesChannel();

        $this->createController(productSelection: $productSelection)->getProductLog($salesChannel->getId(), new Request(['limit' => 20, 'page' => 3]), Context::createDefaultContext());
    }

    private function createController(
        ?LogCleaner $logCleaner = null,
        ?ProductSelection $productSelection = null,
        ?RunService $runService = null,
        ?SyncResetter $syncResetter = null,
        ?AbstractTask $task = null,
    ): PosSyncController {
        return new PosSyncController(
            $this->salesChannelRepository,
            $task instanceof CompleteTask ? $task : static::createStub(CompleteTask::class),
            $task instanceof ProductTask ? $task : static::createStub(ProductTask::class),
            $task instanceof ImageTask ? $task : static::createStub(ImageTask::class),
            $task instanceof InventoryTask ? $task : static::createStub(InventoryTask::class),
            $logCleaner ?? static::createStub(LogCleaner::class),
            $runService ?? static::createStub(RunService::class),
            $syncResetter ?? static::createStub(SyncResetter::class),
            $productSelection ?? static::createStub(ProductSelection::class),
        );
    }

    private function queuePosSalesChannel(): SalesChannelEntity
    {
        $salesChannel = new SalesChannelEntity();
        $salesChannel->setId(Uuid::randomHex());
        $salesChannel->setTypeId(SwagPayPal::SALES_CHANNEL_TYPE_POS);
        $salesChannel->setActive(true);
        $salesChannel->addExtension(SwagPayPal::SALES_CHANNEL_POS_EXTENSION, (new PosSalesChannelEntity())->assign(['apiKey' => ConstantsForTesting::VALID_API_KEY]));
        $this->salesChannelRepository->addSearch(function (Criteria $criteria) use ($salesChannel): SalesChannelCollection {
            $this->salesChannelCriteria = $criteria;

            return new SalesChannelCollection([$salesChannel]);
        });

        return $salesChannel;
    }

    private function assertDeactivatedPosSalesChannelsAreFound(): void
    {
        static::assertNotNull($this->salesChannelCriteria);
        static::assertEquals(
            [new EqualsFilter('typeId', SwagPayPal::SALES_CHANNEL_TYPE_POS)],
            $this->salesChannelCriteria->getFilters()
        );
    }
}
