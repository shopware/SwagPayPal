<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Integration\Checkout\ExpressCheckout\SalesChannel;

use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Checkout\Cart\LineItem\LineItem;
use Shopware\Core\Checkout\Cart\Price\Struct\CartPrice;
use Shopware\Core\Checkout\Cart\SalesChannel\CartService;
use Shopware\Core\Checkout\Cart\Tax\Struct\CalculatedTaxCollection;
use Shopware\Core\Checkout\Cart\Tax\Struct\TaxRuleCollection;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\IntegrationTestBehaviour;
use Shopware\Core\PlatformRequest;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Shopware\PayPalSDK\Struct\V2\Order;
use Shopware\PayPalSDK\Struct\V2\Order\PurchaseUnit;
use Shopware\PayPalSDK\Struct\V2\Order\PurchaseUnit\Item;
use Shopware\PayPalSDK\Struct\V2\Order\PurchaseUnit\ItemCollection;
use Shopware\PayPalSDK\Struct\V2\Order\PurchaseUnitCollection;
use Shopware\Storefront\Framework\Routing\StorefrontRouteScope;
use Swag\PayPal\Checkout\Cart\Service\CartPriceService;
use Swag\PayPal\Checkout\Exception\EmptyCartException;
use Swag\PayPal\Checkout\Exception\OrderZeroValueException;
use Swag\PayPal\Checkout\ExpressCheckout\SalesChannel\ExpressCreateOrderRoute;
use Swag\PayPal\Checkout\ExpressCheckout\Service\ShippingCallbackUrlGenerator;
use Swag\PayPal\Checkout\Payment\Service\VaultTokenService;
use Swag\PayPal\Checkout\SalesChannel\AbstractCreateOrderRoute;
use Swag\PayPal\Checkout\TestMode\TestModeScope;
use Swag\PayPal\OrdersApi\Builder\PayPalOrderBuilder;
use Swag\PayPal\OrdersApi\Builder\Util\AddressProvider;
use Swag\PayPal\OrdersApi\Builder\Util\AmountProvider;
use Swag\PayPal\OrdersApi\Builder\Util\ItemListProvider;
use Swag\PayPal\OrdersApi\Builder\Util\PurchaseUnitProvider;
use Swag\PayPal\RestApi\V2\Resource\OrderResource;
use Swag\PayPal\Setting\Settings;
use Swag\PayPal\Test\Integration\Helper\CheckoutRouteTrait;
use Swag\PayPal\Test\Mock\CustomIdProviderMock;
use Swag\PayPal\Test\Mock\PayPal\Client\_fixtures\V2\CreateOrderCapture;
use Swag\PayPal\Test\Mock\PayPalSDK\ApiContextFactoryMock;
use Swag\PayPal\Test\Mock\PayPalSDK\GatewayTestBehaviour;
use Swag\PayPal\Util\LocaleCodeProvider;
use Swag\PayPal\Util\PriceFormatter;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * @internal
 */
#[Package('checkout')]
class ExpressCreateOrderRouteTest extends TestCase
{
    use CheckoutRouteTrait;
    use GatewayTestBehaviour;
    use IntegrationTestBehaviour;

    public function testCreatePaymentWithZeroValueCart(): void
    {
        $salesChannelContext = $this->getSalesChannelContext();

        $cart = new Cart('token');
        $cart->add(new LineItem('test', LineItem::PRODUCT_LINE_ITEM_TYPE, 'test'));

        $cartService = $this->createMock(CartService::class);
        $cartService->method('getCart')->willReturn($cart);

        $route = new ExpressCreateOrderRoute(
            $cartService,
            $this->getContainer()->get(PayPalOrderBuilder::class),
            new OrderResource(self::orderGateway(), new ApiContextFactoryMock(), new NullLogger()),
            $this->getContainer()->get(CartPriceService::class),
            $this->getContainer()->get(SystemConfigService::class),
            $this->createMock(ShippingCallbackUrlGenerator::class),
            new NullLogger(),
            new TestModeScope(),
        );

        static::expectException(OrderZeroValueException::class);

        $route->createPayPalOrder(new Request(), $salesChannelContext);
    }

    public function testCreatePaymentWithEmptyCart(): void
    {
        $salesChannelContext = $this->getSalesChannelContext();

        $cart = new Cart('token');

        $cartService = $this->createMock(CartService::class);
        $cartService->method('getCart')->willReturn($cart);

        $route = new ExpressCreateOrderRoute(
            $cartService,
            $this->createMock(PayPalOrderBuilder::class),
            new OrderResource(self::orderGateway(), new ApiContextFactoryMock(), new NullLogger()),
            $this->getContainer()->get(CartPriceService::class),
            $this->getContainer()->get(SystemConfigService::class),
            $this->createMock(ShippingCallbackUrlGenerator::class),
            new NullLogger(),
            new TestModeScope(),
        );

        static::expectException(EmptyCartException::class);

        $route->createPayPalOrder(new Request(), $salesChannelContext);

        static::assertNull($this->getClient()->getLast());
    }

    public function testCreatePayment(): void
    {
        $salesChannelContext = $this->getSalesChannelContextWithCart();

        $response = $this->createRoute()->createPayPalOrder(new Request(), $salesChannelContext);

        static::assertSame(Response::HTTP_OK, $response->getStatusCode());
        static::assertSame(CreateOrderCapture::ID, $response->getToken());

        $request = $this->getClient()->getLast();
        static::assertNotNull($request);

        $order = (new Order())->assign($request->getRequestBody() ?? []);

        $experienceContext = $order->getPaymentSource()?->getPaypal()?->getExperienceContext();
        static::assertNotNull($experienceContext);
        static::assertNotNull($experienceContext->getOrderUpdateCallbackConfig());
    }

    public function testCreatePaymentRemovesDigitalGoodsCategory(): void
    {
        $cart = new Cart('token');
        $cart->add(new LineItem('test', LineItem::PRODUCT_LINE_ITEM_TYPE, 'test'));
        $cart->setPrice(new CartPrice(10.0, 10.0, 10.0, new CalculatedTaxCollection(), new TaxRuleCollection(), CartPrice::TAX_STATE_GROSS));

        $cartService = $this->createMock(CartService::class);
        $cartService->method('getCart')->willReturn($cart);

        $digitalItem = new Item();
        $digitalItem->setCategory(Item::CATEGORY_DIGITAL_GOODS);
        $physicalItem = new Item();
        $physicalItem->setCategory(Item::CATEGORY_PHYSICAL_GOODS);
        $purchaseUnit = new PurchaseUnit();
        $purchaseUnit->setItems(new ItemCollection([$digitalItem, $physicalItem]));
        $paypalOrder = new Order();
        $paypalOrder->setPurchaseUnits(new PurchaseUnitCollection([$purchaseUnit]));

        $paypalOrderBuilder = $this->createMock(PayPalOrderBuilder::class);
        $paypalOrderBuilder->method('getOrderFromCart')->willReturn($paypalOrder);

        $route = new ExpressCreateOrderRoute(
            $cartService,
            $paypalOrderBuilder,
            new OrderResource(self::orderGateway(), new ApiContextFactoryMock(), new NullLogger()),
            $this->getContainer()->get(CartPriceService::class),
            $this->getContainer()->get(SystemConfigService::class),
            $this->createMock(ShippingCallbackUrlGenerator::class),
            new NullLogger(),
            new TestModeScope(),
        );

        $route->createPayPalOrder(new Request(), $this->getSalesChannelContext());

        $request = $this->getClient()->getLast();
        static::assertNotNull($request);

        $order = (new Order())->assign($request->getRequestBody() ?? []);

        $items = $order->getPurchaseUnits()->first()?->getItems();
        static::assertNotNull($items);
        static::assertFalse($items->first()?->isset('category'));
        static::assertSame(Item::CATEGORY_PHYSICAL_GOODS, $items->last()?->getCategory());
    }

    public function testTestSessionCreatesThePayPalOrderInTestMode(): void
    {
        $cart = new Cart('token');
        $cart->add(new LineItem('test', LineItem::PRODUCT_LINE_ITEM_TYPE, 'test'));
        $cart->setPrice(new CartPrice(10.0, 10.0, 10.0, new CalculatedTaxCollection(), new TaxRuleCollection(), CartPrice::TAX_STATE_GROSS));

        $cartService = $this->createMock(CartService::class);
        $cartService->method('getCart')->willReturn($cart);

        $paypalOrderBuilder = $this->createMock(PayPalOrderBuilder::class);
        $paypalOrderBuilder->method('getOrderFromCart')->willReturn(new Order());

        $testModeScope = new TestModeScope();
        $orderResource = $this->createMock(OrderResource::class);
        $orderResource
            ->expects($this->once())
            ->method('create')
            ->willReturnCallback(static function () use ($testModeScope): Order {
                static::assertTrue($testModeScope->isActive(), 'A test session must create its PayPal order in the sandbox');

                return (new Order())->assign(['id' => 'paypal-order-id']);
            });

        $route = new ExpressCreateOrderRoute(
            $cartService,
            $paypalOrderBuilder,
            $orderResource,
            $this->getContainer()->get(CartPriceService::class),
            $this->getContainer()->get(SystemConfigService::class),
            $this->createMock(ShippingCallbackUrlGenerator::class),
            new NullLogger(),
            $testModeScope,
        );

        $salesChannelContext = $this->getSalesChannelContext();
        $salesChannelContext->addState(TestModeScope::CONTEXT_STATE);

        static::assertSame('paypal-order-id', $route->createPayPalOrder(new Request(), $salesChannelContext)->getToken());
        static::assertFalse($testModeScope->isActive());
    }

    public function testCreatePaymentUsesRequestReturnUrls(): void
    {
        $salesChannelContext = $this->getSalesChannelContextWithCart();

        $response = $this->createRoute()->createPayPalOrder(new Request([], [
            AbstractCreateOrderRoute::RETURN_URL => 'https://example.test/paypal/return',
            AbstractCreateOrderRoute::CANCEL_URL => 'https://example.test/paypal/cancel',
        ]), $salesChannelContext);

        static::assertSame(Response::HTTP_OK, $response->getStatusCode());
        static::assertSame(CreateOrderCapture::ID, $response->getToken());

        $request = $this->getClient()->getLast();
        static::assertNotNull($request);

        $order = (new Order())->assign($request->getRequestBody() ?? []);

        $experienceContext = $order->getPaymentSource()?->getPaypal()?->getExperienceContext();
        static::assertNotNull($experienceContext);
        static::assertSame('https://example.test/paypal/return', $experienceContext->getReturnUrl());
        static::assertSame('https://example.test/paypal/cancel', $experienceContext->getCancelUrl());
    }

    public function testCreateWithLocalEnvironmentActive(): void
    {
        $salesChannelContext = $this->getSalesChannelContextWithCart();

        $response = $this->createRoute([Settings::IS_LOCAL_ENVIRONMENT => true])->createPayPalOrder(new Request(), $salesChannelContext);

        static::assertSame(Response::HTTP_OK, $response->getStatusCode());
        static::assertSame(CreateOrderCapture::ID, $response->getToken());

        $request = $this->getClient()->getLast();
        static::assertNotNull($request);

        $order = (new Order())->assign($request->getRequestBody() ?? []);

        $experienceContext = $order->getPaymentSource()?->getPaypal()?->getExperienceContext();
        static::assertNotNull($experienceContext);
        static::assertNull($experienceContext->getOrderUpdateCallbackConfig());
    }

    public function testCreateWithShippingCallbackDisabled(): void
    {
        $salesChannelContext = $this->getSalesChannelContextWithCart();

        $response = $this->createRoute([Settings::ECS_SHIPPING_CALLBACK_ENABLED => false])->createPayPalOrder(new Request(), $salesChannelContext);

        static::assertSame(Response::HTTP_OK, $response->getStatusCode());
        static::assertSame(CreateOrderCapture::ID, $response->getToken());

        $request = $this->getClient()->getLast();
        static::assertNotNull($request);

        $order = (new Order())->assign($request->getRequestBody() ?? []);

        $experienceContext = $order->getPaymentSource()?->getPaypal()?->getExperienceContext();
        static::assertNotNull($experienceContext);
        static::assertNull($experienceContext->getOrderUpdateCallbackConfig());
    }

    public function testCreateShippingCallbackStoreApi(): void
    {
        $salesChannelContext = $this->getSalesChannelContextWithCart();

        $urlGenerator = $this->createMock(ShippingCallbackUrlGenerator::class);
        $urlGenerator
            ->expects($this->once())
            ->method('generate')
            ->with($salesChannelContext->getSalesChannelId(), $salesChannelContext->getToken(), false)
            ->willReturn('generatedUrl');

        $response = $this->createRoute([], $urlGenerator)->createPayPalOrder(new Request(), $salesChannelContext);

        static::assertSame(Response::HTTP_OK, $response->getStatusCode());
        static::assertSame(CreateOrderCapture::ID, $response->getToken());

        $request = $this->getClient()->getLast();
        static::assertNotNull($request);

        $order = (new Order())->assign($request->getRequestBody() ?? []);

        $experienceContext = $order->getPaymentSource()?->getPaypal()?->getExperienceContext();
        static::assertNotNull($experienceContext);
        static::assertNotNull($experienceContext->getOrderUpdateCallbackConfig());
    }

    public function testCreateShippingCallbackStorefront(): void
    {
        $salesChannelContext = $this->getSalesChannelContextWithCart();

        $urlGenerator = $this->createMock(ShippingCallbackUrlGenerator::class);
        $urlGenerator
            ->expects($this->once())
            ->method('generate')
            ->with($salesChannelContext->getSalesChannelId(), $salesChannelContext->getToken(), true)
            ->willReturn('generatedUrl');

        $request = new Request();
        $request->attributes->set(PlatformRequest::ATTRIBUTE_ROUTE_SCOPE, [StorefrontRouteScope::ID]);

        $response = $this->createRoute([], $urlGenerator)->createPayPalOrder($request, $salesChannelContext);

        static::assertSame(Response::HTTP_OK, $response->getStatusCode());
        static::assertSame(CreateOrderCapture::ID, $response->getToken());

        $request = $this->getClient()->getLast();
        static::assertNotNull($request);

        $order = (new Order())->assign($request->getRequestBody() ?? []);

        $experienceContext = $order->getPaymentSource()?->getPaypal()?->getExperienceContext();
        static::assertNotNull($experienceContext);
        static::assertNotNull($experienceContext->getOrderUpdateCallbackConfig());
    }

    /**
     * @param array<string, mixed> $systemConfigSettings
     */
    private function createRoute(
        array $systemConfigSettings = [],
        ?ShippingCallbackUrlGenerator $urlGenerator = null,
    ): ExpressCreateOrderRoute {
        $systemConfig = $this->createSystemConfigServiceMock([
            Settings::CLIENT_ID => 'testClientId',
            Settings::CLIENT_SECRET => 'testClientSecret',
            Settings::ECS_SHIPPING_CALLBACK_ENABLED => true,
            ...$systemConfigSettings,
        ]);

        $priceFormatter = new PriceFormatter();
        $amountProvider = new AmountProvider($priceFormatter);
        $addressProvider = new AddressProvider();
        $customIdProvider = new CustomIdProviderMock();
        $itemListProvider = new ItemListProvider($priceFormatter, $this->createMock(EventDispatcherInterface::class), new NullLogger());

        $paypalOrderBuilder = new PayPalOrderBuilder(
            $systemConfig,
            new PurchaseUnitProvider($amountProvider, $addressProvider, $customIdProvider, $systemConfig),
            $addressProvider,
            $this->createMock(LocaleCodeProvider::class),
            $itemListProvider,
            $this->createMock(VaultTokenService::class),
        );

        return new ExpressCreateOrderRoute(
            $this->getContainer()->get(CartService::class),
            $paypalOrderBuilder,
            new OrderResource(self::orderGateway(), new ApiContextFactoryMock(), new NullLogger()),
            $this->getContainer()->get(CartPriceService::class),
            $systemConfig,
            $urlGenerator ?? $this->createMock(ShippingCallbackUrlGenerator::class),
            new NullLogger(),
            new TestModeScope(),
        );
    }
}
