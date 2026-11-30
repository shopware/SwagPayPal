<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Diagnostics\Log\Retention;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\MessageQueue\ScheduledTask\ScheduledTaskHandler;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * @internal
 */
#[Package('checkout')]
#[AsMessageHandler(handles: LogCleanupTask::class)]
class LogCleanupTaskHandler extends ScheduledTaskHandler
{
    public function __construct(
        EntityRepository $scheduledTaskRepository,
        LoggerInterface $logger,
        private readonly Connection $connection,
        private readonly ClockInterface $clock,
        private readonly int $maxAgeInDays,
        private readonly int $maxLines,
        private readonly int $batchSize,
    ) {
        parent::__construct($scheduledTaskRepository, $logger);
    }

    public function run(): void
    {
        $this->deleteOlderThan($this->clock->now()->modify(\sprintf('-%d days', $this->maxAgeInDays)));

        $oldestKept = $this->connection->fetchOne(
            'SELECT `created_at` FROM `swag_paypal_log` ORDER BY `created_at` DESC LIMIT 1 OFFSET :offset',
            ['offset' => \max(0, $this->maxLines - 1)],
            ['offset' => ParameterType::INTEGER],
        );

        if (\is_string($oldestKept)) {
            // lines sharing its timestamp stay, so a few more than the maximum can remain
            $this->deleteOlderThan(new \DateTimeImmutable($oldestKept, new \DateTimeZone('UTC')));
        }
    }

    private function deleteOlderThan(\DateTimeInterface $before): void
    {
        $before = \DateTimeImmutable::createFromInterface($before)->setTimezone(new \DateTimeZone('UTC'));

        do {
            $deleted = (int) $this->connection->executeStatement(
                'DELETE FROM `swag_paypal_log` WHERE `created_at` < :before LIMIT :batchSize',
                [
                    'before' => $before->format(Defaults::STORAGE_DATE_TIME_FORMAT),
                    'batchSize' => $this->batchSize,
                ],
                ['batchSize' => ParameterType::INTEGER],
            );
        } while ($deleted > 0 && $deleted >= $this->batchSize);
    }
}
