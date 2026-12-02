<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Diagnostics\Webhook\Recording;

use Monolog\Level;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Shopware\Core\Framework\Adapter\Storage\AbstractKeyValueStorage;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Util\Hasher;
use Shopware\Core\Test\Stub\Framework\Adapter\Storage\ArrayKeyValueStorage;
use Swag\PayPal\Diagnostics\Webhook\Recording\LastWebhook;
use Swag\PayPal\Diagnostics\Webhook\Recording\WebhookOutcome;
use Swag\PayPal\Diagnostics\Webhook\Recording\WebhookStorage;
use Swag\PayPal\Diagnostics\Webhook\TestWebhook;
use Swag\PayPal\Test\Helper\PayPalLogTrait;
use Swag\PayPal\Util\Log\Log;
use Swag\PayPal\Util\Log\LogCode;
use Symfony\Component\Clock\MockClock;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(WebhookStorage::class)]
#[CoversClass(LastWebhook::class)]
class WebhookStorageTest extends TestCase
{
    use PayPalLogTrait;

    private const TOKEN = 'a1b2c3d4e5f60718293a4b5c6d7e8f90';

    private const SENT_AT = '2026-11-12T10:00:00+00:00';

    public function testKeepsTheLastWebhookPerToken(): void
    {
        $clock = new MockClock('2026-11-12 10:00:00', 'UTC');
        $storage = self::createStorage(new ArrayKeyValueStorage(), $clock, new NullLogger());

        $storage->record(self::TOKEN, 'PAYMENT.CAPTURE.COMPLETED', WebhookOutcome::Handled);
        $clock->modify('+1 hour');
        $storage->record(self::TOKEN, 'PAYMENT.CAPTURE.REFUNDED', WebhookOutcome::UnknownTransaction);

        static::assertEquals(
            new LastWebhook(new \DateTimeImmutable('2026-11-12T11:00:00+00:00'), 'PAYMENT.CAPTURE.REFUNDED', WebhookOutcome::UnknownTransaction, ''),
            $storage->getLast(self::TOKEN),
        );
        static::assertNull($storage->getLast('ffffffffffffffffffffffffffffffff'));
    }

    public function testKeepsTheEventsId(): void
    {
        $storage = self::createStorage(new ArrayKeyValueStorage(), new MockClock('2026-11-12 10:00:00', 'UTC'), new NullLogger());

        $storage->record(self::TOKEN, 'PAYMENT.CAPTURE.COMPLETED', WebhookOutcome::Handled, 'WH-123');

        $lastWebhook = $storage->getLast(self::TOKEN);
        static::assertSame('WH-123', $lastWebhook?->eventId);
    }

    public function testDoesNotStoreTheToken(): void
    {
        $keyValueStorage = new ArrayKeyValueStorage();

        self::createStorage($keyValueStorage, new MockClock(), new NullLogger())->record(self::TOKEN, 'PAYMENT.CAPTURE.COMPLETED', WebhookOutcome::Handled);

        static::assertTrue($keyValueStorage->has(WebhookStorage::KEY_PREFIX . Hasher::hash(self::TOKEN)));
        static::assertFalse($keyValueStorage->has(WebhookStorage::KEY_PREFIX . self::TOKEN));
    }

    public function testReadsTheJsonTheMySqlStorageReturns(): void
    {
        $keyValueStorage = new ArrayKeyValueStorage([
            WebhookStorage::KEY_PREFIX . Hasher::hash(self::TOKEN) => '{"at":"2026-11-12T10:00:00+00:00","eventType":"PAYMENT.CAPTURE.COMPLETED","outcome":"failed","eventId":"WH-1"}',
        ]);

        $lastWebhook = self::createStorage($keyValueStorage, new MockClock(), new NullLogger())->getLast(self::TOKEN);

        static::assertEquals(new LastWebhook(new \DateTimeImmutable('2026-11-12T10:00:00+00:00'), 'PAYMENT.CAPTURE.COMPLETED', WebhookOutcome::Failed, 'WH-1'), $lastWebhook);
    }

    #[DataProvider('invalidValueProvider')]
    public function testIgnoresInvalidValues(mixed $value): void
    {
        $keyValueStorage = new ArrayKeyValueStorage([WebhookStorage::KEY_PREFIX . Hasher::hash(self::TOKEN) => $value]);

        static::assertNull(self::createStorage($keyValueStorage, new MockClock(), new NullLogger())->getLast(self::TOKEN));
    }

    public static function invalidValueProvider(): \Generator
    {
        yield 'no JSON' => ['handled'];
        yield 'unknown outcome' => ['{"at":"2026-11-12T10:00:00+00:00","eventType":"X","outcome":"lost","eventId":"WH-1"}'];
        yield 'invalid date' => ['{"at":"yesterday","eventType":"X","outcome":"handled","eventId":"WH-1"}'];
        yield 'missing event type' => [['at' => '2026-11-12T10:00:00+00:00', 'outcome' => 'handled', 'eventId' => 'WH-1']];
        yield 'missing event ID' => [['at' => '2026-11-12T10:00:00+00:00', 'eventType' => 'X', 'outcome' => 'handled']];
    }

    public function testRecordingNeverBreaksTheWebhook(): void
    {
        $keyValueStorage = $this->createMock(AbstractKeyValueStorage::class);
        $keyValueStorage->method('set')->willThrowException(new \RuntimeException('Database is gone'));

        self::createStorage($keyValueStorage, new MockClock(), $this->createPayPalLogger())->record(self::TOKEN, 'PAYMENT.CAPTURE.COMPLETED', WebhookOutcome::Handled, 'WH-1');

        $record = $this->assertPayPalLogged(
            LogCode::DIAGNOSTICS_WEBHOOK_RECORDING_FAILED,
            Level::Warning,
            [Log::WEBHOOK_EVENT_TYPE => 'PAYMENT.CAPTURE.COMPLETED', Log::WEBHOOK_EVENT_ID => 'WH-1'],
            'Could not record the webhook event {webhookEventType}, the diagnostics don\'t show it',
        );
        static::assertSame('Database is gone', $record->context[Log::EXCEPTION]['message'] ?? null);
    }

    public function testRecordsTheArrivalOfTheTestWebhook(): void
    {
        $clock = new MockClock(self::SENT_AT);
        $storage = self::createStorage(new ArrayKeyValueStorage(), $clock, new NullLogger());
        $storage->expectTest(self::TOKEN, new TestWebhook('WH-TEST', $clock->now()));

        $storage->record(self::TOKEN, 'PAYMENT.CAPTURE.COMPLETED', WebhookOutcome::Handled, 'WH-OTHER');
        static::assertFalse($storage->hasTestArrived(self::TOKEN));

        $clock->sleep(1);
        $storage->record(self::TOKEN, 'CHECKOUT.ORDER.APPROVED', WebhookOutcome::Handled, 'WH-TEST');
        static::assertTrue($storage->hasTestArrived(self::TOKEN));
        static::assertFalse($storage->hasTestArrived('ffffffffffffffffffffffffffffffff'));
        static::assertSame('WH-OTHER', $storage->getLast(self::TOKEN)?->eventId);
    }

    public function testATestWebhookWithoutAPendingTestIsTheLastWebhook(): void
    {
        $storage = self::createStorage(new ArrayKeyValueStorage(), new MockClock(self::SENT_AT), new NullLogger());

        $storage->record(self::TOKEN, 'CHECKOUT.ORDER.APPROVED', WebhookOutcome::Handled, 'WH-TEST');

        static::assertSame('WH-TEST', $storage->getLast(self::TOKEN)?->eventId);
        static::assertFalse($storage->hasTestArrived(self::TOKEN));
    }

    public function testAnArrivalBeforeSendingIsNoArrival(): void
    {
        $keyValueStorage = new ArrayKeyValueStorage();
        $clock = new MockClock('2026-11-12 10:00:05', 'UTC');
        $storage = self::createStorage($keyValueStorage, $clock, new NullLogger());
        $storage->expectTest(self::TOKEN, new TestWebhook('WH-TEST', new \DateTimeImmutable(self::SENT_AT)));
        $storage->record(self::TOKEN, 'CHECKOUT.ORDER.APPROVED', WebhookOutcome::Handled, 'WH-TEST');
        static::assertTrue($storage->hasTestArrived(self::TOKEN));

        // a new test with the same event ID starts without the arrival of the old one
        $storage->expectTest(self::TOKEN, new TestWebhook('WH-TEST', new \DateTimeImmutable('2026-11-12T11:00:00+00:00')));
        static::assertFalse($storage->hasTestArrived(self::TOKEN));

        self::createStorage($keyValueStorage, new MockClock('2026-11-12 10:30:00', 'UTC'), new NullLogger())
            ->record(self::TOKEN, 'CHECKOUT.ORDER.APPROVED', WebhookOutcome::Handled, 'WH-TEST');
        static::assertFalse($storage->hasTestArrived(self::TOKEN));
    }

    public function testATestWebhookThatArrivedBeforeTheTestWasStoredCounts(): void
    {
        $storage = self::createStorage(new ArrayKeyValueStorage(), new MockClock('2026-11-12 10:00:05', 'UTC'), new NullLogger());
        $storage->record(self::TOKEN, 'CHECKOUT.ORDER.APPROVED', WebhookOutcome::Handled, 'WH-TEST');

        $storage->expectTest(self::TOKEN, new TestWebhook('WH-TEST', new \DateTimeImmutable(self::SENT_AT)));

        static::assertTrue($storage->hasTestArrived(self::TOKEN));
    }

    public function testATestWebhookArrivingInTheSecondOfSendingCounts(): void
    {
        $storage = self::createStorage(new ArrayKeyValueStorage(), new MockClock('2026-11-12 10:00:00.700', 'UTC'), new NullLogger());
        $storage->record(self::TOKEN, 'CHECKOUT.ORDER.APPROVED', WebhookOutcome::Handled, 'WH-TEST');

        $storage->expectTest(self::TOKEN, new TestWebhook('WH-TEST', new \DateTimeImmutable('2026-11-12T10:00:00.400+00:00')));

        static::assertTrue($storage->hasTestArrived(self::TOKEN));
    }

    public function testAWebhookFromBeforeTheTestIsNoArrival(): void
    {
        $storage = self::createStorage(new ArrayKeyValueStorage(), new MockClock(self::SENT_AT), new NullLogger());
        $storage->record(self::TOKEN, 'CHECKOUT.ORDER.APPROVED', WebhookOutcome::Handled, 'WH-TEST');

        $storage->expectTest(self::TOKEN, new TestWebhook('WH-TEST', new \DateTimeImmutable('2026-11-12T10:00:01+00:00')));

        static::assertFalse($storage->hasTestArrived(self::TOKEN));
    }

    public function testReadsTheTestJsonTheMySqlStorageReturns(): void
    {
        $keyValueStorage = new ArrayKeyValueStorage();
        $storage = self::createStorage($keyValueStorage, new MockClock('2026-11-12 10:00:05', 'UTC'), new NullLogger());
        $storage->expectTest(self::TOKEN, new TestWebhook('WH-TEST', new \DateTimeImmutable(self::SENT_AT)));
        $storage->record(self::TOKEN, 'CHECKOUT.ORDER.APPROVED', WebhookOutcome::Handled, 'WH-TEST');

        $encoded = new ArrayKeyValueStorage();
        foreach (['pending.', 'arrival.'] as $kind) {
            $key = WebhookStorage::TEST_KEY_PREFIX . $kind . Hasher::hash(self::TOKEN);
            $encoded->set($key, \json_encode($keyValueStorage->get($key), \JSON_THROW_ON_ERROR));
        }

        static::assertTrue(self::createStorage($encoded, new MockClock(), new NullLogger())->hasTestArrived(self::TOKEN));
    }

    public function testDoesNotStoreTheTokenOfATest(): void
    {
        $keyValueStorage = new ArrayKeyValueStorage();

        self::createStorage($keyValueStorage, new MockClock(), new NullLogger())->expectTest(self::TOKEN, new TestWebhook('WH-TEST', new \DateTimeImmutable(self::SENT_AT)));

        static::assertTrue($keyValueStorage->has(WebhookStorage::TEST_KEY_PREFIX . 'pending.' . Hasher::hash(self::TOKEN)));
        static::assertFalse($keyValueStorage->has(WebhookStorage::TEST_KEY_PREFIX . 'pending.' . self::TOKEN));
    }

    public function testRecordingTheTestArrivalNeverBreaksTheWebhook(): void
    {
        $keyValueStorage = $this->createMock(AbstractKeyValueStorage::class);
        $keyValueStorage->method('get')->willThrowException(new \RuntimeException('Database is gone'));

        self::createStorage($keyValueStorage, new MockClock(), $this->createPayPalLogger())->record(self::TOKEN, 'CHECKOUT.ORDER.APPROVED', WebhookOutcome::Handled, 'WH-TEST');

        $record = $this->assertPayPalLogged(
            LogCode::DIAGNOSTICS_WEBHOOK_TEST_RECORDING_FAILED,
            Level::Warning,
            [Log::WEBHOOK_EVENT_ID => 'WH-TEST'],
            'Could not record the arrival of the test webhook event {webhookEventId}, the diagnostics show it as missing',
        );
        static::assertSame('Database is gone', $record->context[Log::EXCEPTION]['message'] ?? null);
    }

    private static function createStorage(AbstractKeyValueStorage $keyValueStorage, ClockInterface $clock, LoggerInterface $logger): WebhookStorage
    {
        return new WebhookStorage($keyValueStorage, $clock, $logger);
    }
}
