<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Unit\Diagnostics\ExpressCallback\Recording;

use Monolog\Level;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Shopware\Core\Framework\Adapter\Storage\AbstractKeyValueStorage;
use Shopware\Core\Framework\Log\Package;
use Swag\PayPal\Diagnostics\ExpressCallback\Recording\ExpressCallbackStorage;
use Swag\PayPal\Diagnostics\ExpressCallback\Recording\LastCallback;
use Swag\PayPal\Test\Mock\KeyValueStorageMock;
use Swag\PayPal\Test\Unit\Util\Log\Stub\PayPalLogRecorder;
use Swag\PayPal\Util\Log\Log;
use Swag\PayPal\Util\Log\LogCode;
use Symfony\Component\Clock\MockClock;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(ExpressCallbackStorage::class)]
#[CoversClass(LastCallback::class)]
class ExpressCallbackStorageTest extends TestCase
{
    private const SALES_CHANNEL_ID = '98432def39fc4624b33213a56b8c944d';

    private PayPalLogRecorder $payPalLogs;

    protected function setUp(): void
    {
        $this->payPalLogs = new PayPalLogRecorder();
    }

    public function testKeepsTheLastCallbackPerSalesChannel(): void
    {
        $clock = new MockClock('2026-11-12 10:00:00', 'UTC');
        $storage = new ExpressCallbackStorage(new KeyValueStorageMock(), $clock, new NullLogger());

        $storage->recordCallback(self::SALES_CHANNEL_ID, 'https://shop.example');
        $clock->modify('+1 hour');
        $storage->recordCallback(self::SALES_CHANNEL_ID, 'http://shop.example:8080');

        static::assertEquals(
            new LastCallback(new \DateTimeImmutable('2026-11-12T11:00:00+00:00'), 'http://shop.example:8080'),
            $storage->getLastCallback(self::SALES_CHANNEL_ID),
        );
        static::assertNull($storage->getLastCallback('0188da1fd6ee4a7f8e7d8a6eb2cbd2c1'));
    }

    public function testReadsTheCallbackJsonTheMySqlStorageReturns(): void
    {
        $keyValueStorage = new KeyValueStorageMock([
            ExpressCallbackStorage::KEY_PREFIX . self::SALES_CHANNEL_ID => '{"at":"2026-11-12T10:00:00+00:00","origin":"https://shop.example"}',
        ]);

        $lastCallback = (new ExpressCallbackStorage($keyValueStorage, new MockClock(), new NullLogger()))->getLastCallback(self::SALES_CHANNEL_ID);

        static::assertEquals(new LastCallback(new \DateTimeImmutable('2026-11-12T10:00:00+00:00'), 'https://shop.example'), $lastCallback);
    }

    #[DataProvider('invalidCallbackProvider')]
    public function testIgnoresInvalidCallbackValues(mixed $value): void
    {
        $keyValueStorage = new KeyValueStorageMock([ExpressCallbackStorage::KEY_PREFIX . self::SALES_CHANNEL_ID => $value]);

        static::assertNull((new ExpressCallbackStorage($keyValueStorage, new MockClock(), new NullLogger()))->getLastCallback(self::SALES_CHANNEL_ID));
    }

    public static function invalidCallbackProvider(): \Generator
    {
        yield 'no JSON' => ['answered'];
        yield 'invalid date' => ['{"at":"yesterday","origin":"https://shop.example"}'];
        yield 'missing origin' => [['at' => '2026-11-12T10:00:00+00:00']];
    }

    public function testRecordingNeverBreaksTheCallback(): void
    {
        $keyValueStorage = $this->createMock(AbstractKeyValueStorage::class);
        $keyValueStorage->method('set')->willThrowException(new \RuntimeException('Database is gone'));

        (new ExpressCallbackStorage($keyValueStorage, new MockClock(), $this->payPalLogs->createLogger()))->recordCallback(self::SALES_CHANNEL_ID, 'https://shop.example');

        $record = $this->payPalLogs->assertLogged(
            LogCode::DIAGNOSTICS_CALLBACK_RECORDING_FAILED,
            Level::Warning,
            [Log::SALES_CHANNEL_ID => self::SALES_CHANNEL_ID],
            'Could not record the shipping callback, the diagnostics don\'t show it',
        );
        static::assertSame('Database is gone', $record->context[Log::EXCEPTION]['message'] ?? null);
    }
}
