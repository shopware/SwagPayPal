<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Integration\Checkout\ExpressCheckout\SalesChannel;

use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Shopware\Core\Checkout\Cart\SalesChannel\CartService;
use Shopware\Core\Checkout\Customer\CustomerEntity;
use Shopware\Core\Checkout\Customer\SalesChannel\RegisterRoute;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsAnyFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Sorting\FieldSorting;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\IntegrationTestBehaviour;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextFactory;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Shopware\Core\Test\TestDefaults;
use Shopware\PayPalSDK\Struct\ConstantsV2;
use Shopware\PayPalSDK\Struct\V2\Order;
use Swag\PayPal\Checkout\Cart\Service\CartPriceService;
use Swag\PayPal\Checkout\CheckoutException;
use Swag\PayPal\Checkout\ExpressCheckout\ExpressCheckoutData;
use Swag\PayPal\Checkout\ExpressCheckout\SalesChannel\ExpressPrepareCheckoutRoute;
use Swag\PayPal\Checkout\ExpressCheckout\Service\ExpressCustomerService;
use Swag\PayPal\Checkout\Payment\Service\OrderTransactionService;
use Swag\PayPal\Checkout\TestMode\TestModeScope;
use Swag\PayPal\RestApi\V2\Resource\OrderResource;
use Swag\PayPal\Setting\Settings;
use Swag\PayPal\Test\Integration\Helper\CheckoutRouteTrait;
use Swag\PayPal\Test\Integration\Helper\OrderTransactionTrait;
use Swag\PayPal\Test\Unit\_fixtures\RestApi\V2\GetCapturedOrderCapture;
use Swag\PayPal\Test\Unit\_fixtures\RestApi\V2\GetOrderCapture;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * @internal
 */
#[Package('checkout')]
class ExpressPrepareCheckoutRouteTest extends TestCase
{
    use CheckoutRouteTrait;
    use IntegrationTestBehaviour;
    use OrderTransactionTrait;

    protected function setUp(): void
    {
        $criteria = (new Criteria())->setLimit(2)->addFilter(new EqualsAnyFilter('iso', ['US', 'NL']));
        /** @var list<string> $ids */
        $ids = static::getContainer()->get('country.repository')->searchIds($criteria, Context::createDefaultContext())->getIds();

        $this->getContainer()->get('country.repository')->upsert(\array_map(static fn (string $id) => [
            'id' => $id,
            'salesChannels' => [['id' => TestDefaults::SALES_CHANNEL]],
        ], \array_values($ids)), Context::createDefaultContext());
    }

    public function testPrepareCreatesCustomerFromPayPalOrderAndStoresOrderIdInCart(): void
    {
        $salesChannelContext = $this->createSalesChannelContextWithCart();

        $this->getContainer()->get(SystemConfigService::class)->set(
            'core.loginRegistration.requireDataProtectionCheckbox',
            true,
            TestDefaults::SALES_CHANNEL
        );

        $request = new Request([], [
            ExpressPrepareCheckoutRoute::PAYPAL_REQUEST_PARAMETER_TOKEN => GetOrderCapture::ID,
        ]);

        $response = $this->createRoute($this->getContainer()->get(CartService::class))->prepareCheckout($salesChannelContext, $request);
        $content = $response->getContent();
        static::assertNotFalse($content);

        static::assertSame(Response::HTTP_OK, $response->getStatusCode());
        $customer = $this->assertCustomer($salesChannelContext->getContext());

        static::assertSame(GetOrderCapture::PAYER_NAME_GIVEN_NAME, $customer->getFirstName());
        static::assertSame(GetOrderCapture::PAYER_NAME_SURNAME, $customer->getLastName());

        $addresses = $customer->getAddresses();
        static::assertNotNull($addresses);

        $address = $addresses->first();
        static::assertNotNull($address);

        static::assertSame(GetOrderCapture::PAYER_ADDRESS_ADDRESS_LINE_1, $address->getStreet());
        static::assertSame(GetOrderCapture::PAYER_ADDRESS_ADMIN_AREA_2, $address->getCity());
        $country = $address->getCountry();
        static::assertNotNull($country);
        static::assertSame('USA', $country->getIso3());
        $countryState = $address->getCountryState();
        static::assertNotNull($countryState);
        static::assertSame('New York', $countryState->getName());
        static::assertSame(GetOrderCapture::PAYER_PHONE_NUMBER, $address->getPhoneNumber());

        $cartToken = $response->getToken();
        /** @var ExpressCheckoutData|null $ecsCartExtension */
        $ecsCartExtension = $this->getContainer()->get(CartService::class)->getCart($cartToken, $salesChannelContext)
            ->getExtension(ExpressPrepareCheckoutRoute::PAYPAL_EXPRESS_CHECKOUT_CART_EXTENSION_ID);

        static::assertInstanceOf(ExpressCheckoutData::class, $ecsCartExtension);
        static::assertSame(GetOrderCapture::ID, $ecsCartExtension->getPaypalOrderId());
    }

    public function testPrepareRejectsPaypalOrderNotApproved(): void
    {
        $salesChannelContext = $this->createSalesChannelContextWithCart();

        $request = new Request([], [
            ExpressPrepareCheckoutRoute::PAYPAL_REQUEST_PARAMETER_TOKEN => GetCapturedOrderCapture::ID,
        ]);

        $this->expectExceptionObject(CheckoutException::wrongOrderState(ConstantsV2::ORDER_APPROVED, ConstantsV2::ORDER_COMPLETED));

        $this->createRoute(paypalOrder: (new Order())->assign(GetCapturedOrderCapture::get()))->prepareCheckout($salesChannelContext, $request);
    }

    public function testPrepareRejectsAlreadyUsedPaypalOrder(): void
    {
        $this->getContainer()->get(OrderTransactionService::class)->reserve(
            GetOrderCapture::ID,
            $this->getTransactionId(Context::createDefaultContext(), $this->getContainer()),
        );

        $salesChannelContext = $this->createSalesChannelContextWithCart();

        $request = new Request([], [
            ExpressPrepareCheckoutRoute::PAYPAL_REQUEST_PARAMETER_TOKEN => GetOrderCapture::ID,
        ]);

        $this->expectExceptionObject(CheckoutException::paypalOrderAlreadyUsed());

        $this->createRoute()->prepareCheckout($salesChannelContext, $request);
    }

    public function testPrepareWithoutStateFromPayPal(): void
    {
        $this->assertNoState(['admin_area_1' => null]);
    }

    public function testPrepareWithCountryWithoutStates(): void
    {
        $this->assertNoState(['country_code' => 'NL']);
    }

    public function testPrepareWithStateNotFound(): void
    {
        $this->assertNoState(['admin_area_1' => 'XY']);
    }

    public function testPrepareLooksUpThePayPalOrderOfATestSessionInTestMode(): void
    {
        $salesChannelContext = $this->createSalesChannelContextWithCart();
        $salesChannelContext->addState(TestModeScope::CONTEXT_STATE);

        $testModeScope = new TestModeScope();
        $orderResource = $this->createMock(OrderResource::class);
        $orderResource
            ->expects($this->once())
            ->method('get')
            ->willReturnCallback(static function () use ($testModeScope): Order {
                static::assertTrue($testModeScope->isActive(), 'The PayPal order of a test session must be looked up in the sandbox');

                return (new Order())->assign(GetOrderCapture::get());
            });

        $response = $this->createRoute(orderResourceMock: $orderResource, testModeScope: $testModeScope)->prepareCheckout($salesChannelContext, new Request([], [
            ExpressPrepareCheckoutRoute::PAYPAL_REQUEST_PARAMETER_TOKEN => GetOrderCapture::ID,
        ]));

        static::assertSame(Response::HTTP_OK, $response->getStatusCode());
        static::assertFalse($testModeScope->isActive());
    }

    private function createRoute(
        ?CartService $cartService = null,
        ?Order $paypalOrder = null,
        ?OrderResource $orderResourceMock = null,
        ?TestModeScope $testModeScope = null,
    ): ExpressPrepareCheckoutRoute {
        $paypalOrder ??= (new Order())->assign(GetOrderCapture::get());
        $orderResource = static::createStub(OrderResource::class);
        $orderResource->method('get')->willReturnCallback(static function (string $orderId) use ($paypalOrder): Order {
            static::assertSame($paypalOrder->getId(), $orderId);

            return $paypalOrder;
        });

        $settings = $this->createSystemConfigServiceMock([
            Settings::CLIENT_ID => 'testClientId',
            Settings::CLIENT_SECRET => 'testClientSecret',
        ]);
        if ($cartService === null) {
            $cartService = $this->getContainer()->get(CartService::class);
        }

        $countryRepo = $this->getContainer()->get('sales_channel.country.repository');
        $countryStateRepo = $this->getContainer()->get('country_state.repository');
        $salutationRepo = $this->getContainer()->get('salutation.repository');

        return new ExpressPrepareCheckoutRoute(
            new ExpressCustomerService(
                $this->getContainer()->get(RegisterRoute::class),
                $countryRepo,
                $countryStateRepo,
                $salutationRepo,
                $settings,
                new NullLogger()
            ),
            $this->getContainer()->get(OrderTransactionService::class),
            $this->getContainer()->get(SalesChannelContextFactory::class),
            $orderResourceMock ?? $orderResource,
            $cartService,
            $this->getContainer()->get(CartPriceService::class),
            new NullLogger(),
            $testModeScope ?? new TestModeScope(),
        );
    }

    private function assertCustomer(Context $context): CustomerEntity
    {
        /** @var EntityRepository $customerRepo */
        $customerRepo = $this->getContainer()->get('customer.repository');

        $criteria = (new Criteria())
            ->addFilter(new EqualsFilter('email', GetOrderCapture::PAYER_EMAIL_ADDRESS))
            ->addAssociation('addresses.country')
            ->addAssociation('addresses.countryState')
            ->addSorting(new FieldSorting('createdAt', FieldSorting::DESCENDING));
        /** @var CustomerEntity|null $customer */
        $customer = $customerRepo->search($criteria, $context)->getEntities()->first();
        static::assertNotNull($customer);

        return $customer;
    }

    /**
     * @param array<string, string|null> $shippingAddress
     */
    private function assertNoState(array $shippingAddress): void
    {
        $salesChannelContext = $this->createSalesChannelContextWithCart();

        $request = new Request([], [
            ExpressPrepareCheckoutRoute::PAYPAL_REQUEST_PARAMETER_TOKEN => GetOrderCapture::ID,
        ]);

        $paypalOrder = GetOrderCapture::get();
        $paypalOrder['purchase_units'][0]['shipping']['address'] = \array_merge($paypalOrder['purchase_units'][0]['shipping']['address'], $shippingAddress);

        $response = $this->createRoute(paypalOrder: (new Order())->assign($paypalOrder))->prepareCheckout($salesChannelContext, $request);
        $content = $response->getContent();
        static::assertNotFalse($content);

        static::assertSame(Response::HTTP_OK, $response->getStatusCode());

        $addresses = $this->assertCustomer($salesChannelContext->getContext())->getAddresses();
        static::assertNotNull($addresses);

        $address = $addresses->first();
        static::assertNotNull($address);

        $countryState = $address->getCountryState();
        static::assertNull($countryState);
    }
}
