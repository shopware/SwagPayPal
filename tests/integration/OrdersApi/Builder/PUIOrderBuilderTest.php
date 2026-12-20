<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Integration\OrdersApi\Builder;

use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Shopware\Core\Checkout\Customer\Exception\AddressNotFoundException;
use Shopware\Core\Checkout\Payment\Cart\PaymentTransactionStruct;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\IntegrationTestBehaviour;
use Shopware\Core\System\Country\Aggregate\CountryState\CountryStateEntity;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Swag\PayPal\Checkout\PUI\Exception\MissingBirthdayException;
use Swag\PayPal\Checkout\PUI\Exception\MissingPhoneNumberException;
use Swag\PayPal\Checkout\SalesChannel\CreateOrderRoute;
use Swag\PayPal\OrdersApi\Builder\PUIOrderBuilder;
use Swag\PayPal\OrdersApi\Builder\Util\AddressProvider;
use Swag\PayPal\OrdersApi\Builder\Util\AmountProvider;
use Swag\PayPal\OrdersApi\Builder\Util\CustomIdProvider;
use Swag\PayPal\OrdersApi\Builder\Util\ItemListProvider;
use Swag\PayPal\OrdersApi\Builder\Util\PurchaseUnitProvider;
use Swag\PayPal\Setting\Settings;
use Swag\PayPal\Test\Integration\Helper\PaymentTransactionTrait;
use Swag\PayPal\Test\Unit\_fixtures\ConstantsForTesting;
use Swag\PayPal\Test\Unit\Mock\Setting\Service\SystemConfigServiceMock;
use Swag\PayPal\Util\LocaleCodeProvider;
use Swag\PayPal\Util\PriceFormatter;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * @internal
 */
#[Package('checkout')]
class PUIOrderBuilderTest extends TestCase
{
    use IntegrationTestBehaviour;
    use PaymentTransactionTrait;

    private const TEST_FIRST_NAME = 'FirstName';
    private const TEST_LAST_NAME = 'LastName';
    private const STATE_SHORT_CODE = 'NRW';
    private const ADDRESS_LINE_1 = 'Test address line 1';

    public function testGetOrderBuildsTheShippingAndPayUponInvoiceSource(): void
    {
        $orderBuilder = $this->createPUIOrderBuilder();
        $order = $this->createOrderEntity(ConstantsForTesting::VALID_ORDER_ID);
        $orderTransaction = $this->createOrderTransaction();
        $paymentTransaction = new PaymentTransactionStruct($orderTransaction->getId());

        $countryState = new CountryStateEntity();
        $countryState->setShortCode(self::STATE_SHORT_CODE);

        $order = $orderBuilder->getOrder(
            $paymentTransaction,
            $orderTransaction,
            $order,
            Context::createDefaultContext(),
            new Request(),
        );

        $shipping = $order->getPurchaseUnits()->first()?->getShipping();
        static::assertSame(
            \sprintf('%s %s', self::TEST_FIRST_NAME, self::TEST_LAST_NAME),
            $shipping?->getName()->getFullName()
        );
        static::assertSame(self::ADDRESS_LINE_1, $shipping->getAddress()->getAddressLine2());
        static::assertSame(self::STATE_SHORT_CODE, $shipping->getAddress()->getAdminArea1());
        $paymentSource = $order->getPaymentSource();
        static::assertNotNull($paymentSource);
        $payUponInvoice = $paymentSource->getPayUponInvoice();
        static::assertNotNull($payUponInvoice);
        static::assertSame((new \DateTime('-30 years'))->format('Y-m-d'), $payUponInvoice->getBirthDate());
        static::assertSame('41', $payUponInvoice->getPhone()->getCountryCode());
        static::assertSame('01234956789', $payUponInvoice->getPhone()->getNationalNumber());
    }

    public function testGetOrderUsesRequestReturnUrls(): void
    {
        $orderBuilder = $this->createPUIOrderBuilder();
        $order = $this->createOrderEntity(ConstantsForTesting::VALID_ORDER_ID);
        $orderTransaction = $this->createOrderTransaction();
        $paymentTransaction = new PaymentTransactionStruct($orderTransaction->getId());

        $order = $orderBuilder->getOrder(
            $paymentTransaction,
            $orderTransaction,
            $order,
            Context::createDefaultContext(),
            new Request([], [
                CreateOrderRoute::RETURN_URL => 'https://example.test/paypal/restore-context/token',
                CreateOrderRoute::CANCEL_URL => 'https://example.test/paypal/restore-context/token',
            ]),
        );

        $experienceContext = $order->getPaymentSource()?->getPayUponInvoice()?->getExperienceContext();
        static::assertNotNull($experienceContext);

        static::assertSame('https://example.test/paypal/restore-context/token', $experienceContext->getReturnUrl());
        static::assertSame('https://example.test/paypal/restore-context/token', $experienceContext->getCancelUrl());
    }

    public function testGetOrderNoBillingAddress(): void
    {
        $orderBuilder = $this->createPUIOrderBuilder();
        $order = $this->createOrderEntity(ConstantsForTesting::VALID_ORDER_ID);
        $orderTransaction = $this->createOrderTransaction();
        $paymentTransaction = new PaymentTransactionStruct($orderTransaction->getId());

        $order->assign(['billingAddress' => null]);

        $this->expectException(AddressNotFoundException::class);
        $this->expectExceptionMessageMatches('/Customer address with id "[a-z0-9]*" not found/');
        $orderBuilder->getOrder(
            $paymentTransaction,
            $orderTransaction,
            $order,
            Context::createDefaultContext(),
            new Request(),
        );
    }

    public function testGetOrderNoBirthday(): void
    {
        $orderBuilder = $this->createPUIOrderBuilder();
        $order = $this->createOrderEntity(ConstantsForTesting::VALID_ORDER_ID);
        $orderTransaction = $this->createOrderTransaction();
        $paymentTransaction = new PaymentTransactionStruct($orderTransaction->getId());

        $order->getOrderCustomer()?->getCustomer()?->assign(['birthday' => null]);

        $this->expectException(MissingBirthdayException::class);
        $this->expectExceptionMessageMatches('/Birthday is required for PUI for customer "[a-z0-9]*"/');
        $orderBuilder->getOrder(
            $paymentTransaction,
            $orderTransaction,
            $order,
            Context::createDefaultContext(),
            new Request(),
        );
    }

    public function testGetOrderNoPhoneNumber(): void
    {
        $orderBuilder = $this->createPUIOrderBuilder();
        $order = $this->createOrderEntity(ConstantsForTesting::VALID_ORDER_ID);
        $orderTransaction = $this->createOrderTransaction();
        $paymentTransaction = new PaymentTransactionStruct($orderTransaction->getId());

        $billingAddress = $order->getBillingAddress();
        static::assertNotNull($billingAddress);
        $billingAddress->assign(['phoneNumber' => null]);

        $this->expectException(MissingPhoneNumberException::class);
        $this->expectExceptionMessageMatches('/Phone Number is required for PUI for order address "[a-z0-9]*"/');
        $orderBuilder->getOrder(
            $paymentTransaction,
            $orderTransaction,
            $order,
            Context::createDefaultContext(),
            new Request(),
        );
    }

    public function testGetOrderPrefix(): void
    {
        $order = $this->createOrderEntity(ConstantsForTesting::VALID_ORDER_ID);
        $orderTransaction = $this->createOrderTransaction();
        $paymentTransaction = new PaymentTransactionStruct($orderTransaction->getId());

        $settings = SystemConfigServiceMock::createWithoutCredentials();
        $settings->set(Settings::ORDER_NUMBER_PREFIX, 'foo');
        $settings->set(Settings::ORDER_NUMBER_SUFFIX, 'bar');
        $order = $this->createPUIOrderBuilder($settings)->getOrder(
            $paymentTransaction,
            $orderTransaction,
            $order,
            Context::createDefaultContext(),
            new Request(),
        );

        $invoiceId = $order->getPurchaseUnits()->first()?->getInvoiceId();
        static::assertIsString($invoiceId);
        static::assertStringStartsWith('foo', $invoiceId);
        static::assertStringEndsWith('bar', $invoiceId);
    }

    private function createPUIOrderBuilder(?SystemConfigService $systemConfig = null): PUIOrderBuilder
    {
        $systemConfig = $systemConfig ?? SystemConfigServiceMock::createWithCredentials();

        $priceFormatter = new PriceFormatter();
        $amountProvider = new AmountProvider($priceFormatter);
        $addressProvider = new AddressProvider();
        $customIdProvider = static::createStub(CustomIdProvider::class);

        return new PUIOrderBuilder(
            $systemConfig,
            new PurchaseUnitProvider($amountProvider, $addressProvider, $customIdProvider, $systemConfig),
            $addressProvider,
            $this->getContainer()->get(LocaleCodeProvider::class),
            new ItemListProvider($priceFormatter, $this->createMock(EventDispatcherInterface::class), new NullLogger()),
        );
    }
}
