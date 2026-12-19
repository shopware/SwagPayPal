<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Unit\Mock\Webhook\Handler;

use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionCollection;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\Log\Package;
use Shopware\PayPalSDK\Struct\V1\Webhook\Event;
use Swag\PayPal\Webhook\WebhookHandler;

/**
 * @internal
 */
#[Package('checkout')]
class DummyWebhook implements WebhookHandler
{
    public const EVENT_TYPE = 'PAYPAL_TEST_WEBHOOK';

    public const ORDER_TRANSACTION_UPDATE_DATA_KEY = 'dummyWebhookInvoked';

    /**
     * @var EntityRepository<OrderTransactionCollection>
     */
    private EntityRepository $orderTransactionRepo;

    /**
     * @param EntityRepository<OrderTransactionCollection> $orderTransactionRepo
     */
    public function __construct(EntityRepository $orderTransactionRepo)
    {
        $this->orderTransactionRepo = $orderTransactionRepo;
    }

    public function getEventType(): string
    {
        return self::EVENT_TYPE;
    }

    public function invoke(Event $webhook, Context $context): void
    {
        $this->orderTransactionRepo->update([[self::ORDER_TRANSACTION_UPDATE_DATA_KEY => true]], $context);
    }
}
