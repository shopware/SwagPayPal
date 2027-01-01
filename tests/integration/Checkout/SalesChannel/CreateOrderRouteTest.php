<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Integration\Checkout\SalesChannel;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Shopware\Core\Checkout\Cart\Exception\CustomerNotLoggedInException;
use Shopware\Core\Checkout\Cart\SalesChannel\CartService;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionCollection;
use Shopware\Core\Checkout\Order\OrderCollection;
use Shopware\Core\Checkout\Order\SalesChannel\AbstractSetPaymentOrderRoute;
use Shopware\Core\Checkout\Payment\Cart\PaymentTransactionStructFactory;
use Shopware\Core\Checkout\Payment\PaymentException;
use Shopware\Core\Checkout\Payment\PaymentMethodCollection;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\ShopwareHttpException;
use Shopware\Core\Framework\Test\TestCaseBase\IntegrationTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\SalesChannelEntity;
use Shopware\Core\Test\Generator;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;
use Shopware\PayPalSDK\Struct\V2\Order;
use Swag\PayPal\Checkout\Payment\Service\VaultTokenService;
use Swag\PayPal\Checkout\SalesChannel\CreateOrderRoute;
use Swag\PayPal\Checkout\TestMode\CustomerOrderLoader;
use Swag\PayPal\Checkout\TestMode\TestModeScope;
use Swag\PayPal\OrdersApi\Builder\ACDCOrderBuilder;
use Swag\PayPal\OrdersApi\Builder\ApplePayOrderBuilder;
use Swag\PayPal\OrdersApi\Builder\GooglePayOrderBuilder;
use Swag\PayPal\OrdersApi\Builder\Util\AddressProvider;
use Swag\PayPal\OrdersApi\Builder\Util\AmountProvider;
use Swag\PayPal\OrdersApi\Builder\Util\CustomIdProvider;
use Swag\PayPal\OrdersApi\Builder\Util\ItemListProvider;
use Swag\PayPal\OrdersApi\Builder\Util\PurchaseUnitProvider;
use Swag\PayPal\OrdersApi\Builder\VenmoOrderBuilder;
use Swag\PayPal\RestApi\V2\Resource\OrderResource;
use Swag\PayPal\Setting\Settings;
use Swag\PayPal\Test\Integration\Helper\PaymentTransactionTrait;
use Swag\PayPal\Test\Integration\Helper\SalesChannelContextTrait;
use Swag\PayPal\Test\Integration\Helper\ServicesTrait;
use Swag\PayPal\Test\Unit\_fixtures\RestApi\V2\CreateOrderCapture;
use Swag\PayPal\Util\LocaleCodeProvider;
use Swag\PayPal\Util\PriceFormatter;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * @internal
 */
#[Package('checkout')]
class CreateOrderRouteTest extends TestCase
{
    use IntegrationTestBehaviour;
    use PaymentTransactionTrait;
    use SalesChannelContextTrait;
    use ServicesTrait;

    /**
     * @var StaticEntityRepository<OrderCollection>
     */
    private StaticEntityRepository $orderRepository;

    private CreateOrderRoute $route;

    private MockObject&AbstractSetPaymentOrderRoute $paymentOrderRoute;

    private ?Order $createdOrder = null;

    protected function setUp(): void
    {
        $this->orderRepository = new StaticEntityRepository([]);
        $systemConfig = self::createSystemConfigServiceMock([
            Settings::CLIENT_ID => 'testClientId',
            Settings::CLIENT_SECRET => 'testClientSecret',
        ]);

        $priceFormatter = new PriceFormatter();
        $amountProvider = new AmountProvider($priceFormatter);
        $addressProvider = new AddressProvider();
        $customIdProvider = static::createStub(CustomIdProvider::class);
        $itemListProvider = new ItemListProvider($priceFormatter, static::createStub(EventDispatcherInterface::class), new NullLogger());

        $acdcOrderBuilder = new ACDCOrderBuilder(
            $systemConfig,
            new PurchaseUnitProvider($amountProvider, $addressProvider, $customIdProvider, $systemConfig),
            $addressProvider,
            static::createStub(LocaleCodeProvider::class),
            $itemListProvider,
            static::createStub(VaultTokenService::class),
        );

        $venmoOrderBuilder = new VenmoOrderBuilder(
            $systemConfig,
            new PurchaseUnitProvider($amountProvider, $addressProvider, $customIdProvider, $systemConfig),
            $addressProvider,
            static::createStub(LocaleCodeProvider::class),
            $itemListProvider,
            static::createStub(VaultTokenService::class),
        );

        $applePayOrderBuilder = new ApplePayOrderBuilder(
            $systemConfig,
            new PurchaseUnitProvider($amountProvider, $addressProvider, $customIdProvider, $systemConfig),
            $addressProvider,
            static::createStub(LocaleCodeProvider::class),
            $itemListProvider
        );

        $googlePayOrderBuilder = new GooglePayOrderBuilder(
            $systemConfig,
            new PurchaseUnitProvider($amountProvider, $addressProvider, $customIdProvider, $systemConfig),
            $addressProvider,
            static::createStub(LocaleCodeProvider::class),
            $itemListProvider,
        );

        $orderResource = static::createStub(OrderResource::class);
        $orderResource->method('create')->willReturnCallback(function (Order $order): Order {
            $this->createdOrder = $order;

            return (new Order())->assign(CreateOrderCapture::get());
        });

        $this->route = new CreateOrderRoute(
            $this->getContainer()->get(CartService::class),
            $this->orderRepository,
            $this->createOrderBuilder($systemConfig),
            $acdcOrderBuilder,
            $applePayOrderBuilder,
            $googlePayOrderBuilder,
            $venmoOrderBuilder,
            $orderResource,
            new NullLogger(),
            new PaymentTransactionStructFactory(),
            $this->paymentOrderRoute = $this->createMock(AbstractSetPaymentOrderRoute::class),
            new TestModeScope(),
            new CustomerOrderLoader($this->orderRepository),
        );
    }

    #[DataProvider('dataProviderTestCreatePayment')]
    public function testCreatePaymentReturnsTheTokenOfTheCreatedPayPalOrder(bool $withCartLineItems): void
    {
        $salesChannelContext = $this->createSalesChannelContext(
            $this->getContainer(),
            new PaymentMethodCollection(),
            null,
            true,
            false,
            $withCartLineItems
        );

        $response = $this->route->createPayPalOrder($salesChannelContext, new Request());

        static::assertSame(Response::HTTP_OK, $response->getStatusCode());
        static::assertSame(CreateOrderCapture::ID, $response->getToken());
    }

    public function testCreatePaymentUsesRequestReturnUrls(): void
    {
        $salesChannelContext = $this->createSalesChannelContext(
            $this->getContainer(),
            new PaymentMethodCollection(),
            null,
            true,
            false,
            true
        );

        $response = $this->route->createPayPalOrder($salesChannelContext, new Request([], [
            CreateOrderRoute::RETURN_URL => 'https://example.test/paypal/restore-context/token',
            CreateOrderRoute::CANCEL_URL => 'https://example.test/paypal/restore-context/token',
        ]));

        static::assertSame(Response::HTTP_OK, $response->getStatusCode());
        static::assertSame(CreateOrderCapture::ID, $response->getToken());

        $experienceContext = $this->createdOrder?->getPaymentSource()?->getPaypal()?->getExperienceContext();
        static::assertNotNull($experienceContext);

        static::assertSame('https://example.test/paypal/restore-context/token', $experienceContext->getReturnUrl());
        static::assertSame('https://example.test/paypal/restore-context/token', $experienceContext->getCancelUrl());
    }

    public function testCreatePaymentWithoutCustomer(): void
    {
        $salesChannelContext = Generator::generateSalesChannelContext();
        $salesChannelContext->assign(['customer' => null]);

        $this->expectException(CustomerNotLoggedInException::class);
        $this->route->createPayPalOrder($salesChannelContext, new Request());
    }

    public function testCreatePaymentWithOrder(): void
    {
        $salesChannelContext = $this->createSalesChannelContext($this->getContainer(), new PaymentMethodCollection());
        $orderId = Uuid::randomHex();
        $request = new Request([], ['orderId' => $orderId], [], [], [], [
            'HTTP_USER_AGENT' => 'Mozilla/5.0 Edit Order App Switch Test',
        ]);

        $this->paymentOrderRoute
            ->expects($this->once())
            ->method('setPayment')
            ->with(
                static::callback(static function (Request $request): bool {
                    static::assertSame('Mozilla/5.0 Edit Order App Switch Test', $request->request->getString(CreateOrderRoute::PAYPAL_BUYER_USER_AGENT));

                    return true;
                }),
                $salesChannelContext,
            );

        $orderEntity = $this->createOrderEntity($orderId);
        $orderTransaction = $this->createOrderTransaction();
        $orderTransaction->setOrderId($orderEntity->getId());
        $orderTransaction->setPaymentMethodId(Uuid::randomHex());
        $orderEntity->setTransactions(new OrderTransactionCollection([$orderTransaction]));
        $salesChannel = new SalesChannelEntity();
        $salesChannel->setId(Uuid::randomHex());
        $orderEntity->setSalesChannel($salesChannel);

        $this->orderRepository->addSearch(new OrderCollection([$orderEntity]), static function (Criteria $criteria) use ($orderEntity): OrderCollection {
            static::assertTrue($criteria->getAssociation('salesChannel')->hasAssociation('domains'));

            return new OrderCollection([$orderEntity]);
        });

        $response = $this->route->createPayPalOrder($salesChannelContext, $request);

        static::assertSame(Response::HTTP_OK, $response->getStatusCode());
        static::assertSame(CreateOrderCapture::ID, $response->getToken());
    }

    public function testCreatePaymentWithoutOrder(): void
    {
        $salesChannelContext = $this->createSalesChannelContext($this->getContainer(), new PaymentMethodCollection());
        $this->orderRepository->addSearch(new OrderCollection());

        $this->paymentOrderRoute
            ->expects($this->never())
            ->method('setPayment');

        $orderId = Uuid::randomHex();
        $request = new Request([], ['orderId' => $orderId]);

        $this->expectException(ShopwareHttpException::class);
        $this->expectExceptionMessageMatches('/Could not find order with id \"' . $orderId . '\"/');
        $this->route->createPayPalOrder($salesChannelContext, $request);
    }

    public function testCreatePaymentWithOrderWithoutTransactions(): void
    {
        $salesChannelContext = $this->createSalesChannelContext($this->getContainer(), new PaymentMethodCollection());

        $this->paymentOrderRoute
            ->expects($this->once())
            ->method('setPayment');

        $orderId = Uuid::randomHex();
        $orderEntity = $this->createOrderEntity($orderId);
        $this->orderRepository->addSearch(new OrderCollection([$orderEntity]), new OrderCollection([$orderEntity]));

        $request = new Request([], ['orderId' => $orderId]);

        $this->expectException(PaymentException::class);
        $this->expectExceptionMessageMatches('/\A' . \preg_quote('The order with id ' . $orderEntity->getId() . ' is invalid or could not be found.', '/') . '\z/');
        $this->route->createPayPalOrder($salesChannelContext, $request);
    }

    public function testCreatePaymentWithOrderWithoutTransaction(): void
    {
        $salesChannelContext = $this->createSalesChannelContext($this->getContainer(), new PaymentMethodCollection());

        $this->paymentOrderRoute
            ->expects($this->once())
            ->method('setPayment');

        $orderId = Uuid::randomHex();
        $orderEntity = $this->createOrderEntity($orderId);
        $orderEntity->setTransactions(new OrderTransactionCollection());
        $this->orderRepository->addSearch(new OrderCollection([$orderEntity]), new OrderCollection([$orderEntity]));

        $request = new Request([], ['orderId' => $orderId]);

        $this->expectException(PaymentException::class);
        $this->expectExceptionMessageMatches('/\A' . \preg_quote('The order with id ' . $orderEntity->getId() . ' is invalid or could not be found.', '/') . '\z/');
        $this->route->createPayPalOrder($salesChannelContext, $request);
    }

    public static function dataProviderTestCreatePayment(): array
    {
        return [[true], [false]];
    }
}
