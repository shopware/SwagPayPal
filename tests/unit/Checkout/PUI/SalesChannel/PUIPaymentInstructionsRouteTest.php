<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Unit\Checkout\PUI\SalesChannel;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionEntity;
use Shopware\Core\Checkout\Order\OrderException;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityCollection;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Test\Generator;
use Shopware\Core\Test\TestDefaults;
use Swag\PayPal\Checkout\Payment\Method\PUIHandler;
use Swag\PayPal\Checkout\PUI\SalesChannel\PUIPaymentInstructionsRoute;
use Swag\PayPal\Checkout\PUI\Service\PUIInstructionsFetchService;
use Swag\PayPal\Util\Lifecycle\Method\PaymentMethodDataRegistry;
use Swag\PayPal\Util\Lifecycle\Method\PUIMethodData;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(PUIPaymentInstructionsRoute::class)]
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
            ->expects($this->once())
            ->method('getPaymentMethod')
            ->with(PUIMethodData::class)
            ->willReturn(new PUIMethodData(static::createStub(ContainerInterface::class)));

        $this->orderTransactionRepository
            ->expects($this->once())
            ->method('search')
            ->willReturnCallback(static function (Criteria $criteria) use ($searchResult): EntitySearchResult {
                static::assertSame(['test-id'], $criteria->getIds());
                static::assertTrue($criteria->hasAssociation('stateMachineState'));
                // the instructions of a test order come from the sandbox, which only the order tells
                static::assertTrue($criteria->hasAssociation('order'));
                static::assertEquals([
                    new EqualsFilter('order.orderCustomer.customerId', Generator::CUSTOMER),
                    new EqualsFilter('order.salesChannelId', TestDefaults::SALES_CHANNEL),
                    new EqualsFilter('paymentMethod.handlerIdentifier', PUIHandler::class),
                ], $criteria->getFilters());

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

        $this->methodDataRegistry
            ->expects($this->once())
            ->method('getPaymentMethod')
            ->with(PUIMethodData::class)
            ->willReturn(new PUIMethodData(static::createStub(ContainerInterface::class)));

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

    public function testGetPaymentInstructionsWithoutCustomer(): void
    {
        $this->methodDataRegistry
            ->expects($this->never())
            ->method('getPaymentMethod');

        $this->orderTransactionRepository
            ->expects($this->never())
            ->method('search');

        $this->instructionsService
            ->expects($this->never())
            ->method('fetchPUIInstructions');

        static::expectExceptionObject(OrderException::customerNotLoggedIn());

        $this->route->getPaymentInstructions('test-id', Generator::generateSalesChannelContext(overrides: ['customer' => null]));
    }
}
