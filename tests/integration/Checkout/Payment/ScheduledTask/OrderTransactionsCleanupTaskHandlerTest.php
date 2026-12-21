<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Integration\Checkout\Payment\ScheduledTask;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\DatabaseTransactionBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Swag\PayPal\Checkout\Payment\ScheduledTask\OrderTransactionsCleanupTaskHandler;
use Symfony\Component\Clock\MockClock;

/**
 * @internal
 */
#[Package('checkout')]
class OrderTransactionsCleanupTaskHandlerTest extends TestCase
{
    use DatabaseTransactionBehaviour;
    use KernelTestBehaviour;

    private const NOW = '2026-12-19 12:00:00';

    private const CUTOFF = '2026-12-05 12:00:00';

    private Connection $connection;

    protected function setUp(): void
    {
        $this->connection = self::getContainer()->get(Connection::class);
    }

    #[DataProvider('timeZoneProvider')]
    public function testRunDeletesOnlyTransactionsOlderThanRetention(string $timeZone): void
    {
        $this->insertTransaction('far-in-the-past', '2026-01-01 00:00:00');
        $this->insertTransaction('just-too-old', '2026-12-05 11:59:59');
        $this->insertTransaction('exactly-at-cutoff', self::CUTOFF);
        $this->insertTransaction('just-recent-enough', '2026-12-05 12:00:01');
        $this->insertTransaction('from-today', self::NOW);

        $this->createHandler($timeZone)->run();

        static::assertEqualsCanonicalizing(
            ['exactly-at-cutoff', 'just-recent-enough', 'from-today'],
            $this->fetchRemainingPayPalOrderIds(),
        );
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function timeZoneProvider(): iterable
    {
        yield 'clock in UTC' => ['UTC'];
        yield 'clock east of UTC' => ['Europe/Berlin'];
        yield 'clock west of UTC' => ['America/Los_Angeles'];
    }

    private function createHandler(string $timeZone): OrderTransactionsCleanupTaskHandler
    {
        $now = (new \DateTimeImmutable(self::NOW, new \DateTimeZone('UTC')))->setTimezone(new \DateTimeZone($timeZone));

        return new OrderTransactionsCleanupTaskHandler(
            self::getContainer()->get('scheduled_task.repository'),
            new NullLogger(),
            $this->connection,
            new MockClock($now),
        );
    }

    private function insertTransaction(string $paypalOrderId, string $createdAt): void
    {
        $this->connection->executeStatement('SET FOREIGN_KEY_CHECKS = 0');

        try {
            $this->connection->insert('swag_paypal_order_transactions', [
                'order_transaction_id' => Uuid::randomBytes(),
                'order_transaction_version_id' => Uuid::fromHexToBytes(Defaults::LIVE_VERSION),
                'paypal_order_id' => $paypalOrderId,
                'created_at' => $createdAt,
            ]);
        } finally {
            $this->connection->executeStatement('SET FOREIGN_KEY_CHECKS = 1');
        }
    }

    /**
     * @return list<string>
     */
    private function fetchRemainingPayPalOrderIds(): array
    {
        return \array_values($this->connection->fetchFirstColumn(
            'SELECT `paypal_order_id` FROM `swag_paypal_order_transactions` WHERE `paypal_order_id` IN (:ids)',
            ['ids' => ['far-in-the-past', 'just-too-old', 'exactly-at-cutoff', 'just-recent-enough', 'from-today']],
            ['ids' => ArrayParameterType::STRING],
        ));
    }
}
