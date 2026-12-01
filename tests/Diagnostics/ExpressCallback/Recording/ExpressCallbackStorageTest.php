<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Diagnostics\ExpressCallback\Recording;

use Monolog\Level;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Shopware\Core\Framework\Adapter\Storage\AbstractKeyValueStorage;
use Shopware\Core\Framework\Log\Package;
use Swag\PayPal\Diagnostics\ExpressCallback\Recording\CallbackOutcome;
use Swag\PayPal\Diagnostics\ExpressCallback\Recording\CallbackRejectionReason;
use Swag\PayPal\Diagnostics\ExpressCallback\Recording\ExpressCallbackStorage;
use Swag\PayPal\Diagnostics\ExpressCallback\Recording\LastCallback;
use Swag\PayPal\Test\Helper\PayPalLogTrait;
use Swag\PayPal\Test\Mock\KeyValueStorageMock;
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
    use PayPalLogTrait;

    private const SALES_CHANNEL_ID = '98432def39fc4624b33213a56b8c944d';

    public function testKeepsTheLastCallbackPerSalesChannel(): void
    {
        $clock = new MockClock('2026-11-12 10:00:00', 'UTC');
        $storage = new ExpressCallbackStorage(new KeyValueStorageMock(), $clock, new NullLogger());

        $storage->recordCallback(self::SALES_CHANNEL_ID, CallbackOutcome::Answered, 'https://shop.example');
        $clock->modify('+1 hour');
        $storage->recordCallback(self::SALES_CHANNEL_ID, CallbackOutcome::Rejected, 'http://shop.example:8080', CallbackRejectionReason::CountryError);

        static::assertEquals(
            new LastCallback(new \DateTimeImmutable('2026-11-12T11:00:00+00:00'), CallbackOutcome::Rejected, 'http://shop.example:8080', CallbackRejectionReason::CountryError),
            $storage->getLastCallback(self::SALES_CHANNEL_ID),
        );
        static::assertNull($storage->getLastCallback('0188da1fd6ee4a7f8e7d8a6eb2cbd2c1'));
    }

    public function testReadsTheCallbackJsonTheMySqlStorageReturns(): void
    {
        $keyValueStorage = new KeyValueStorageMock([
            ExpressCallbackStorage::KEY_PREFIX . self::SALES_CHANNEL_ID => '{"at":"2026-11-12T10:00:00+00:00","outcome":"failed","origin":"https://shop.example","reason":null}',
        ]);

        $lastCallback = (new ExpressCallbackStorage($keyValueStorage, new MockClock(), new NullLogger()))->getLastCallback(self::SALES_CHANNEL_ID);

        static::assertEquals(new LastCallback(new \DateTimeImmutable('2026-11-12T10:00:00+00:00'), CallbackOutcome::Failed, 'https://shop.example'), $lastCallback);
    }

    public function testIgnoresAnUnknownRejectionReason(): void
    {
        $keyValueStorage = new KeyValueStorageMock([
            ExpressCallbackStorage::KEY_PREFIX . self::SALES_CHANNEL_ID => '{"at":"2026-11-12T10:00:00+00:00","outcome":"rejected","origin":"https://shop.example","reason":"lost"}',
        ]);

        $lastCallback = (new ExpressCallbackStorage($keyValueStorage, new MockClock(), new NullLogger()))->getLastCallback(self::SALES_CHANNEL_ID);

        static::assertSame(CallbackOutcome::Rejected, $lastCallback?->outcome);
        static::assertNull($lastCallback->reason);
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
        yield 'unknown outcome' => ['{"at":"2026-11-12T10:00:00+00:00","outcome":"lost","origin":"https://shop.example"}'];
        yield 'invalid date' => ['{"at":"yesterday","outcome":"answered","origin":"https://shop.example"}'];
        yield 'missing outcome' => [['at' => '2026-11-12T10:00:00+00:00', 'origin' => 'https://shop.example']];
        yield 'missing origin' => [['at' => '2026-11-12T10:00:00+00:00', 'outcome' => 'answered']];
    }

    public function testRecordingNeverBreaksTheCallback(): void
    {
        $keyValueStorage = $this->createMock(AbstractKeyValueStorage::class);
        $keyValueStorage->method('set')->willThrowException(new \RuntimeException('Database is gone'));

        (new ExpressCallbackStorage($keyValueStorage, new MockClock(), $this->createPayPalLogger()))->recordCallback(self::SALES_CHANNEL_ID, CallbackOutcome::Answered, 'https://shop.example');

        $record = $this->assertPayPalLogged(
            LogCode::DIAGNOSTICS_CALLBACK_RECORDING_FAILED,
            Level::Warning,
            [Log::SALES_CHANNEL_ID => self::SALES_CHANNEL_ID],
            'Could not record the shipping callback, the diagnostics don\'t show it',
        );
        static::assertSame('Database is gone', $record->context[Log::EXCEPTION]['message'] ?? null);
    }

    #[DataProvider('callbackUrlProvider')]
    public function testRecordsTheBaseUrlPerSalesChannel(string $callbackUrl, string $baseUrl): void
    {
        $storage = new ExpressCallbackStorage(new KeyValueStorageMock(), new MockClock(), new NullLogger());

        $storage->recordStoreApiUrl(self::SALES_CHANNEL_ID, $callbackUrl);

        static::assertSame($baseUrl, $storage->getStoreApiUrl(self::SALES_CHANNEL_ID));
        static::assertNull($storage->getStoreApiUrl('0188da1fd6ee4a7f8e7d8a6eb2cbd2c1'));
    }

    public static function callbackUrlProvider(): \Generator
    {
        $path = '/store-api/paypal/express/shipping-callback/' . self::SALES_CHANNEL_ID . '/f6a2f1c4b5d34e0a9a1f2b3c4d5e6f70';

        yield 'host' => ['https://api.shop.example' . $path, 'https://api.shop.example'];
        yield 'port' => ['https://api.shop.example:8443' . $path, 'https://api.shop.example:8443'];
        yield 'base path' => ['https://shop.example/shop' . $path, 'https://shop.example/shop'];
        yield 'base path with a store-api segment' => ['https://shop.example/store-api/proxy' . $path, 'https://shop.example/store-api/proxy'];
    }

    public function testNeverStoresTheToken(): void
    {
        $keyValueStorage = new KeyValueStorageMock();
        $token = 'f6a2f1c4b5d34e0a9a1f2b3c4d5e6f70';

        (new ExpressCallbackStorage($keyValueStorage, new MockClock(), new NullLogger()))->recordStoreApiUrl(
            self::SALES_CHANNEL_ID,
            'https://api.shop.example/store-api/paypal/express/shipping-callback/' . self::SALES_CHANNEL_ID . '/' . $token,
        );

        static::assertStringNotContainsString($token, (string) \json_encode($keyValueStorage->get(ExpressCallbackStorage::KEY_PREFIX . 'store_api_url.' . self::SALES_CHANNEL_ID)));
    }

    public function testWritesOnlyWhenTheUrlChanged(): void
    {
        $keyValueStorage = $this->createMock(AbstractKeyValueStorage::class);
        $keyValueStorage->method('get')->willReturn('https://api.shop.example');
        $keyValueStorage->expects($this->once())->method('set')->with(ExpressCallbackStorage::KEY_PREFIX . 'store_api_url.' . self::SALES_CHANNEL_ID, 'https://other.shop.example');

        $storage = new ExpressCallbackStorage($keyValueStorage, new MockClock(), new NullLogger());
        $storage->recordStoreApiUrl(self::SALES_CHANNEL_ID, 'https://api.shop.example/store-api/paypal/express/shipping-callback/a/b');
        $storage->recordStoreApiUrl(self::SALES_CHANNEL_ID, 'https://other.shop.example/store-api/paypal/express/shipping-callback/a/b');
    }

    public function testRecordsNothingWithoutStoreApiPath(): void
    {
        $keyValueStorage = new KeyValueStorageMock();

        (new ExpressCallbackStorage($keyValueStorage, new MockClock(), new NullLogger()))->recordStoreApiUrl(self::SALES_CHANNEL_ID, 'https://shop.example/paypal/express/shipping-callback/a/b');

        static::assertFalse($keyValueStorage->has(ExpressCallbackStorage::KEY_PREFIX . 'store_api_url.' . self::SALES_CHANNEL_ID));
    }

    #[DataProvider('invalidStoreApiUrlProvider')]
    public function testIgnoresInvalidStoreApiUrls(mixed $value): void
    {
        $keyValueStorage = new KeyValueStorageMock([ExpressCallbackStorage::KEY_PREFIX . 'store_api_url.' . self::SALES_CHANNEL_ID => $value]);

        static::assertNull((new ExpressCallbackStorage($keyValueStorage, new MockClock(), new NullLogger()))->getStoreApiUrl(self::SALES_CHANNEL_ID));
    }

    public static function invalidStoreApiUrlProvider(): \Generator
    {
        yield 'empty' => [''];
        yield 'no string' => [['https://api.shop.example']];
    }

    public function testRecordingNeverBreaksTheOrderCreation(): void
    {
        $keyValueStorage = $this->createMock(AbstractKeyValueStorage::class);
        $keyValueStorage->method('set')->willThrowException(new \RuntimeException('Database is gone'));

        (new ExpressCallbackStorage($keyValueStorage, new MockClock(), $this->createPayPalLogger()))->recordStoreApiUrl(
            self::SALES_CHANNEL_ID,
            'https://api.shop.example/store-api/paypal/express/shipping-callback/a/b',
        );

        $record = $this->assertPayPalLogged(
            LogCode::DIAGNOSTICS_STORE_API_URL_RECORDING_FAILED,
            Level::Warning,
            [Log::SALES_CHANNEL_ID => self::SALES_CHANNEL_ID],
            'Could not record the Store API URL, the diagnostics can\'t test the shipping callback of the Sales Channel',
        );
        static::assertSame('Database is gone', $record->context[Log::EXCEPTION]['message'] ?? null);
    }
}
