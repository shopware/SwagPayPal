<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Diagnostics\ExpressCallback\Recording;

use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Shopware\Core\Framework\Adapter\Storage\AbstractKeyValueStorage;
use Shopware\Core\Framework\Log\Package;
use Swag\PayPal\Util\Log\Log;
use Swag\PayPal\Util\Log\LogCode;

/**
 * @internal
 */
#[Package('checkout')]
class ExpressCallbackStorage
{
    public const KEY_PREFIX = 'swag_paypal.express_callback.';

    // under the last callback's prefix, so uninstalling removes it
    private const STORE_API_URL_KEY_PREFIX = self::KEY_PREFIX . 'store_api_url.';

    private const STORE_API_PATH = '/store-api/';

    public function __construct(
        private readonly AbstractKeyValueStorage $keyValueStorage,
        private readonly ClockInterface $clock,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Never throws, recording must not break the callback
     */
    public function recordCallback(string $salesChannelId, CallbackOutcome $outcome, string $origin, ?CallbackRejectionReason $reason = null): void
    {
        try {
            $this->keyValueStorage->set(self::KEY_PREFIX . $salesChannelId, [
                'at' => $this->clock->now()->format(\DateTimeInterface::ATOM),
                'outcome' => $outcome->value,
                'origin' => $origin,
                'reason' => $reason?->value,
            ]);
        } catch (\Throwable $e) {
            $this->logger->warning('Could not record the shipping callback, the diagnostics don\'t show it', Log::context(
                code: LogCode::DIAGNOSTICS_CALLBACK_RECORDING_FAILED,
                exception: $e,
                salesChannelId: $salesChannelId,
            ));
        }
    }

    public function getLastCallback(string $salesChannelId): ?LastCallback
    {
        $value = $this->read(self::KEY_PREFIX . $salesChannelId);

        if (!\is_array($value) || !\is_string($value['at'] ?? null) || !\is_string($value['outcome'] ?? null) || !\is_string($value['origin'] ?? null)) {
            return null;
        }

        $at = \DateTimeImmutable::createFromFormat(\DateTimeInterface::ATOM, $value['at']);
        $outcome = CallbackOutcome::tryFrom($value['outcome']);
        if ($at === false || $outcome === null) {
            return null;
        }

        $reason = \is_string($value['reason'] ?? null) ? CallbackRejectionReason::tryFrom($value['reason']) : null;

        return new LastCallback($at, $outcome, $value['origin'], $reason);
    }

    /**
     * Never throws, recording must not break the order creation
     */
    public function recordStoreApiUrl(string $salesChannelId, string $callbackUrl): void
    {
        try {
            $position = \strrpos($callbackUrl, self::STORE_API_PATH);
            if ($position === false) {
                return;
            }

            // the last one, a base path may contain the segment too. The rest holds the customer's context token
            $baseUrl = \substr($callbackUrl, 0, $position);

            if ($this->getStoreApiUrl($salesChannelId) !== $baseUrl) {
                $this->keyValueStorage->set(self::STORE_API_URL_KEY_PREFIX . $salesChannelId, $baseUrl);
            }
        } catch (\Throwable $e) {
            $this->logger->warning('Could not record the Store API URL, the diagnostics can\'t test the shipping callback of the Sales Channel', Log::context(
                code: LogCode::DIAGNOSTICS_STORE_API_URL_RECORDING_FAILED,
                exception: $e,
                salesChannelId: $salesChannelId,
            ));
        }
    }

    public function getStoreApiUrl(string $salesChannelId): ?string
    {
        $value = $this->keyValueStorage->get(self::STORE_API_URL_KEY_PREFIX . $salesChannelId);

        return \is_string($value) && $value !== '' ? $value : null;
    }

    private function read(string $key): mixed
    {
        $value = $this->keyValueStorage->get($key);

        // The MySQL storage returns arrays JSON encoded
        return \is_string($value) ? \json_decode($value, true) : $value;
    }
}
