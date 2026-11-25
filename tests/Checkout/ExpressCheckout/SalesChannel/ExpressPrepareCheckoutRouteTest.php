<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Checkout\ExpressCheckout\SalesChannel;

use Monolog\Level;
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
use Swag\PayPal\Checkout\Cart\Service\CartPriceService;
use Swag\PayPal\Checkout\CheckoutException;
use Swag\PayPal\Checkout\ExpressCheckout\ExpressCheckoutData;
use Swag\PayPal\Checkout\ExpressCheckout\SalesChannel\ExpressPrepareCheckoutRoute;
use Swag\PayPal\Checkout\ExpressCheckout\Service\ExpressCustomerService;
use Swag\PayPal\Checkout\Payment\PayPalPaymentHandler;
use Swag\PayPal\Checkout\Payment\Service\OrderTransactionService;
use Swag\PayPal\RestApi\V2\PaymentStatusV2;
use Swag\PayPal\RestApi\V2\Resource\OrderResource;
use Swag\PayPal\Setting\Settings;
use Swag\PayPal\Test\Helper\CheckoutRouteTrait;
use Swag\PayPal\Test\Helper\OrderTransactionTrait;
use Swag\PayPal\Test\Helper\PayPalLogTrait;
use Swag\PayPal\Test\Mock\PayPal\Client\_fixtures\V2\GetCapturedOrderCapture;
use Swag\PayPal\Test\Mock\PayPal\Client\_fixtures\V2\GetOrderCapture;
use Swag\PayPal\Test\Mock\PayPal\Client\PayPalClientFactoryMock;
use Swag\PayPal\Util\Log\Log;
use Swag\PayPal\Util\Log\LogCode;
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
    use PayPalLogTrait;

    public const TEST_PAYMENT_ID_WITHOUT_STATE = 'testPaymentIdWithoutState';
    public const TEST_PAYMENT_ID_WITH_COUNTRY_WITHOUT_STATES = 'testPaymentIdWithCountryWithoutStates';
    public const TEST_PAYMENT_ID_WITH_STATE_NOT_FOUND = 'testPaymentIdWithStateNotFound';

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

    public function testPrepare(): void
    {
        $salesChannelContext = $this->createSalesChannelContextWithCart();

        $this->getContainer()->get(SystemConfigService::class)->set(
            'core.loginRegistration.requireDataProtectionCheckbox',
            true,
            TestDefaults::SALES_CHANNEL
        );

        $request = new Request([], [
            PayPalPaymentHandler::PAYPAL_REQUEST_PARAMETER_TOKEN => GetOrderCapture::ID,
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

        $this->assertPayPalLogged(
            LogCode::EXPRESS_CUSTOMER_CREATED,
            Level::Info,
            [Log::PAYPAL_ORDER_ID => GetOrderCapture::ID, Log::CUSTOMER_ID => $customer->getId(), Log::GUEST => true],
            'Created customer {customerNumber} after the Express Checkout approval',
        );
    }

    public function testPrepareWithoutTokenLogsError(): void
    {
        $salesChannelContext = $this->createSalesChannelContextWithCart();

        try {
            $this->createRoute()->prepareCheckout($salesChannelContext, new Request());
            static::fail('Expected an exception');
        } catch (\Throwable $e) {
            $record = $this->assertPayPalLogged(
                LogCode::EXPRESS_PREPARATION_FAILED,
                Level::Error,
                [],
                'Could not continue the Express Checkout: {errorCode}, the buyer sees an error',
            );
            static::assertSame($e::class, $record->context[Log::EXCEPTION]['class'] ?? null);
        }
    }

    public function testPrepareRejectsPaypalOrderNotApproved(): void
    {
        $salesChannelContext = $this->createSalesChannelContextWithCart();

        $request = new Request([], [
            PayPalPaymentHandler::PAYPAL_REQUEST_PARAMETER_TOKEN => GetCapturedOrderCapture::ID,
        ]);

        $this->expectExceptionObject(CheckoutException::wrongOrderState(PaymentStatusV2::ORDER_APPROVED, PaymentStatusV2::ORDER_COMPLETED));

        $this->createRoute()->prepareCheckout($salesChannelContext, $request);
    }

    public function testPrepareRejectsAlreadyUsedPaypalOrder(): void
    {
        $this->getContainer()->get(OrderTransactionService::class)->reserve(
            GetOrderCapture::ID,
            $this->getTransactionId(Context::createDefaultContext(), $this->getContainer()),
        );

        $salesChannelContext = $this->createSalesChannelContextWithCart();

        $request = new Request([], [
            PayPalPaymentHandler::PAYPAL_REQUEST_PARAMETER_TOKEN => GetOrderCapture::ID,
        ]);

        $this->expectExceptionObject(CheckoutException::paypalOrderAlreadyUsed());

        $this->createRoute()->prepareCheckout($salesChannelContext, $request);
    }

    public function testPrepareWithoutStateFromPayPal(): void
    {
        $this->assertNoState(self::TEST_PAYMENT_ID_WITHOUT_STATE);
    }

    public function testPrepareWithCountryWithoutStates(): void
    {
        $this->assertNoState(self::TEST_PAYMENT_ID_WITH_COUNTRY_WITHOUT_STATES);
    }

    public function testPrepareWithStateNotFound(): void
    {
        $this->assertNoState(self::TEST_PAYMENT_ID_WITH_STATE_NOT_FOUND);
    }

    private function createRoute(?CartService $cartService = null): ExpressPrepareCheckoutRoute
    {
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
                $this->createPayPalLogger()
            ),
            $this->getContainer()->get(OrderTransactionService::class),
            $this->getContainer()->get(SalesChannelContextFactory::class),
            new OrderResource(new PayPalClientFactoryMock(new NullLogger()), $this->createPayPalLogger()),
            $cartService,
            $this->getContainer()->get(CartPriceService::class),
            $this->createPayPalLogger()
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
        $customer = $customerRepo->search($criteria, $context)->first();
        static::assertNotNull($customer);

        return $customer;
    }

    private function assertNoState(string $testPaypalOrderId): void
    {
        $salesChannelContext = $this->createSalesChannelContextWithCart();

        $request = new Request([], [
            PayPalPaymentHandler::PAYPAL_REQUEST_PARAMETER_TOKEN => $testPaypalOrderId,
        ]);

        $response = $this->createRoute()->prepareCheckout($salesChannelContext, $request);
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
