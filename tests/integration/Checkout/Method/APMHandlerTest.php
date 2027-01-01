<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Integration\Checkout\Method;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionStateHandler;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionStates;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Checkout\Payment\Cart\PaymentTransactionStruct;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Sorting\FieldSorting;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\IntegrationTestBehaviour;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\System\StateMachine\StateMachineRegistry;
use Shopware\PayPalSDK\Struct\V2\Order;
use Swag\PayPal\Checkout\Payment\Method\APMHandler;
use Swag\PayPal\Checkout\Payment\Service\OrderExecuteService;
use Swag\PayPal\Checkout\Payment\Service\OrderPatchService;
use Swag\PayPal\Checkout\Payment\Service\TransactionDataService;
use Swag\PayPal\Checkout\Payment\Service\VaultTokenService;
use Swag\PayPal\Checkout\TestMode\TestModeScope;
use Swag\PayPal\OrdersApi\Builder\APM\AbstractAPMOrderBuilder;
use Swag\PayPal\OrdersApi\Builder\APM\BancontactOrderBuilder;
use Swag\PayPal\OrdersApi\Builder\APM\BlikOrderBuilder;
use Swag\PayPal\OrdersApi\Builder\APM\EpsOrderBuilder;
use Swag\PayPal\OrdersApi\Builder\APM\IdealOrderBuilder;
use Swag\PayPal\OrdersApi\Builder\APM\MultibancoOrderBuilder;
use Swag\PayPal\OrdersApi\Builder\APM\MyBankOrderBuilder;
use Swag\PayPal\OrdersApi\Builder\APM\OxxoOrderBuilder;
use Swag\PayPal\OrdersApi\Builder\APM\P24OrderBuilder;
use Swag\PayPal\OrdersApi\Builder\APM\TrustlyOrderBuilder;
use Swag\PayPal\OrdersApi\Patch\OrderNumberPatchBuilder;
use Swag\PayPal\RestApi\PartnerAttributionId;
use Swag\PayPal\RestApi\V2\Resource\OrderResource;
use Swag\PayPal\Setting\Exception\PayPalSettingsInvalidException;
use Swag\PayPal\Setting\Service\SettingsValidationService;
use Swag\PayPal\SwagPayPal;
use Swag\PayPal\Test\Integration\Helper\FullCheckoutTrait;
use Swag\PayPal\Test\Integration\Helper\OrderTransactionTrait;
use Swag\PayPal\Test\Integration\Helper\ServicesTrait;
use Swag\PayPal\Test\Unit\_fixtures\RestApi\V2\CreateOrderAPM;
use Swag\PayPal\Test\Unit\_fixtures\RestApi\V2\GetOrderAPM;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * @internal
 */
#[Package('checkout')]
class APMHandlerTest extends TestCase
{
    use FullCheckoutTrait;
    use IntegrationTestBehaviour;
    use OrderTransactionTrait;
    use ServicesTrait;

    #[DataProvider('dataProviderOrderBuilder')]
    public function testPayAndFinalize(AbstractAPMOrderBuilder $orderBuilder): void
    {
        $productId = $this->createProduct();
        $context = $this->registerUser();
        $cart = $this->addToCart($productId, $context);
        $order = $this->placeOrder($cart, $context);
        $paymentHandler = $this->getPaymentHandler($orderBuilder, $this->getDefaultConfigData());
        $transactionId = $this->getTransactionFromOrder($order)->getId();
        $this->processPayment($order->getId(), new Request(), $context, $paymentHandler);

        $this->assertOrderTransactionState(OrderTransactionStates::STATE_UNCONFIRMED, $transactionId, $context->getContext());
        $this->assertCustomFields($transactionId, CreateOrderAPM::ID, PartnerAttributionId::PAYPAL_PPCP);

        $this->finalizePayment($transactionId, new Request(), $context, $paymentHandler);
        $this->assertOrderTransactionState(OrderTransactionStates::STATE_UNCONFIRMED, $transactionId, $context->getContext());
    }

    #[DataProvider('dataProviderOrderBuilder')]
    public function testPayWithInvalidSettingsException(AbstractAPMOrderBuilder $orderBuilder): void
    {
        $productId = $this->createProduct();
        $context = $this->registerUser();
        $cart = $this->addToCart($productId, $context);
        $order = $this->placeOrder($cart, $context);

        $this->expectException(PayPalSettingsInvalidException::class);
        $this->processPayment(
            $order->getId(),
            new Request(),
            $context,
            $this->getPaymentHandler($orderBuilder, [])
        );
    }

    public static function dataProviderOrderBuilder(): \Generator
    {
        yield 'BancontactOrderBuilder' => [static::getContainer()->get(BancontactOrderBuilder::class)];
        yield 'BlikOrderBuilder' => [static::getContainer()->get(BlikOrderBuilder::class)];
        yield 'EpsOrderBuilder' => [static::getContainer()->get(EpsOrderBuilder::class)];
        yield 'IdealOrderBuilder' => [static::getContainer()->get(IdealOrderBuilder::class)];
        yield 'MultibancoOrderBuilder' => [static::getContainer()->get(MultibancoOrderBuilder::class)];
        yield 'MyBankOrderBuilder' => [static::getContainer()->get(MyBankOrderBuilder::class)];
        yield 'OxxoOrderBuilder' => [static::getContainer()->get(OxxoOrderBuilder::class)];
        yield 'P24OrderBuilder' => [static::getContainer()->get(P24OrderBuilder::class)];
        yield 'TrustlyOrderBuilder' => [static::getContainer()->get(TrustlyOrderBuilder::class)];
    }

    private function processPayment(string $orderId, Request $request, SalesChannelContext $context, APMHandler $apmHandler): RedirectResponse
    {
        $criteria = new Criteria([$orderId]);
        $criteria->getAssociation('transactions')->addSorting(new FieldSorting('createdAt'));

        /** @var EntityRepository $orderRepository */
        $orderRepository = $this->getContainer()->get('order.repository');
        /** @var OrderEntity|null $order */
        $order = $orderRepository->search($criteria, $context->getContext())->getEntities()->first();
        static::assertNotNull($order);

        $struct = new PaymentTransactionStruct($this->getTransactionFromOrder($order)->getId(), 'http://return.url');

        $response = $apmHandler->pay($request, $struct, $context->getContext(), null);
        static::assertNotNull($response);

        return $response;
    }

    private function finalizePayment(string $orderTransactionId, Request $request, SalesChannelContext $context, APMHandler $apmHandler): void
    {
        $struct = new PaymentTransactionStruct($orderTransactionId, '');
        $apmHandler->finalize($request, $struct, $context->getContext());
    }

    private function getPaymentHandler(AbstractAPMOrderBuilder $orderBuilder, array $settings): APMHandler
    {
        $systemConfig = $this->createSystemConfigServiceMock($settings);
        $orderResource = static::createStub(OrderResource::class);
        $orderResource->method('create')->willReturn((new Order())->assign(CreateOrderAPM::get()));
        $orderResource->method('get')->willReturnCallback(static function (string $orderId): Order {
            static::assertSame(GetOrderAPM::ID, $orderId);

            return (new Order())->assign(GetOrderAPM::get());
        });
        $logger = new NullLogger();

        return new APMHandler(
            new SettingsValidationService($systemConfig, $logger, new TestModeScope()),
            $this->getContainer()->get(StateMachineRegistry::class),
            new OrderExecuteService(
                $orderResource,
                $this->getContainer()->get(OrderTransactionStateHandler::class),
                new OrderNumberPatchBuilder(),
                $logger,
            ),
            $this->getContainer()->get(OrderPatchService::class),
            $this->getContainer()->get(TransactionDataService::class),
            $orderResource,
            $this->getContainer()->get(VaultTokenService::class),
            $this->getContainer()->get('order_transaction.repository'),
            $logger,
            new TestModeScope(),
            $orderBuilder,
        );
    }

    private function assertCustomFields(string $orderTransactionId, string $orderId, string $attributionId): void
    {
        /** @var EntityRepository $orderTransactionRepo */
        $orderTransactionRepo = $this->getContainer()->get('order_transaction.repository');
        /** @var OrderTransactionEntity|null $orderTransaction */
        $orderTransaction = $orderTransactionRepo->search(new Criteria([$orderTransactionId]), Context::createDefaultContext())->getEntities()->first();
        static::assertNotNull($orderTransaction);

        static::assertSame($orderId, ($orderTransaction->getCustomFields() ?? [])[SwagPayPal::ORDER_TRANSACTION_CUSTOM_FIELDS_PAYPAL_ORDER_ID]);
        static::assertSame($attributionId, ($orderTransaction->getCustomFields() ?? [])[SwagPayPal::ORDER_TRANSACTION_CUSTOM_FIELDS_PAYPAL_PARTNER_ATTRIBUTION_ID]);
    }

    private function getTransactionFromOrder(OrderEntity $order): OrderTransactionEntity
    {
        $transactions = $order->getTransactions();
        static::assertNotNull($transactions);

        $transaction = $transactions->last();
        static::assertNotNull($transaction);

        return $transaction;
    }
}
