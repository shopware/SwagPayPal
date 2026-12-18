<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Unit\Util\Log\Stub;

use Monolog\Handler\TestHandler;
use Monolog\Level;
use Monolog\Logger;
use Monolog\LogRecord;
use PHPUnit\Framework\Assert;
use Psr\Log\LoggerInterface;
use Shopware\Core\Framework\Log\Package;
use Swag\PayPal\Util\IntrospectionProcessor;
use Swag\PayPal\Util\Log\Log;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * @internal
 */
#[Package('checkout')]
final class PayPalLogRecorder
{
    private readonly TestHandler $handler;

    /**
     * @var list<Logger>
     */
    private array $recordedLoggers = [];

    public function __construct()
    {
        $this->handler = new class extends TestHandler {
            protected function write(LogRecord $record): void
            {
                \preg_match_all('/{([\w.]+)}/', $record->message, $placeholders);
                $unfilled = \array_values(\array_diff($placeholders[1], \array_keys($record->context)));
                Assert::assertSame([], $unfilled, \sprintf('Placeholders without a context value in "%s"', $record->message));

                parent::write($record);
            }
        };
    }

    /**
     * For services built in the test.
     */
    public function createLogger(): LoggerInterface
    {
        return new Logger('paypal', [$this->handler], [new IntrospectionProcessor(requestStack: new RequestStack())]);
    }

    /**
     * For services from the container, with every processor of their channel; call stopRecording() after the test.
     */
    public function recordFrom(Logger $logger): void
    {
        $logger->pushHandler($this->handler);
        $this->recordedLoggers[] = $logger;
    }

    public function stopRecording(): void
    {
        foreach ($this->recordedLoggers as $logger) {
            $logger->setHandlers(\array_values(\array_filter(
                $logger->getHandlers(),
                fn (object $handler): bool => $handler !== $this->handler,
            )));
        }

        $this->recordedLoggers = [];
    }

    /**
     * @return list<LogRecord>
     */
    public function getRecords(?string $code = null): array
    {
        return \array_values(\array_filter(
            $this->handler->getRecords(),
            static fn (LogRecord $record): bool => $code === null || ($record->context[Log::CODE] ?? null) === $code,
        ));
    }

    /**
     * @return list<array<array-key, mixed>>
     */
    public function getContexts(string $code): array
    {
        return \array_map(static fn (LogRecord $record): array => $record->context, $this->getRecords($code));
    }

    /**
     * Asserts exactly one line with the code and level, compares only the given context keys.
     *
     * @param array<string, mixed> $context
     */
    public function assertLogged(?string $code, Level $level, array $context = [], ?string $message = null): LogRecord
    {
        $records = \array_values(\array_filter(
            $this->handler->getRecords(),
            static fn (LogRecord $record): bool => ($record->context[Log::CODE] ?? null) === $code && $record->level === $level,
        ));
        Assert::assertCount(1, $records, \sprintf('Expected one %s line with code "%s"', $level->getName(), $code ?? 'none'));

        $record = $records[0];
        if ($message !== null) {
            Assert::assertSame($message, $record->message);
        }

        foreach ($context as $key => $value) {
            Assert::assertArrayHasKey($key, $record->context);
            Assert::assertSame($value, $record->context[$key], \sprintf('Context key "%s"', $key));
        }

        return $record;
    }

    public function assertNotLogged(string $code): void
    {
        Assert::assertSame([], $this->getRecords($code), \sprintf('Unexpected line with code "%s"', $code));
    }
}
