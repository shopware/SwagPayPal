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
use Swag\PayPal\Diagnostics\ExpressCallback\Recording\CallbackRoute;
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
#[CoversClass(CallbackRoute::class)]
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
        $storage->recordCallback(self::SALES_CHANNEL_ID, CallbackOutcome::Rejected, 'http://shop.example:8080', 'country_error');

        static::assertEquals(
            new LastCallback(new \DateTimeImmutable('2026-11-12T11:00:00+00:00'), CallbackOutcome::Rejected, 'http://shop.example:8080', 'country_error'),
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
    public function testRecordsTheBaseUrlPerSalesChannel(CallbackRoute $route, string $callbackUrl, string $baseUrl): void
    {
        $storage = new ExpressCallbackStorage(new KeyValueStorageMock(), new MockClock(), new NullLogger());

        $storage->recordUrl(self::SALES_CHANNEL_ID, $route, $callbackUrl);

        static::assertSame($baseUrl, $storage->getUrl(self::SALES_CHANNEL_ID, $route));
        static::assertNull($storage->getUrl('0188da1fd6ee4a7f8e7d8a6eb2cbd2c1', $route));
        static::assertNull($storage->getUrl(self::SALES_CHANNEL_ID, $route === CallbackRoute::StoreApi ? CallbackRoute::Storefront : CallbackRoute::StoreApi));
    }

    public static function callbackUrlProvider(): \Generator
    {
        $storeApi = CallbackRoute::StoreApi;
        $storefront = CallbackRoute::Storefront;
        $storeApiPath = '/store-api/paypal/express/shipping-callback/' . self::SALES_CHANNEL_ID . '/f6a2f1c4b5d34e0a9a1f2b3c4d5e6f70';
        $storefrontPath = '/paypal/express/shipping-callback/' . self::SALES_CHANNEL_ID . '/f6a2f1c4b5d34e0a9a1f2b3c4d5e6f70';

        yield 'Store API host' => [$storeApi, 'https://api.shop.example' . $storeApiPath, 'https://api.shop.example'];
        yield 'Store API port' => [$storeApi, 'https://api.shop.example:8443' . $storeApiPath, 'https://api.shop.example:8443'];
        yield 'Store API base path' => [$storeApi, 'https://shop.example/shop' . $storeApiPath, 'https://shop.example/shop'];
        yield 'Store API base path with a store-api segment' => [$storeApi, 'https://shop.example/store-api/proxy' . $storeApiPath, 'https://shop.example/store-api/proxy'];
        yield 'Storefront host' => [$storefront, 'http://shop.example' . $storefrontPath, 'http://shop.example'];
        yield 'Storefront language path' => [$storefront, 'https://shop.example/en' . $storefrontPath, 'https://shop.example/en'];
    }

    public function testNeverStoresTheToken(): void
    {
        $keyValueStorage = new KeyValueStorageMock();
        $token = 'f6a2f1c4b5d34e0a9a1f2b3c4d5e6f70';

        (new ExpressCallbackStorage($keyValueStorage, new MockClock(), new NullLogger()))->recordUrl(
            self::SALES_CHANNEL_ID,
            CallbackRoute::StoreApi,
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
        $storage->recordUrl(self::SALES_CHANNEL_ID, CallbackRoute::StoreApi, 'https://api.shop.example/store-api/paypal/express/shipping-callback/a/b');
        $storage->recordUrl(self::SALES_CHANNEL_ID, CallbackRoute::StoreApi, 'https://other.shop.example/store-api/paypal/express/shipping-callback/a/b');
    }

    public function testRecordsNothingWithoutTheRoutePath(): void
    {
        $keyValueStorage = new KeyValueStorageMock();
        $storage = new ExpressCallbackStorage($keyValueStorage, new MockClock(), new NullLogger());

        $storage->recordUrl(self::SALES_CHANNEL_ID, CallbackRoute::StoreApi, 'https://shop.example/paypal/express/shipping-callback/a/b');
        $storage->recordUrl(self::SALES_CHANNEL_ID, CallbackRoute::Storefront, 'https://shop.example/checkout');

        static::assertFalse($keyValueStorage->has(ExpressCallbackStorage::KEY_PREFIX . 'store_api_url.' . self::SALES_CHANNEL_ID));
        static::assertFalse($keyValueStorage->has(ExpressCallbackStorage::KEY_PREFIX . 'storefront_url.' . self::SALES_CHANNEL_ID));
    }

    #[DataProvider('invalidUrlProvider')]
    public function testIgnoresInvalidUrls(mixed $value): void
    {
        $keyValueStorage = new KeyValueStorageMock([ExpressCallbackStorage::KEY_PREFIX . 'store_api_url.' . self::SALES_CHANNEL_ID => $value]);

        static::assertNull((new ExpressCallbackStorage($keyValueStorage, new MockClock(), new NullLogger()))->getUrl(self::SALES_CHANNEL_ID, CallbackRoute::StoreApi));
    }

    public static function invalidUrlProvider(): \Generator
    {
        yield 'empty' => [''];
        yield 'no string' => [['https://api.shop.example']];
    }

    public function testRecordingNeverBreaksTheOrderCreation(): void
    {
        $keyValueStorage = $this->createMock(AbstractKeyValueStorage::class);
        $keyValueStorage->method('set')->willThrowException(new \RuntimeException('Database is gone'));

        (new ExpressCallbackStorage($keyValueStorage, new MockClock(), $this->createPayPalLogger()))->recordUrl(
            self::SALES_CHANNEL_ID,
            CallbackRoute::StoreApi,
            'https://api.shop.example/store-api/paypal/express/shipping-callback/a/b',
        );

        $record = $this->assertPayPalLogged(
            LogCode::DIAGNOSTICS_STORE_API_URL_RECORDING_FAILED,
            Level::Warning,
            [Log::SALES_CHANNEL_ID => self::SALES_CHANNEL_ID],
            'Could not record the callback URL, the diagnostics can\'t test the shipping callback of the Sales Channel',
        );
        static::assertSame('Database is gone', $record->context[Log::EXCEPTION]['message'] ?? null);
    }
}
