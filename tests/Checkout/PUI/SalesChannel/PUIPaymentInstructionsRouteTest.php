<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Checkout\PUI\SalesChannel;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionEntity;
use Shopware\Core\Checkout\Order\OrderException;
use Shopware\Core\Checkout\Test\Cart\Common\Generator;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityCollection;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\Log\Package;
use Swag\PayPal\Checkout\Payment\Method\PUIHandler;
use Swag\PayPal\Checkout\PUI\SalesChannel\PUIPaymentInstructionsRoute;
use Swag\PayPal\Checkout\PUI\Service\PUIInstructionsFetchService;
use Swag\PayPal\Util\Lifecycle\Method\PaymentMethodDataRegistry;
use Swag\PayPal\Util\Lifecycle\Method\PUIMethodData;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * @coversClass \Swag\PayPal\Checkout\PUI\SalesChannel\PUIPaymentInstructionsRoute
 *
 * @internal
 */
#[Package('checkout')]
class PUIPaymentInstructionsRouteTest extends TestCase
{
    private EntityRepository&MockObject $orderTransactionRepository;

    private PUIInstructionsFetchService&MockObject $instructionsService;

    private PaymentMethodDataRegistry&MockObject $methodDataRegistry;

    private PUIPaymentInstructionsRoute $route;

    protected function setUp(): void
    {
        $this->orderTransactionRepository = $this->createMock(EntityRepository::class);
        $this->instructionsService = $this->createMock(PUIInstructionsFetchService::class);
        $this->methodDataRegistry = $this->createMock(PaymentMethodDataRegistry::class);

        $this->route = new PUIPaymentInstructionsRoute(
            $this->orderTransactionRepository,
            $this->instructionsService,
            $this->methodDataRegistry,
        );
    }

    public function testGetPaymentInstructions(): void
    {
        $salesChannelContext = Generator::createSalesChannelContext();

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

        $this->methodDataRegistry
            ->expects(static::once())
            ->method('getPaymentMethod')
            ->with(PUIMethodData::class)
            ->willReturn(new PUIMethodData(static::createStub(ContainerInterface::class)));

        $this->orderTransactionRepository
            ->expects(static::once())
            ->method('search')
            ->willReturnCallback(static function (Criteria $criteria) use ($searchResult, $salesChannelContext) {
                static::assertSame(['test-id'], $criteria->getIds());
                static::assertTrue($criteria->hasAssociation('stateMachineState'));
                static::assertEquals([
                    new EqualsFilter('order.orderCustomer.customerId', $salesChannelContext->getCustomerId()),
                    new EqualsFilter('order.salesChannelId', $salesChannelContext->getSalesChannel()->getId()),
                    new EqualsFilter('paymentMethod.handlerIdentifier', PUIHandler::class),
                ], $criteria->getFilters());

                return $searchResult;
            });

        $this->instructionsService
            ->expects(static::once())
            ->method('fetchPUIInstructions')
            ->with($orderTransaction);

        $this->route->getPaymentInstructions('test-id', $salesChannelContext);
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

        $this->methodDataRegistry
            ->expects(static::once())
            ->method('getPaymentMethod')
            ->with(PUIMethodData::class)
            ->willReturn(new PUIMethodData(static::createStub(ContainerInterface::class)));

        $this->orderTransactionRepository
            ->expects(static::once())
            ->method('search')
            ->willReturn($searchResult);

        $this->instructionsService
            ->expects(static::never())
            ->method('fetchPUIInstructions');

        static::expectException(OrderException::class);
        static::expectExceptionMessageMatches('/(Could not find )?[oO]rder transaction with id "?test-id"?( not found)?/');

        $this->route->getPaymentInstructions('test-id', Generator::createSalesChannelContext());
    }

    public function testGetPaymentInstructionsWithoutCustomer(): void
    {
        $this->methodDataRegistry
            ->expects(static::never())
            ->method('getPaymentMethod');

        $this->orderTransactionRepository
            ->expects(static::never())
            ->method('search');

        $this->instructionsService
            ->expects(static::never())
            ->method('fetchPUIInstructions');

        static::expectExceptionObject(OrderException::customerNotLoggedIn());

        $salesChannelContext = Generator::createSalesChannelContext();
        $salesChannelContext->assign(['customer' => null]);

        $this->route->getPaymentInstructions('test-id', $salesChannelContext);
    }
}
