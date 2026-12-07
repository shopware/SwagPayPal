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
use Swag\PayPal\Diagnostics\Util\StoredValue;
use Swag\PayPal\Util\Log\Log;
use Swag\PayPal\Util\Log\LogCode;

/**
 * @internal
 */
#[Package('checkout')]
class ExpressCallbackStorage
{
    public const KEY_PREFIX = 'swag_paypal.express_callback.';

    public function __construct(
        private readonly AbstractKeyValueStorage $keyValueStorage,
        private readonly ClockInterface $clock,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Never throws, recording must not break the callback
     */
    public function recordCallback(string $salesChannelId, string $origin): void
    {
        try {
            $this->keyValueStorage->set(self::KEY_PREFIX . $salesChannelId, [
                'at' => $this->clock->now()->format(\DateTimeInterface::ATOM),
                'origin' => $origin,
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
        $value = StoredValue::decode($this->keyValueStorage->get(self::KEY_PREFIX . $salesChannelId));
        $at = StoredValue::date($value, 'at');

        return $at !== null && \is_string($value['origin'] ?? null) ? new LastCallback($at, $value['origin']) : null;
    }
}
