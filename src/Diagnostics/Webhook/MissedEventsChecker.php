<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Diagnostics\Webhook;

use Psr\Clock\ClockInterface;
use Shopware\Core\Framework\Log\Package;
use Shopware\PayPalSDK\Gateway\WebhookGateway;
use Shopware\PayPalSDK\Struct\V1\Webhook\Event;
use Shopware\PayPalSDK\Struct\V1\Webhook\EventCollection;
use Swag\PayPal\Diagnostics\Webhook\Recording\LastWebhook;
use Swag\PayPal\RestApi\ApiContextFactoryInterface;

/**
 * @internal
 */
#[Package('checkout')]
class MissedEventsChecker
{
    // PayPal may still be delivering younger events
    private const GRACE_PERIOD = 'PT10M';

    private const PAGE_SIZE = 20;

    public function __construct(
        private readonly WebhookGateway $webhookGateway,
        private readonly ApiContextFactoryInterface $apiContextFactory,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * From the shop's receive time, as PayPal's mock events carry sample creation times far in the past.
     */
    public function check(string $salesChannelId, LastWebhook $lastWebhook): ?MissedEvents
    {
        // the API takes whole seconds, so this skips the second the webhook arrived in
        $start = $lastWebhook->at->modify('+1 second');
        $end = $this->clock->now()->sub(new \DateInterval(self::GRACE_PERIOD));
        if ($end < $start) {
            return null;
        }

        $events = $this->webhookGateway->getWebhookEvents(
            $this->apiContextFactory->getApiContext($salesChannelId),
            $start,
            $end,
            // one more than shown tells whether there are more
            self::PAGE_SIZE + 1,
        )->getEvents() ?? new EventCollection();

        // PayPal lists the newest event first, and the last webhook's own event is no missed one
        $missed = $events->slice(0, self::PAGE_SIZE)->filter(
            static fn (Event $event) => !$event->isset('id') || $event->getId() !== $lastWebhook->eventId,
        );
        $newest = $missed->first();
        if ($newest === null) {
            return null;
        }

        return new MissedEvents(
            $missed->count(),
            $events->count() > self::PAGE_SIZE,
            $newest->isset('createTime') ? $newest->getCreateTime() : '',
            $newest->isset('eventType') ? $newest->getEventType() : '',
        );
    }
}
