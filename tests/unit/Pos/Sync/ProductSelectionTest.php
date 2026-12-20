<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Unit\Pos\Sync;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\ProductStream\Service\AbstractProductStreamBuilder;
use Shopware\Core\Content\ProductStream\Service\ProductStreamBuilder;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\Feature;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\System\SalesChannel\Context\AbstractSalesChannelContextFactory;
use Shopware\Core\System\SalesChannel\Entity\SalesChannelRepository;
use Swag\PayPal\Pos\Sync\ProductSelection;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(ProductSelection::class)]
class ProductSelectionTest extends TestCase
{
    public function testProductStreamFiltersAreAddedToTheCriteria(): void
    {
        $context = Context::createDefaultContext();
        $filter = new EqualsFilter('active', true);

        $builder = $this->createMock(ProductStreamBuilder::class);
        $builder->expects($this->once())->method('buildFilters')->with('stream-id', $context)->willReturn([$filter]);

        $criteria = Feature::fake([], fn () => $this->createProductSelection($builder)->getProductStreamCriteria('stream-id', $context));

        static::assertSame([$filter], $criteria->getFilters());
    }

    public function testProductStreamEnrichesTheCriteriaWithTheNextMajor(): void
    {
        if (!\class_exists(AbstractProductStreamBuilder::class)) {
            static::markTestSkipped('The product stream builder can not enrich a criteria in this Shopware version');
        }

        $context = Context::createDefaultContext();
        $filter = new EqualsFilter('active', true);

        $builder = $this->createMock(ProductStreamBuilder::class);
        $builder->expects($this->never())->method('buildFilters');
        $builder->expects($this->once())->method('enrichCriteria')->with(static::isInstanceOf(Criteria::class), 'stream-id', $context)
            ->willReturnCallback(static function (Criteria $criteria) use ($filter): void {
                $criteria->addFilter($filter);
            });

        $criteria = Feature::fake(['v6.8.0.0'], fn () => $this->createProductSelection($builder)->getProductStreamCriteria('stream-id', $context));

        static::assertSame([$filter], $criteria->getFilters());
    }

    public function testNoProductStreamGivesAnEmptyCriteria(): void
    {
        $builder = $this->createMock(ProductStreamBuilder::class);
        $builder->expects($this->never())->method('buildFilters');

        $criteria = $this->createProductSelection($builder)->getProductStreamCriteria(null, Context::createDefaultContext());

        static::assertSame([], $criteria->getFilters());
    }

    private function createProductSelection(ProductStreamBuilder $builder): ProductSelection
    {
        return new ProductSelection(
            static::createStub(SalesChannelRepository::class),
            $builder,
            static::createStub(AbstractSalesChannelContextFactory::class),
        );
    }
}
