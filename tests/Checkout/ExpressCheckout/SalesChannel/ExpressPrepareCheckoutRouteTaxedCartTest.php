<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Checkout\ExpressCheckout\SalesChannel;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Shopware\Core\Checkout\Cart\AbstractCartPersister;
use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Checkout\Cart\CartCalculator;
use Shopware\Core\Checkout\Cart\CartFactory;
use Shopware\Core\Checkout\Cart\LineItem\LineItem;
use Shopware\Core\Checkout\Cart\SalesChannel\AbstractCartDeleteRoute;
use Shopware\Core\Checkout\Cart\SalesChannel\AbstractCartItemAddRoute;
use Shopware\Core\Checkout\Cart\SalesChannel\AbstractCartItemRemoveRoute;
use Shopware\Core\Checkout\Cart\SalesChannel\AbstractCartItemUpdateRoute;
use Shopware\Core\Checkout\Cart\SalesChannel\AbstractCartLoadRoute;
use Shopware\Core\Checkout\Cart\SalesChannel\AbstractCartOrderRoute;
use Shopware\Core\Checkout\Cart\SalesChannel\CartResponse;
use Shopware\Core\Checkout\Cart\SalesChannel\CartService;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\System\SalesChannel\Context\AbstractSalesChannelContextFactory;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\System\SalesChannel\SalesChannelEntity;
use Shopware\PayPalSDK\Struct\V2\Order;
use Swag\PayPal\Checkout\Cart\Service\CartPriceService;
use Swag\PayPal\Checkout\ExpressCheckout\ExpressCheckoutData;
use Swag\PayPal\Checkout\ExpressCheckout\SalesChannel\ExpressPrepareCheckoutRoute;
use Swag\PayPal\Checkout\ExpressCheckout\Service\ExpressCustomerService;
use Swag\PayPal\RestApi\V2\Resource\OrderResource;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(ExpressPrepareCheckoutRoute::class)]
class ExpressPrepareCheckoutRouteTaxedCartTest extends TestCase
{
    public function testPrepareLoadsTaxedCartThroughCartLoadRoute(): void
    {
        $salesChannel = new SalesChannelEntity();
        $salesChannel->setId('sales-channel-id');

        $salesChannelContext = $this->createMock(SalesChannelContext::class);
        $salesChannelContext
            ->method('getSalesChannel')
            ->willReturn($salesChannel);

        $newToken = 'new-context-token';
        $cart = new Cart($newToken);
        $cart->add(new LineItem('test', LineItem::PRODUCT_LINE_ITEM_TYPE, 'test'));

        $newSalesChannelContext = $this->createMock(SalesChannelContext::class);
        $newSalesChannelContext
            ->method('getToken')
            ->willReturn($newToken);

        $expressCustomerService = $this->createMock(ExpressCustomerService::class);
        $expressCustomerService
            ->expects($this->once())
            ->method('loginCustomer')
            ->willReturn($newToken);

        $salesChannelContextFactory = $this->createMock(AbstractSalesChannelContextFactory::class);
        $salesChannelContextFactory
            ->expects($this->once())
            ->method('create')
            ->with($newToken, $salesChannel->getId())
            ->willReturn($newSalesChannelContext);

        $orderResource = $this->createMock(OrderResource::class);
        $orderResource
            ->expects($this->once())
            ->method('get')
            ->with('paypal-order-id', $salesChannel->getId())
            ->willReturn(new Order());

        $cartPriceService = $this->createMock(CartPriceService::class);
        $cartPriceService
            ->expects($this->once())
            ->method('validateProcessable')
            ->with($cart, $newSalesChannelContext);

        $route = new ExpressPrepareCheckoutRoute(
            $expressCustomerService,
            $salesChannelContextFactory,
            $orderResource,
            $this->createTaxedCartService($cart, $salesChannelContext, $newSalesChannelContext),
            $cartPriceService,
            new NullLogger(),
        );

        $response = $route->prepareCheckout($salesChannelContext, new Request([], [
            ExpressPrepareCheckoutRoute::PAYPAL_REQUEST_PARAMETER_TOKEN => 'paypal-order-id',
        ]));

        static::assertSame($newToken, $response->getToken());
        static::assertInstanceOf(
            ExpressCheckoutData::class,
            $cart->getExtension(ExpressPrepareCheckoutRoute::PAYPAL_EXPRESS_CHECKOUT_CART_EXTENSION_ID)
        );
    }

    private function createTaxedCartService(
        Cart $cart,
        SalesChannelContext $salesChannelContext,
        SalesChannelContext $newSalesChannelContext,
    ): CartService {
        $persister = $this->createMock(AbstractCartPersister::class);
        $persister
            ->expects($this->once())
            ->method('save')
            ->with($cart, $newSalesChannelContext);

        $calculator = $this->createMock(CartCalculator::class);
        $calculator
            ->expects($this->once())
            ->method('calculate')
            ->willReturn($cart);

        $cartLoadRoute = $this->createMock(AbstractCartLoadRoute::class);
        $cartLoadRoute
            ->expects($this->once())
            ->method('load')
            ->with(
                static::callback(static function (Request $request) use ($cart): bool {
                    static::assertSame($cart->getToken(), $request->query->get('token'));
                    static::assertTrue($request->query->getBoolean('taxed'));

                    return true;
                }),
                $salesChannelContext,
            )
            ->willReturn(new CartResponse($cart));

        $cartService = new CartService(
            $persister,
            $this->createMock(EventDispatcherInterface::class),
            $calculator,
            $cartLoadRoute,
            $this->createMock(AbstractCartDeleteRoute::class),
            $this->createMock(AbstractCartItemAddRoute::class),
            $this->createMock(AbstractCartItemUpdateRoute::class),
            $this->createMock(AbstractCartItemRemoveRoute::class),
            $this->createMock(AbstractCartOrderRoute::class),
            $this->createMock(CartFactory::class),
        );

        // resolving the sales channel context already cached an untaxed cart for this token
        $cartService->setCart(new Cart($cart->getToken()));

        return $cartService;
    }
}
