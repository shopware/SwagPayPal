<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Unit\Util\Log\Stub;

use Monolog\Handler\NullHandler;
use Monolog\Level;
use Monolog\Logger;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\ExpectationFailedException;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Swag\PayPal\Util\Log\Log;
use Swag\PayPal\Util\Log\LogCode;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversNothing]
class PayPalLogRecorderTest extends TestCase
{
    public function testCreatedLoggerRecordsTheContextAsGiven(): void
    {
        $logs = new PayPalLogRecorder();

        $logs->createLogger()->info('Could not do it: {errorCode}', Log::context(code: LogCode::API_REQUEST_FAILED, exception: new \RuntimeException('message')));

        static::assertSame('RuntimeException', $logs->getContexts(LogCode::API_REQUEST_FAILED)[0][Log::ERROR_CODE] ?? null);
    }

    public function testAssertLoggedComparesOnlyTheGivenKeys(): void
    {
        $logs = new PayPalLogRecorder();
        $logs->createLogger()->warning('Something {orderNumber}', [Log::CODE => LogCode::API_REQUEST_FAILED, Log::ORDER_NUMBER => '10023', Log::ORDER_ID => 'id']);

        $record = $logs->assertLogged(LogCode::API_REQUEST_FAILED, Level::Warning, [Log::ORDER_NUMBER => '10023'], 'Something {orderNumber}');

        static::assertSame('id', $record->context[Log::ORDER_ID]);
        $logs->assertNotLogged('OTHER');
    }

    public function testAssertLoggedNeedsExactlyOneLine(): void
    {
        $logs = new PayPalLogRecorder();
        $logger = $logs->createLogger();
        $logger->info('First', [Log::CODE => LogCode::API_REQUEST_FAILED]);
        $logger->info('Second', [Log::CODE => LogCode::API_REQUEST_FAILED]);

        $this->expectException(AssertionFailedError::class);
        $logs->assertLogged(LogCode::API_REQUEST_FAILED, Level::Info);
    }

    public function testLinesWithoutCodeCanBeAsserted(): void
    {
        $logs = new PayPalLogRecorder();
        $logs->createLogger()->debug('Debug line');

        $logs->assertLogged(null, Level::Debug, message: 'Debug line');
    }

    public function testPlaceholdersWithoutValueFailAtTheLogCall(): void
    {
        $logger = (new PayPalLogRecorder())->createLogger();

        $this->expectExceptionObject(new ExpectationFailedException('Placeholders without a context value in "Could not pay order {orderNumber}"'));
        $logger->error('Could not pay order {orderNumber}', [Log::CODE => LogCode::API_REQUEST_FAILED]);
    }

    public function testRecordsAnotherLoggerUntilStopped(): void
    {
        $logs = new PayPalLogRecorder();
        $logger = new Logger('paypal', [new NullHandler()]);

        $logs->recordFrom($logger);
        $logger->notice('Recorded line', [Log::CODE => LogCode::API_REQUEST_FAILED]);
        $logs->stopRecording();
        $logger->notice('Line after stopping', [Log::CODE => LogCode::API_REQUEST_FAILED]);

        $logs->assertLogged(LogCode::API_REQUEST_FAILED, Level::Notice, message: 'Recorded line');
        static::assertCount(1, $logger->getHandlers());
    }
}
