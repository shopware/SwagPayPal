<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Checkout\PUI\SalesChannel;

use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionEntity;
use Shopware\Core\Checkout\Order\OrderException;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityCollection;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Test\Generator;
use Swag\PayPal\Checkout\PUI\SalesChannel\PUIPaymentInstructionsRoute;
use Swag\PayPal\Checkout\PUI\Service\PUIInstructionsFetchService;

/**
 * @internal
 */
#[Package('checkout')]
class PUIPaymentInstructionsRouteTest extends TestCase
{
    private EntityRepository&MockObject $orderTransactionRepository;

    private PUIInstructionsFetchService&MockObject $instructionsService;

    private PUIPaymentInstructionsRoute $route;

    protected function setUp(): void
    {
        $this->orderTransactionRepository = $this->createMock(EntityRepository::class);
        $this->instructionsService = $this->createMock(PUIInstructionsFetchService::class);

        $this->route = new PUIPaymentInstructionsRoute(
            $this->orderTransactionRepository,
            $this->instructionsService,
        );
    }

    public function testGetPaymentInstructions(): void
    {
        $orderTransaction = (new OrderTransactionEntity())->assign([
            'id' => 'test-id',
        ]);

        $searchResult = new EntitySearchResult(
            'order_transaction',
            1,
            new EntityCollection([$orderTransaction]),
            null,
            new Criteria(),
            Context::createDefaultContext()
        );

        $this->orderTransactionRepository
            ->expects($this->once())
            ->method('search')
            ->willReturnCallback(static function (Criteria $criteria) use ($searchResult): EntitySearchResult {
                static::assertEquals(['test-id'], $criteria->getIds());
                // the instructions of a test order come from the sandbox, which only the order tells
                static::assertTrue($criteria->hasAssociation('order'));

                return $searchResult;
            });

        $this->instructionsService
            ->expects($this->once())
            ->method('fetchPUIInstructions')
            ->with($orderTransaction);

        $this->route->getPaymentInstructions('test-id', Generator::generateSalesChannelContext());
    }

    public function testGetPaymentInstructionsWithoutTransaction(): void
    {
        $searchResult = new EntitySearchResult(
            'order_transaction',
            0,
            new EntityCollection([]),
            null,
            new Criteria(),
            Context::createDefaultContext()
        );

        $this->orderTransactionRepository
            ->expects($this->once())
            ->method('search')
            ->willReturn($searchResult);

        $this->instructionsService
            ->expects($this->never())
            ->method('fetchPUIInstructions');

        static::expectException(OrderException::class);
        static::expectExceptionMessageMatches('/\A' . \preg_quote('Could not find order transaction with id "test-id"', '/') . '\z/');

        $this->route->getPaymentInstructions('test-id', Generator::generateSalesChannelContext());
    }
}
