<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Integration\Pos\Sync\Product;

use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Shopware\Core\Checkout\Cart\Price\Struct\CalculatedPrice;
use Shopware\Core\Checkout\Cart\Tax\Struct\CalculatedTaxCollection;
use Shopware\Core\Checkout\Cart\Tax\Struct\TaxRuleCollection;
use Shopware\Core\Content\Category\CategoryCollection;
use Shopware\Core\Content\Category\CategoryEntity;
use Shopware\Core\Content\Product\ProductCollection;
use Shopware\Core\Content\Product\SalesChannel\SalesChannelProductEntity;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\SalesChannelEntity;
use Shopware\Core\System\Tax\TaxEntity;
use Swag\PayPal\Pos\Api\Service\Converter\CategoryConverter;
use Swag\PayPal\Pos\Api\Service\Converter\OptionGroupConverter;
use Swag\PayPal\Pos\Api\Service\Converter\PresentationConverter;
use Swag\PayPal\Pos\Api\Service\Converter\PriceConverter;
use Swag\PayPal\Pos\Api\Service\Converter\UuidConverter;
use Swag\PayPal\Pos\Api\Service\Converter\VariantConverter;
use Swag\PayPal\Pos\Api\Service\MetadataGenerator;
use Swag\PayPal\Pos\Api\Service\ProductConverter;
use Swag\PayPal\Pos\Resource\ProductResource;
use Swag\PayPal\Pos\Sync\Context\ProductContextFactory;
use Swag\PayPal\Pos\Sync\Product\DeletedUpdater;
use Swag\PayPal\Pos\Sync\Product\NewUpdater;
use Swag\PayPal\Pos\Sync\Product\OutdatedUpdater;
use Swag\PayPal\Pos\Sync\Product\UnsyncedChecker;
use Swag\PayPal\Pos\Sync\ProductSyncer;
use Swag\PayPal\Test\Integration\Pos\Mock\ProductContextMock;
use Swag\PayPal\Test\Unit\Pos\Helper\PosSalesChannelFactory;

/**
 * @internal
 */
#[Package('checkout')]
class ProductSyncerTest extends TestCase
{
    use KernelTestBehaviour;

    private const PRODUCT_NAME = 'Product Name';
    private const PRODUCT_DESCRIPTION = 'Product Description';
    private const PRODUCT_NUMBER = 'Product Description';
    private const PRODUCT_PRICE = 11.11;
    private const PRODUCT_EAN = '1234567890';
    private const TRANSLATION_MARK = '_t';

    private MockObject $productContextFactory;

    private ProductContextMock $productContext;

    private ProductSyncer $pruductSyncer;

    private MockObject $productResource;

    private SalesChannelEntity $salesChannel;

    private MockObject $newUpdater;

    private MockObject $outdatedUpdater;

    private MockObject $deletedUpdater;

    private MockObject $unsyncedChecker;

    protected function setUp(): void
    {
        $context = Context::createDefaultContext();

        $this->salesChannel = PosSalesChannelFactory::create();

        $this->productContext = new ProductContextMock($this->salesChannel, $context);
        $this->productContextFactory = $this->createMock(ProductContextFactory::class);
        $this->productContextFactory->method('getContext')->willReturn($this->productContext);

        $this->productResource = $this->createPartialMock(
            ProductResource::class,
            ['createProduct', 'updateProduct', 'deleteProducts']
        );

        $this->newUpdater = $this->createMock(NewUpdater::class);
        $this->outdatedUpdater = $this->createMock(OutdatedUpdater::class);
        $this->deletedUpdater = $this->createMock(DeletedUpdater::class);
        $this->unsyncedChecker = $this->createMock(UnsyncedChecker::class);

        $this->pruductSyncer = new ProductSyncer(
            new ProductConverter(
                new UuidConverter(),
                new CategoryConverter(new UuidConverter()),
                new VariantConverter(new UuidConverter(), new PriceConverter(), new PresentationConverter(), new NullLogger()),
                new OptionGroupConverter(),
                new PresentationConverter(),
                new MetadataGenerator(),
                new NullLogger(),
            ),
            $this->productContextFactory,
            $this->newUpdater,
            $this->outdatedUpdater,
            $this->deletedUpdater,
            $this->unsyncedChecker
        );
    }

    public function testSyncRunsTheNewAndOutdatedUpdatersAndLeavesNoPendingChanges(): void
    {
        $context = Context::createDefaultContext();

        $product = $this->getProduct();

        $this->productResource->expects($this->never())->method('updateProduct');
        $this->productResource->expects($this->never())->method('createProduct');
        $this->productContextFactory->expects($this->exactly(2))->method('commit');
        $this->newUpdater->expects($this->once())->method('update');
        $this->outdatedUpdater->expects($this->once())->method('update');

        $this->pruductSyncer->sync(new ProductCollection([$product]), $this->salesChannel, $context);

        static::assertCount(0, $this->productContext->getProductChanges());
        static::assertCount(0, $this->productContext->getProductRemovals());
    }

    public function testCleanUpRunsTheDeletedUpdaterAndTheUnsyncedChecker(): void
    {
        $context = Context::createDefaultContext();

        $product = $this->getProduct();

        $this->productResource->expects($this->never())->method('updateProduct');
        $this->productResource->expects($this->never())->method('createProduct');
        $this->productContextFactory->expects($this->once())->method('commit');
        $this->deletedUpdater->expects($this->once())->method('update');
        $this->unsyncedChecker->expects($this->once())->method('checkForUnsynced');

        $this->pruductSyncer->cleanUp([$product->getId()], $this->salesChannel, $context);

        static::assertCount(0, $this->productContext->getProductChanges());
        static::assertCount(0, $this->productContext->getProductRemovals());
    }

    private function getProduct(): SalesChannelProductEntity
    {
        $tax = $this->getTax();
        $productEntity = new SalesChannelProductEntity();
        $productEntity->setId(Uuid::randomHex());
        $productEntity->setName(self::PRODUCT_NAME);
        $productEntity->setDescription(self::PRODUCT_DESCRIPTION);
        $productEntity->setProductNumber(self::PRODUCT_NUMBER);
        $productEntity->setEan(self::PRODUCT_EAN);
        $productEntity->addTranslated('name', self::PRODUCT_NAME . self::TRANSLATION_MARK);
        $productEntity->addTranslated('description', self::PRODUCT_DESCRIPTION . self::TRANSLATION_MARK);
        $productEntity->setCategories(new CategoryCollection([$this->getCategory()]));
        $productEntity->setTax($tax);
        $shopwarePrice = new CalculatedPrice(self::PRODUCT_PRICE, self::PRODUCT_PRICE, new CalculatedTaxCollection(), new TaxRuleCollection());
        $productEntity->setCalculatedPrice($shopwarePrice);

        return $productEntity;
    }

    private function getTax(): TaxEntity
    {
        $criteria = new Criteria();

        /** @var EntityRepository $taxRepository */
        $taxRepository = $this->getContainer()->get('tax.repository');
        /** @var TaxEntity|null $tax */
        $tax = $taxRepository->search($criteria, Context::createDefaultContext())->getEntities()->first();

        static::assertNotNull($tax);

        return $tax;
    }

    private function getCategory(): CategoryEntity
    {
        $criteria = new Criteria();
        $criteria->addAssociation('translation');

        /** @var EntityRepository $categoryRepository */
        $categoryRepository = $this->getContainer()->get('category.repository');

        /** @var CategoryEntity|null $category */
        $category = $categoryRepository->search($criteria, Context::createDefaultContext())->getEntities()->first();
        static::assertNotNull($category);

        return $category;
    }
}
