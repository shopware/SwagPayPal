<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Integration\Pos\Sync\Product;

use Monolog\Level;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Product\Aggregate\ProductVisibility\ProductVisibilityDefinition;
use Shopware\Core\Content\ProductStream\Service\ProductStreamBuilder;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\NotFilter;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\DatabaseTransactionBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextFactory;
use Shopware\Core\System\SalesChannel\SalesChannelEntity;
use Shopware\Core\Test\TestDefaults;
use Swag\PayPal\Pos\DataAbstractionLayer\Entity\PosSalesChannelEntity;
use Swag\PayPal\Pos\DataAbstractionLayer\Entity\PosSalesChannelRunLogCollection;
use Swag\PayPal\Pos\Sync\Context\ProductContextFactory;
use Swag\PayPal\Pos\Sync\ProductSelection;
use Swag\PayPal\SwagPayPal;
use Swag\PayPal\Test\Integration\Pos\Mock\ProductContextMock;
use Swag\PayPal\Test\Unit\Pos\Helper\PosSalesChannelFactory;

/**
 * @internal
 */
#[Package('checkout')]
class ProductSelectionTest extends TestCase
{
    use DatabaseTransactionBehaviour;
    use KernelTestBehaviour;

    private SalesChannelEntity $salesChannel;

    private ProductSelection $productSelection;

    protected function setUp(): void
    {
        $context = Context::createDefaultContext();

        $this->salesChannel = PosSalesChannelFactory::create();

        $productContext = new ProductContextMock($this->salesChannel, $context);
        $productContextFactory = static::createStub(ProductContextFactory::class);
        $productContextFactory->method('getContext')->willReturn($productContext);

        $productStreamBuilder = static::createStub(ProductStreamBuilder::class);
        $productStreamBuilder->method('buildFilters')->willReturn(
            [new NotFilter(NotFilter::CONNECTION_AND, [
                new EqualsFilter('id', null),
            ])]
        );

        $this->productSelection = new ProductSelection(
            $this->getContainer()->get('sales_channel.product.repository'),
            $productStreamBuilder,
            $this->getContainer()->get(SalesChannelContextFactory::class)
        );
    }

    public static function dataProviderProductSelection(): array
    {
        return [
            [false, false],
            [false, true],
            [true, false],
            [true, true],
        ];
    }

    public function testProductLogCollectionContainsTheLogsOfTheProduct(): void
    {
        $context = Context::createDefaultContext();
        $productId = Uuid::randomHex();
        $logId = Uuid::randomHex();

        $this->getContainer()->get('product.repository')->create([[
            'id' => $productId,
            'productNumber' => 'product',
            'name' => 'product',
            'stock' => 1,
            'tax' => ['name' => 'tax', 'taxRate' => 19],
            'price' => [['currencyId' => Defaults::CURRENCY, 'gross' => 10.0, 'net' => 10.0, 'linked' => false]],
            'visibilities' => [['salesChannelId' => TestDefaults::SALES_CHANNEL, 'visibility' => ProductVisibilityDefinition::VISIBILITY_ALL]],
        ]], $context);
        $this->getContainer()->get('swag_paypal_pos_sales_channel_run.repository')->create([[
            'salesChannelId' => TestDefaults::SALES_CHANNEL,
            'task' => 'product',
            'steps' => [],
            'logs' => [[
                'id' => $logId,
                'level' => Level::Info->value,
                'message' => 'Product synced',
                'productId' => $productId,
            ]],
        ]], $context);

        $posSalesChannel = $this->salesChannel->getExtension(SwagPayPal::SALES_CHANNEL_POS_EXTENSION);
        static::assertNotNull($posSalesChannel);
        static::assertInstanceOf(PosSalesChannelEntity::class, $posSalesChannel);
        $products = $this->productSelection->getProductLogCollection($this->salesChannel, 0, 10, $context);

        $product = $products->getEntities()->get($productId);
        static::assertNotNull($product);
        $logs = $product->getExtension(SwagPayPal::PRODUCT_LOG_POS_EXTENSION);
        static::assertInstanceOf(PosSalesChannelRunLogCollection::class, $logs);
        static::assertSame([$logId], \array_values($logs->getIds()));
    }

    public function testProductStreamRestrictsSelectedProducts(): void
    {
        $context = Context::createDefaultContext();
        $streamProductIds = [$this->createProduct('in-stream-1'), $this->createProduct('in-stream-2')];
        $outsideProductId = $this->createProduct('outside');
        $this->setProductStream($this->createProductStream('in-stream'));

        $selection = new ProductSelection(
            $this->getContainer()->get('sales_channel.product.repository'),
            $this->getContainer()->get(ProductStreamBuilder::class),
            $this->getContainer()->get(SalesChannelContextFactory::class)
        );

        $selectedIds = $selection->getProductIds($this->salesChannel, $context);
        \sort($streamProductIds);
        \sort($selectedIds);
        static::assertSame($streamProductIds, $selectedIds);
        static::assertNotContains($outsideProductId, $selectedIds);

        $logProducts = $selection->getProductLogCollection($this->salesChannel, 0, 10, $context)->getEntities();
        static::assertEqualsCanonicalizing($streamProductIds, \array_values($logProducts->getIds()));
    }

    public function testWithoutProductStreamAllProductsAreSelected(): void
    {
        $productIds = [$this->createProduct('in-stream-1'), $this->createProduct('outside')];

        $selectedIds = $this->productSelection->getProductIds($this->salesChannel, Context::createDefaultContext());

        foreach ($productIds as $productId) {
            static::assertContains($productId, $selectedIds);
        }
    }

    private function createProduct(string $productNumber): string
    {
        $productId = Uuid::randomHex();

        $this->getContainer()->get('product.repository')->create([[
            'id' => $productId,
            'productNumber' => $productNumber,
            'name' => $productNumber,
            'stock' => 1,
            'active' => true,
            'tax' => ['name' => 'tax', 'taxRate' => 19],
            'price' => [['currencyId' => Defaults::CURRENCY, 'gross' => 10.0, 'net' => 10.0, 'linked' => false]],
            'visibilities' => [['salesChannelId' => TestDefaults::SALES_CHANNEL, 'visibility' => ProductVisibilityDefinition::VISIBILITY_ALL]],
        ]], Context::createDefaultContext());

        return $productId;
    }

    private function createProductStream(string $productNumberPart): string
    {
        $streamId = Uuid::randomHex();

        $this->getContainer()->get('product_stream.repository')->create([[
            'id' => $streamId,
            'name' => 'POS stream',
            'filters' => [['type' => 'contains', 'field' => 'productNumber', 'value' => $productNumberPart]],
        ]], Context::createDefaultContext());

        return $streamId;
    }

    private function setProductStream(string $streamId): void
    {
        $posSalesChannel = $this->salesChannel->getExtension(SwagPayPal::SALES_CHANNEL_POS_EXTENSION);
        static::assertInstanceOf(PosSalesChannelEntity::class, $posSalesChannel);
        $posSalesChannel->setProductStreamId($streamId);
    }
}
