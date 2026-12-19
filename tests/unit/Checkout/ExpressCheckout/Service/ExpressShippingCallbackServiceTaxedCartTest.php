<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Unit\Checkout\ExpressCheckout\Service;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Shopware\Core\Checkout\Cart\AbstractCartPersister;
use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Checkout\Cart\CartCalculator;
use Shopware\Core\Checkout\Cart\CartFactory;
use Shopware\Core\Checkout\Cart\Delivery\Struct\ShippingLocation;
use Shopware\Core\Checkout\Cart\SalesChannel\AbstractCartDeleteRoute;
use Shopware\Core\Checkout\Cart\SalesChannel\AbstractCartItemAddRoute;
use Shopware\Core\Checkout\Cart\SalesChannel\AbstractCartItemRemoveRoute;
use Shopware\Core\Checkout\Cart\SalesChannel\AbstractCartItemUpdateRoute;
use Shopware\Core\Checkout\Cart\SalesChannel\AbstractCartLoadRoute;
use Shopware\Core\Checkout\Cart\SalesChannel\AbstractCartOrderRoute;
use Shopware\Core\Checkout\Cart\SalesChannel\CartResponse;
use Shopware\Core\Checkout\Cart\SalesChannel\CartService;
use Shopware\Core\Checkout\Customer\Aggregate\CustomerAddress\CustomerAddressEntity;
use Shopware\Core\Checkout\Shipping\ShippingMethodEntity;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Validation\DataBag\RequestDataBag;
use Shopware\Core\System\Country\Aggregate\CountryState\CountryStateEntity;
use Shopware\Core\System\Country\CountryEntity;
use Shopware\Core\System\SalesChannel\Context\AbstractSalesChannelContextFactory;
use Shopware\Core\System\SalesChannel\Entity\SalesChannelRepository;
use Shopware\Core\System\SalesChannel\SalesChannel\AbstractContextSwitchRoute;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\PayPalSDK\Struct\V2\Common\Address;
use Shopware\PayPalSDK\Struct\V2\Order;
use Shopware\PayPalSDK\Struct\V2\Order\PurchaseUnit;
use Shopware\PayPalSDK\Struct\V2\Order\PurchaseUnit\ShippingOption;
use Shopware\PayPalSDK\Struct\V2\Order\PurchaseUnit\ShippingOptionCollection;
use Shopware\PayPalSDK\Struct\V2\Order\PurchaseUnitCollection;
use Shopware\PayPalSDK\Struct\V2\OrderShippingCallback;
use Shopware\Storefront\Checkout\Shipping\BlockedShippingMethodSwitcher;
use Swag\PayPal\Checkout\ExpressCheckout\Service\ExpressShippingCallbackService;
use Swag\PayPal\OrdersApi\Builder\AbstractOrderBuilder;
use Swag\PayPal\OrdersApi\Builder\Util\ShippingOptionsProvider;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(ExpressShippingCallbackService::class)]
class ExpressShippingCallbackServiceTaxedCartTest extends TestCase
{
    public function testCalculationWithoutChangesLoadsTaxedCartThroughCartLoadRoute(): void
    {
        $salesChannelContext = $this->createSalesChannelContext();
        $cart = new Cart('shipping-token');

        $order = new Order();
        $order->setPurchaseUnits(new PurchaseUnitCollection([new PurchaseUnit()]));

        $orderBuilder = $this->createMock(AbstractOrderBuilder::class);
        $orderBuilder
            ->expects($this->once())
            ->method('getOrderFromCart')
            ->with($cart, $salesChannelContext, static::isInstanceOf(RequestDataBag::class))
            ->willReturn($order);

        $shippingOption = new ShippingOption();
        $shippingOption->setId($salesChannelContext->getShippingMethod()->getId());
        $shippingOption->setLabel('Standard');

        $shippingOptionsProvider = $this->createMock(ShippingOptionsProvider::class);
        $shippingOptionsProvider
            ->expects($this->once())
            ->method('getShippingOptions')
            ->with($cart, $salesChannelContext)
            ->willReturn(new ShippingOptionCollection([$shippingOption]));

        $blockedShippingMethodSwitcher = static::createStub(BlockedShippingMethodSwitcher::class);
        $blockedShippingMethodSwitcher
            ->method('switch')
            ->willReturn($salesChannelContext->getShippingMethod());

        $service = new ExpressShippingCallbackService(
            $this->createTaxedCartService($cart, $salesChannelContext),
            static::createStub(SalesChannelRepository::class),
            $orderBuilder,
            $shippingOptionsProvider,
            static::createStub(AbstractContextSwitchRoute::class),
            static::createStub(AbstractSalesChannelContextFactory::class),
            $blockedShippingMethodSwitcher,
            new NullLogger(),
        );

        $result = $service->recalculateCart($this->createCallback(), $salesChannelContext);

        $serialized = \json_decode((string) \json_encode($result, \JSON_THROW_ON_ERROR), true, flags: \JSON_THROW_ON_ERROR);

        static::assertSame(['id', 'purchase_units'], \array_keys($serialized));
        static::assertSame('paypal-order-id', $serialized['id']);
        static::assertSame('default', $serialized['purchase_units'][0]['reference_id']);
        static::assertCount(1, $result->getPurchaseUnits()->first()?->getShippingOptions() ?? []);
    }

    private function createSalesChannelContext(): SalesChannelContext
    {
        $country = new CountryEntity();
        $country->setId('country-id');
        $country->setIso('DE');

        $state = new CountryStateEntity();
        $state->setId('state-id');
        $state->setCountryId($country->getId());
        $state->setCountry($country);
        $state->setShortCode('BE');

        $address = new CustomerAddressEntity();
        $address->setId('address-id');
        $address->setCountryId($country->getId());
        $address->setCountry($country);
        $address->setCountryStateId($state->getId());
        $address->setCountryState($state);

        $shippingMethod = new ShippingMethodEntity();
        $shippingMethod->setId('shipping-method-id');
        $shippingMethod->setName('Standard');

        $salesChannelContext = $this->createMock(SalesChannelContext::class);
        $salesChannelContext
            ->method('getToken')
            ->willReturn('shipping-token');
        $salesChannelContext
            ->method('getShippingLocation')
            ->willReturn(ShippingLocation::createFromAddress($address));
        $salesChannelContext
            ->method('getShippingMethod')
            ->willReturn($shippingMethod);

        return $salesChannelContext;
    }

    private function createCallback(): OrderShippingCallback
    {
        $address = new Address();
        $address->setCountryCode('DE');
        $address->setAdminArea1('BE');

        $purchaseUnit = new PurchaseUnit();
        $purchaseUnit->setReferenceId('default');

        $callback = new OrderShippingCallback();
        $callback->setId('paypal-order-id');
        $callback->setShippingAddress($address);
        $callback->setPurchaseUnits(new PurchaseUnitCollection([$purchaseUnit]));

        return $callback;
    }

    private function createTaxedCartService(
        Cart $cart,
        SalesChannelContext $salesChannelContext,
    ): CartService {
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
            static::createStub(AbstractCartPersister::class),
            static::createStub(EventDispatcherInterface::class),
            static::createStub(CartCalculator::class),
            $cartLoadRoute,
            static::createStub(AbstractCartDeleteRoute::class),
            static::createStub(AbstractCartItemAddRoute::class),
            static::createStub(AbstractCartItemUpdateRoute::class),
            static::createStub(AbstractCartItemRemoveRoute::class),
            static::createStub(AbstractCartOrderRoute::class),
            static::createStub(CartFactory::class),
        );

        // resolving the sales channel context already cached an untaxed cart for this token
        $cartService->setCart(new Cart($cart->getToken()));

        return $cartService;
    }
}
