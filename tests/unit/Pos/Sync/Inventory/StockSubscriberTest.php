<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Unit\Pos\Sync\Inventory;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Product\Events\ProductStockAlteredEvent;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\System\SalesChannel\SalesChannelDefinition;
use Shopware\Core\Test\Generator;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;
use Shopware\Core\Test\Stub\MessageBus\CollectingMessageBus;
use Swag\PayPal\Pos\MessageQueue\Message\InventoryUpdateMessage;
use Swag\PayPal\Pos\Sync\Inventory\StockSubscriber;
use Swag\PayPal\Test\Unit\Pos\_fixtures\ConstantsForTesting;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(StockSubscriber::class)]
class StockSubscriberTest extends TestCase
{
    public function testAddInventoryMessage(): void
    {
        $this->process(static function (StockSubscriber $stockSubscriber, SalesChannelContext $context): void {
            $event = new ProductStockAlteredEvent([
                ConstantsForTesting::PRODUCT_A_ID,
                ConstantsForTesting::PRODUCT_B_ID,
                ConstantsForTesting::PRODUCT_C_ID,
            ], $context->getContext());

            $stockSubscriber->updateInventory($event);
        });
    }

    public function testEmptyProductIds(): void
    {
        $this->process(static function (StockSubscriber $stockSubscriber, SalesChannelContext $context): void {
            $stockSubscriber->updateInventory(new ProductStockAlteredEvent([], $context->getContext()));
        }, false);
    }

    public function testNoPosSalesChannel(): void
    {
        $this->process(static function (StockSubscriber $stockSubscriber, SalesChannelContext $context): void {
            $event = new ProductStockAlteredEvent([
                ConstantsForTesting::PRODUCT_A_ID,
                ConstantsForTesting::PRODUCT_B_ID,
                ConstantsForTesting::PRODUCT_C_ID,
            ], $context->getContext());

            $stockSubscriber->updateInventory($event);
        }, false, false);
    }

    public function testNotLiveContext(): void
    {
        $this->process(static function (StockSubscriber $stockSubscriber, SalesChannelContext $context): void {
            $event = new ProductStockAlteredEvent([
                ConstantsForTesting::PRODUCT_A_ID,
                ConstantsForTesting::PRODUCT_B_ID,
                ConstantsForTesting::PRODUCT_C_ID,
            ], $context->getContext()->createWithVersionId(Uuid::randomHex()));

            $stockSubscriber->updateInventory($event);
        }, false);
    }

    private function process(callable $callback, bool $shouldWork = true, bool $posSalesChannelExists = true): void
    {
        $salesChannelContext = Generator::generateSalesChannelContext();
        $salesChannelRepository = new StaticEntityRepository([$posSalesChannelExists ? [Uuid::randomHex()] : []], new SalesChannelDefinition());

        $messageBus = new CollectingMessageBus();
        $callback(new StockSubscriber($messageBus, $salesChannelRepository), $salesChannelContext);

        $inventoryMessageCreated = false;
        foreach ($messageBus->getMessages() as $envelope) {
            $message = $envelope->getMessage();
            if ($message instanceof InventoryUpdateMessage) {
                $inventoryMessageCreated = true;
                static::assertEqualsCanonicalizing(
                    [
                        ConstantsForTesting::PRODUCT_A_ID,
                        ConstantsForTesting::PRODUCT_B_ID,
                        ConstantsForTesting::PRODUCT_C_ID,
                    ],
                    \array_values($message->getIds())
                );
            }
        }

        static::assertSame($shouldWork, $inventoryMessageCreated);
    }
}
