<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Diagnostics\Webhook\Recording;

use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Shopware\Core\Framework\Adapter\Storage\AbstractKeyValueStorage;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Util\Hasher;
use Swag\PayPal\Diagnostics\Webhook\TestWebhook;
use Swag\PayPal\Util\Log\Log;
use Swag\PayPal\Util\Log\LogCode;

/**
 * Keyed by the execute token, as Sales Channels without own webhook settings use the inherited one.
 * The test webhook is kept apart from the last webhook, which any webhook arriving in between replaces.
 *
 * @internal
 */
#[Package('checkout')]
class WebhookStorage
{
    public const KEY_PREFIX = 'swag_paypal.webhook.';

    public const TEST_KEY_PREFIX = 'swag_paypal.webhook_test.';

    private const PENDING_KEY_PREFIX = self::TEST_KEY_PREFIX . 'pending.';

    private const ARRIVAL_KEY_PREFIX = self::TEST_KEY_PREFIX . 'arrival.';

    public function __construct(
        private readonly AbstractKeyValueStorage $keyValueStorage,
        private readonly ClockInterface $clock,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Never throws, recording must not break the answer to PayPal
     */
    public function record(string $executeToken, string $eventType, WebhookOutcome $outcome, string $eventId = ''): void
    {
        try {
            $now = $this->clock->now();
            // the missed events are searched from the last real event on, a test would hide them
            if ($this->recordArrival($executeToken, $eventId, $now)) {
                return;
            }

            $this->keyValueStorage->set($this->getKey(self::KEY_PREFIX, $executeToken), [
                'at' => $now->format(\DateTimeInterface::ATOM),
                'eventType' => $eventType,
                'outcome' => $outcome->value,
                'eventId' => $eventId,
            ]);
        } catch (\Throwable $e) {
            $this->logger->warning('Could not record the webhook event {webhookEventType}, the diagnostics don\'t show it', Log::context(
                code: LogCode::DIAGNOSTICS_WEBHOOK_RECORDING_FAILED,
                exception: $e,
                webhookEventId: $eventId,
                webhookEventType: $eventType,
            ));
        }
    }

    public function getLast(string $executeToken): ?LastWebhook
    {
        $value = $this->read($this->getKey(self::KEY_PREFIX, $executeToken));

        if (!\is_string($value['at'] ?? null) || !\is_string($value['eventType'] ?? null) || !\is_string($value['outcome'] ?? null) || !\is_string($value['eventId'] ?? null)) {
            return null;
        }

        $at = \DateTimeImmutable::createFromFormat(\DateTimeInterface::ATOM, $value['at']);
        $outcome = WebhookOutcome::tryFrom($value['outcome']);
        if ($at === false || $outcome === null) {
            return null;
        }

        return new LastWebhook($at, $value['eventType'], $outcome, $value['eventId']);
    }

    public function expectTest(string $executeToken, TestWebhook $test): void
    {
        $this->keyValueStorage->set($this->getKey(self::PENDING_KEY_PREFIX, $executeToken), [
            'eventId' => $test->eventId,
            'sentAt' => $test->sentAt->format(\DateTimeInterface::ATOM),
        ]);
        $this->keyValueStorage->remove($this->getKey(self::ARRIVAL_KEY_PREFIX, $executeToken));

        // it may have arrived before the test was stored; the stored time has whole seconds, the sending time doesn't
        $last = $this->getLast($executeToken);
        if ($last !== null && $last->eventId === $test->eventId && $last->at->getTimestamp() >= $test->sentAt->getTimestamp()) {
            $this->recordArrival($executeToken, $test->eventId, $last->at);
        }
    }

    /**
     * Test events share one ID, so only an arrival since sending counts.
     */
    public function hasTestArrived(string $executeToken): bool
    {
        $pending = $this->getPending($executeToken);
        $arrival = $this->read($this->getKey(self::ARRIVAL_KEY_PREFIX, $executeToken));
        $arrivedAt = $this->readDate($arrival, 'at');

        return $pending !== null
            && ($arrival['eventId'] ?? null) === $pending->eventId
            && $arrivedAt !== null && $arrivedAt >= $pending->sentAt;
    }

    /**
     * Never throws, recording must not break the answer to PayPal
     *
     * @return bool whether the event is the pending test
     */
    private function recordArrival(string $executeToken, string $eventId, \DateTimeImmutable $at): bool
    {
        try {
            if ($this->getPending($executeToken)?->eventId !== $eventId) {
                return false;
            }

            $this->keyValueStorage->set($this->getKey(self::ARRIVAL_KEY_PREFIX, $executeToken), ['eventId' => $eventId, 'at' => $at->format(\DateTimeInterface::ATOM)]);

            return true;
        } catch (\Throwable $e) {
            $this->logger->warning('Could not record the arrival of the test webhook event {webhookEventId}, the diagnostics show it as missing', Log::context(
                code: LogCode::DIAGNOSTICS_WEBHOOK_TEST_RECORDING_FAILED,
                exception: $e,
                webhookEventId: $eventId,
            ));

            return false;
        }
    }

    private function getPending(string $executeToken): ?TestWebhook
    {
        $pending = $this->read($this->getKey(self::PENDING_KEY_PREFIX, $executeToken));
        $sentAt = $this->readDate($pending, 'sentAt');

        return \is_string($pending['eventId'] ?? null) && $sentAt !== null ? new TestWebhook($pending['eventId'], $sentAt) : null;
    }

    /**
     * @param array<string, mixed> $value
     */
    private function readDate(array $value, string $key): ?\DateTimeImmutable
    {
        $date = \is_string($value[$key] ?? null) ? \DateTimeImmutable::createFromFormat(\DateTimeInterface::ATOM, $value[$key]) : false;

        return $date === false ? null : $date;
    }

    /**
     * @return array<string, mixed>
     */
    private function read(string $key): array
    {
        $value = $this->keyValueStorage->get($key);
        // The MySQL storage returns arrays JSON encoded
        if (\is_string($value)) {
            $value = \json_decode($value, true);
        }

        return \is_array($value) ? $value : [];
    }

    /**
     * The token authorizes webhooks, so it isn't stored
     */
    private function getKey(string $prefix, string $executeToken): string
    {
        return $prefix . Hasher::hash($executeToken);
    }
}
