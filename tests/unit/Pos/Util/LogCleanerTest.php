<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Unit\Pos\Util;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;
use Shopware\Core\Test\TestDefaults;
use Swag\PayPal\Pos\DataAbstractionLayer\Entity\PosSalesChannelRunCollection;
use Swag\PayPal\Pos\DataAbstractionLayer\Entity\PosSalesChannelRunDefinition;
use Swag\PayPal\Pos\DataAbstractionLayer\Entity\PosSalesChannelRunEntity;
use Swag\PayPal\Pos\DataAbstractionLayer\Entity\PosSalesChannelRunLogCollection;
use Swag\PayPal\Pos\DataAbstractionLayer\Entity\PosSalesChannelRunLogEntity;
use Swag\PayPal\Pos\Run\Administration\LogCleaner;
use Symfony\Component\Clock\NativeClock;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(LogCleaner::class)]
class LogCleanerTest extends TestCase
{
    public function testCleanUpLogDeletesTheOutdatedRuns(): void
    {
        $runRepository = new StaticEntityRepository([$this->createLogHistory()], new PosSalesChannelRunDefinition());
        $logCleaner = new LogCleaner($runRepository, new NativeClock());

        $logCleaner->cleanUpLog(TestDefaults::SALES_CHANNEL, Context::createDefaultContext());

        static::assertSame([[['id' => 'run5'], ['id' => 'run7']]], $runRepository->deletes);
    }

    public function testClearLogDeletesAllRuns(): void
    {
        $runIds = \array_map(static fn (int $i) => "run{$i}", \range(1, 7));
        $runRepository = new StaticEntityRepository([$runIds], new PosSalesChannelRunDefinition());
        $logCleaner = new LogCleaner($runRepository, new NativeClock());

        $logCleaner->clearLog(TestDefaults::SALES_CHANNEL, Context::createDefaultContext());

        static::assertSame([\array_map(static fn (string $id) => ['id' => $id], $runIds)], $runRepository->deletes);
    }

    private function createLogHistory(): PosSalesChannelRunCollection
    {
        $runs = new PosSalesChannelRunCollection();
        for ($i = 1; $i <= 7; ++$i) {
            $run = new PosSalesChannelRunEntity();
            $run->setId("run{$i}");
            $run->setCreatedAt(new \DateTime("-{$i} hours"));
            if ($i === 7) {
                $run->setCreatedAt(new \DateTime('-2 months'));
            }

            $logs = new PosSalesChannelRunLogCollection();

            $logAlways = new PosSalesChannelRunLogEntity();
            $logAlways->setId(Uuid::randomHex());
            $logAlways->setProductId('alwaysExistingProductId');
            $logs->add($logAlways);

            if ($i === 4 || $i === 7) {
                $logSometimes = new PosSalesChannelRunLogEntity();
                $logSometimes->setId(Uuid::randomHex());
                $logSometimes->setProductId('lessThanThreeTimesExistingProductId');
                $logs->add($logSometimes);
            }

            if ($i === 6) {
                $logNoProductReference = new PosSalesChannelRunLogEntity();
                $logNoProductReference->setId(Uuid::randomHex());
                $logs->add($logNoProductReference);
            }

            $run->setLogs($logs);
            $runs->add($run);
        }

        return $runs;
    }
}
