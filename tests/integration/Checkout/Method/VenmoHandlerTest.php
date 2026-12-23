<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Integration\Checkout\Method;

use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\NullLogger;
use Shopware\Commercial\Subscription\Checkout\Cart\Recurring\SubscriptionRecurringDataStruct;
use Shopware\Commercial\Subscription\Checkout\Cart\Recurring\SubscriptionsRecurringDataStruct;
use Shopware\Commercial\Subscription\Entity\Subscription\SubscriptionCollection;
use Shopware\Commercial\Subscription\Entity\Subscription\SubscriptionDefinition;
use Shopware\Commercial\Subscription\Entity\Subscription\SubscriptionEntity;
use Shopware\Core\Checkout\Customer\CustomerCollection;
use Shopware\Core\Checkout\Customer\CustomerDefinition;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionDefinition;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionStateHandler;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Checkout\Payment\Cart\PaymentTransactionStruct;
use Shopware\Core\Checkout\Payment\PaymentException;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Test\Generator;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;
use Shopware\Core\Test\TestDefaults;
use Shopware\PayPalSDK\Struct\V2\Order;
use Shopware\PayPalSDK\Struct\V2\Order\PaymentSource;
use Shopware\PayPalSDK\Struct\V2\Order\PaymentSource\Venmo;
use Swag\PayPal\Checkout\Payment\Method\AbstractPaymentMethodHandler;
use Swag\PayPal\Checkout\Payment\Method\VenmoHandler;
use Swag\PayPal\Checkout\Payment\Service\OrderExecuteService;
use Swag\PayPal\Checkout\Payment\Service\OrderPatchService;
use Swag\PayPal\Checkout\Payment\Service\TransactionDataService;
use Swag\PayPal\Checkout\Payment\Service\VaultTokenService;
use Swag\PayPal\Checkout\TestMode\TestModeScope;
use Swag\PayPal\DataAbstractionLayer\VaultToken\VaultTokenCollection;
use Swag\PayPal\DataAbstractionLayer\VaultToken\VaultTokenDefinition;
use Swag\PayPal\OrdersApi\Builder\Util\AddressProvider;
use Swag\PayPal\OrdersApi\Builder\Util\AmountProvider;
use Swag\PayPal\OrdersApi\Builder\Util\ItemListProvider;
use Swag\PayPal\OrdersApi\Builder\Util\PurchaseUnitProvider;
use Swag\PayPal\OrdersApi\Builder\VenmoOrderBuilder;
use Swag\PayPal\OrdersApi\Patch\OrderNumberPatchBuilder;
use Swag\PayPal\OrdersApi\Patch\PurchaseUnitPatchBuilder;
use Swag\PayPal\RestApi\PartnerAttributionId;
use Swag\PayPal\RestApi\V2\Resource\OrderResource;
use Swag\PayPal\Setting\Service\CredentialsUtil;
use Swag\PayPal\Setting\Service\SettingsValidationService;
use Swag\PayPal\SwagPayPal;
use Swag\PayPal\Util\PriceFormatter;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * @internal
 */
#[Package('checkout')]
class VenmoHandlerTest extends AbstractTestSyncAPMHandler
{
    private VenmoHandler $handler;

    private OrderPatchService&MockObject $orderPatchService;

    private TransactionDataService&MockObject $transactionDataService;

    private SettingsValidationService&MockObject $settingsValidationService;

    private VaultTokenService&MockObject $vaultTokenService;

    private VenmoOrderBuilder&MockObject $orderBuilder;

    private OrderExecuteService&MockObject $orderExecuteService;

    /**
     * @var StaticEntityRepository<OrderTransactionCollection>
     */
    private StaticEntityRepository $orderTransactionRepository;

    protected function setUp(): void
    {
        parent::setUp();

        $this->handler = new VenmoHandler(
            $this->settingsValidationService = $this->createMock(SettingsValidationService::class),
            $this->stateMachineRegistry,
            $this->orderExecuteService = $this->createMock(OrderExecuteService::class),
            $this->orderPatchService = $this->createMock(OrderPatchService::class),
            $this->transactionDataService = $this->createMock(TransactionDataService::class),
            static::createStub(OrderResource::class),
            $this->vaultTokenService = $this->createMock(VaultTokenService::class),
            $this->orderTransactionRepository = new StaticEntityRepository([], new OrderTransactionDefinition()),
            new NullLogger(),
            new TestModeScope(),
            $this->orderBuilder = $this->createMock(VenmoOrderBuilder::class),
        );
    }

    public function testRecurringCreatesAndCapturesAnOrderWithoutPatchingIt(): void
    {
        if (!\class_exists(SubscriptionDefinition::class)) {
            static::markTestSkipped('Commercial is not available');
        }

        $context = Context::createDefaultContext();

        $subscription = new SubscriptionEntity();
        $subscription->setId('subscriptionId');
        $subscription->setNextSchedule(new \DateTime());
        $subscriptions = new SubscriptionCollection([$subscription]);

        $paypalOrder = $this->createOrderObject();
        $order = new OrderEntity();
        $order->setSalesChannelId(TestDefaults::SALES_CHANNEL);
        $transaction = new OrderTransactionEntity();
        $transaction->setId('orderTransactionId');
        $transaction->setCustomFields([
            SwagPayPal::ORDER_TRANSACTION_CUSTOM_FIELDS_PAYPAL_ORDER_ID => 'paypalOrderId',
        ]);
        $transaction->setOrder($order);

        $this->orderTransactionRepository->addSearch([$transaction]);

        /** @deprecated tag:v11.0.0 - Condition will always be true */
        if (\class_exists(SubscriptionsRecurringDataStruct::class)) {
            $recurring = new SubscriptionsRecurringDataStruct($subscriptions);
            $paymentTransaction = new PaymentTransactionStruct('orderTransactionId', null, $recurring);
        } else {
            $recurring = new SubscriptionRecurringDataStruct($subscription);
            $paymentTransaction = new PaymentTransactionStruct('orderTransactionId', null, $recurring);
        }

        $this->vaultTokenService
            ->expects($this->once())
            ->method('getSubscriptions')
            ->with($paymentTransaction)
            ->willReturn($subscriptions);

        $this->transactionDataService
            ->expects($this->once())
            ->method('setOrderId')
            ->with(
                $paymentTransaction->getOrderTransactionId(),
                'paypalOrderId',
                PartnerAttributionId::PAYPAL_PPCP,
                TestDefaults::SALES_CHANNEL,
                $context
            );
        $this->transactionDataService
            ->expects($this->once())
            ->method('setResourceId')
            ->with($paypalOrder, $paymentTransaction->getOrderTransactionId(), $context);

        $this->orderPatchService
            ->expects($this->never())
            ->method('patchOrder');

        $this->settingsValidationService
            ->expects($this->once())
            ->method('validate')
            ->with(TestDefaults::SALES_CHANNEL);

        $this->orderBuilder
            ->expects($this->once())
            ->method('getRecurringOrder')
            ->with($paymentTransaction, static::isInstanceOf(OrderTransactionEntity::class), static::isInstanceOf(OrderEntity::class), $context)
            ->willReturn($paypalOrder);

        $this->orderExecuteService
            ->expects($this->once())
            ->method('createOrder')
            ->with(static::isInstanceOf(OrderTransactionEntity::class), $paypalOrder)
            ->willReturn($paypalOrder);

        $this->orderExecuteService
            ->expects($this->once())
            ->method('captureOrAuthorizeOrder')
            ->with($paymentTransaction->getOrderTransactionId(), $paypalOrder)
            ->willReturn($paypalOrder);

        $this->handler->recurring(
            $paymentTransaction,
            $context,
        );
    }

    public function testRecurringWithoutSubscription(): void
    {
        $salesChannelContext = Generator::generateSalesChannelContext();

        $transaction = new OrderTransactionEntity();
        $transaction->setId('orderTransactionId');
        $paymentTransaction = new PaymentTransactionStruct(
            'orderTransactionId',
            null,
            null,
        );

        $this->vaultTokenService
            ->expects($this->once())
            ->method('getSubscriptions')
            ->with($paymentTransaction)
            ->willReturn(null);

        $this->expectException(PaymentException::class);
        $this->expectExceptionMessageMatches('/\A' . \preg_quote('The recurring capture process was interrupted due to the following error:
Subscription not found', '/') . '\z/');
        $this->handler->recurring(
            $paymentTransaction,
            $salesChannelContext->getContext(),
        );
    }

    protected function getPaymentHandlerClassName(): string
    {
        return VenmoHandler::class;
    }

    protected function createPaymentHandler(array $settings = [], ?OrderResource $orderResource = null): AbstractPaymentMethodHandler
    {
        $systemConfig = self::createSystemConfigServiceMock($settings);
        $logger = $this->createPayPalLogger();
        $orderResource ??= static::createStub(OrderResource::class);
        $orderTransactionStateHandler = new OrderTransactionStateHandler($this->stateMachineRegistry);
        /** @var StaticEntityRepository<VaultTokenCollection> $vaultTokenRepository */
        $vaultTokenRepository = new StaticEntityRepository([new VaultTokenCollection()], new VaultTokenDefinition());

        /** @var StaticEntityRepository<CustomerCollection> $customerRepository */
        $customerRepository = new StaticEntityRepository([], new CustomerDefinition());

        $handler = new VenmoHandler(
            new SettingsValidationService($systemConfig, new NullLogger(), new TestModeScope()),
            $this->stateMachineRegistry,
            new OrderExecuteService(
                $orderResource,
                $orderTransactionStateHandler,
                new OrderNumberPatchBuilder(),
                $logger
            ),
            new OrderPatchService(
                $systemConfig,
                new PurchaseUnitPatchBuilder(
                    new PurchaseUnitProvider(
                        new AmountProvider(new PriceFormatter()),
                        new AddressProvider(),
                        $this->createCustomIdProvider(),
                        $systemConfig
                    ),
                    new ItemListProvider(
                        new PriceFormatter(),
                        static::createStub(EventDispatcherInterface::class),
                        new NullLogger(),
                    ),
                ),
                $orderResource,
            ),
            new TransactionDataService(
                $this->orderTransactionRepo,
                new CredentialsUtil($systemConfig, new TestModeScope()),
                static::createStub(\Swag\PayPal\Checkout\Payment\Service\OrderTransactionService::class),
            ),
            $orderResource,
            new VaultTokenService(
                $vaultTokenRepository,
                $customerRepository,
                null,
                new TestModeScope(),
            ),
            $this->orderTransactionRepo,
            $logger,
            new TestModeScope(),
            static::createStub(VenmoOrderBuilder::class),
        );

        return $handler;
    }

    private function createOrderObject(): Order
    {
        $order = new Order();
        $order->setId('paypalOrderId');

        $venmo = new Venmo();
        $paymentSource = new PaymentSource();
        $paymentSource->setVenmo($venmo);

        $order->setPaymentSource($paymentSource);

        return $order;
    }
}
