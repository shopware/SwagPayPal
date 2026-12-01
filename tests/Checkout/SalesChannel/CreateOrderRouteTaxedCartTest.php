<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Checkout\SalesChannel;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Shopware\Core\Checkout\Cart\AbstractCartPersister;
use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Checkout\Cart\CartCalculator;
use Shopware\Core\Checkout\Cart\CartFactory;
use Shopware\Core\Checkout\Cart\SalesChannel\AbstractCartDeleteRoute;
use Shopware\Core\Checkout\Cart\SalesChannel\AbstractCartItemAddRoute;
use Shopware\Core\Checkout\Cart\SalesChannel\AbstractCartItemRemoveRoute;
use Shopware\Core\Checkout\Cart\SalesChannel\AbstractCartItemUpdateRoute;
use Shopware\Core\Checkout\Cart\SalesChannel\AbstractCartOrderRoute;
use Shopware\Core\Checkout\Cart\SalesChannel\CartLoadRoute;
use Shopware\Core\Checkout\Cart\SalesChannel\CartService;
use Shopware\Core\Checkout\Cart\TaxProvider\TaxProviderProcessor;
use Shopware\Core\Checkout\Customer\CustomerEntity;
use Shopware\Core\Checkout\Payment\Cart\AbstractPaymentTransactionStructFactory;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Validation\DataBag\RequestDataBag;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Swag\PayPal\Checkout\SalesChannel\CreateOrderRoute;
use Swag\PayPal\OrdersApi\Builder\ACDCOrderBuilder;
use Swag\PayPal\OrdersApi\Builder\ApplePayOrderBuilder;
use Swag\PayPal\OrdersApi\Builder\GooglePayOrderBuilder;
use Swag\PayPal\OrdersApi\Builder\PayPalOrderBuilder;
use Swag\PayPal\OrdersApi\Builder\VenmoOrderBuilder;
use Swag\PayPal\RestApi\V2\Resource\OrderResource;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(CreateOrderRoute::class)]
class CreateOrderRouteTaxedCartTest extends TestCase
{
    public function testCreatePaymentLoadsTaxedCartThroughCartLoadRoute(): void
    {
        $customer = new CustomerEntity();
        $customer->setId('customer-id');

        $salesChannelContext = $this->createMock(SalesChannelContext::class);
        $salesChannelContext
            ->method('getCustomer')
            ->willReturn($customer);
        $salesChannelContext
            ->method('getToken')
            ->willReturn('create-order-token');

        $cart = new Cart('create-order-token');

        $taxProviderProcessor = $this->createMock(TaxProviderProcessor::class);
        $taxProviderProcessor
            ->expects(static::once())
            ->method('process')
            ->with($cart, $salesChannelContext);

        $exception = new \RuntimeException('stop after taxed cart load');

        $payPalOrderBuilder = $this->createMock(PayPalOrderBuilder::class);
        $payPalOrderBuilder
            ->expects(static::once())
            ->method('getOrderFromCart')
            ->with($cart, $salesChannelContext, static::isInstanceOf(RequestDataBag::class))
            ->willThrowException($exception);

        $route = new CreateOrderRoute(
            $this->createTaxedCartService($cart, $salesChannelContext, $taxProviderProcessor),
            $this->createMock(EntityRepository::class),
            $payPalOrderBuilder,
            $this->createMock(ACDCOrderBuilder::class),
            $this->createMock(ApplePayOrderBuilder::class),
            $this->createMock(GooglePayOrderBuilder::class),
            $this->createMock(VenmoOrderBuilder::class),
            $this->createMock(OrderResource::class),
            new NullLogger(),
            $this->createMock(AbstractPaymentTransactionStructFactory::class),
        );

        static::expectExceptionObject($exception);

        $route->createPayPalOrder($salesChannelContext, new Request());
    }

    private function createTaxedCartService(
        Cart $cart,
        SalesChannelContext $salesChannelContext,
        TaxProviderProcessor $taxProviderProcessor,
    ): CartService {
        $persister = $this->createMock(AbstractCartPersister::class);
        $persister
            ->expects(static::once())
            ->method('load')
            ->with($cart->getToken(), $salesChannelContext)
            ->willReturn($cart);

        $calculator = $this->createMock(CartCalculator::class);
        $calculator
            ->expects(static::once())
            ->method('calculate')
            ->with($cart, $salesChannelContext)
            ->willReturn($cart);

        $cartService = new CartService(
            $persister,
            $this->createMock(EventDispatcherInterface::class),
            $calculator,
            new CartLoadRoute(
                $persister,
                $this->createMock(CartFactory::class),
                $calculator,
                $taxProviderProcessor,
            ),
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
