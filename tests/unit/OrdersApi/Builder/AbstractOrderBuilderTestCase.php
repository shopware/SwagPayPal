<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Unit\OrdersApi\Builder;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Shopware\Commercial\Subscription\Entity\Subscription\SubscriptionDefinition;
use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Checkout\Cart\LineItem\LineItem;
use Shopware\Core\Checkout\Cart\Price\Struct\CalculatedPrice;
use Shopware\Core\Checkout\Cart\Price\Struct\CartPrice;
use Shopware\Core\Checkout\Cart\Tax\Struct\CalculatedTax;
use Shopware\Core\Checkout\Cart\Tax\Struct\CalculatedTaxCollection;
use Shopware\Core\Checkout\Cart\Tax\Struct\TaxRule;
use Shopware\Core\Checkout\Cart\Tax\Struct\TaxRuleCollection;
use Shopware\Core\Checkout\Cart\Transaction\Struct\Transaction;
use Shopware\Core\Checkout\Cart\Transaction\Struct\TransactionCollection;
use Shopware\Core\Checkout\Customer\Aggregate\CustomerAddress\CustomerAddressEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionEntity;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Checkout\Payment\Cart\PaymentTransactionStruct;
use Shopware\Core\Checkout\Payment\Cart\Recurring\RecurringDataStruct;
use Shopware\Core\Checkout\Payment\PaymentException;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Framework\Validation\DataBag\RequestDataBag;
use Shopware\Core\System\SalesChannel\Aggregate\SalesChannelDomain\SalesChannelDomainCollection;
use Shopware\Core\System\SalesChannel\Aggregate\SalesChannelDomain\SalesChannelDomainEntity;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\Test\Generator;
use Shopware\PayPalSDK\Struct\V2\Order\PaymentSource\AbstractPaymentSource;
use Shopware\PayPalSDK\Struct\V2\Order\PaymentSource\Common\ExperienceContext;
use Swag\PayPal\Checkout\Payment\Service\VaultTokenService;
use Swag\PayPal\Checkout\SalesChannel\CreateOrderRoute;
use Swag\PayPal\DataAbstractionLayer\VaultToken\VaultTokenEntity;
use Swag\PayPal\OrdersApi\Builder\AbstractOrderBuilder;
use Swag\PayPal\OrdersApi\Builder\Util\AddressProvider;
use Swag\PayPal\OrdersApi\Builder\Util\AmountProvider;
use Swag\PayPal\OrdersApi\Builder\Util\CustomIdProvider;
use Swag\PayPal\OrdersApi\Builder\Util\ItemListProvider;
use Swag\PayPal\OrdersApi\Builder\Util\PurchaseUnitProvider;
use Swag\PayPal\Setting\Exception\PayPalSettingsInvalidException;
use Swag\PayPal\Setting\Settings;
use Swag\PayPal\Test\Unit\Mock\Setting\Service\SystemConfigServiceMock;
use Swag\PayPal\Test\Unit\OrdersApi\Builder\_fixtures\OrderFixture;
use Swag\PayPal\Util\LocaleCodeProvider;
use Swag\PayPal\Util\PriceFormatter;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * @internal
 */
#[Package('checkout')]
abstract class AbstractOrderBuilderTestCase extends TestCase
{
    protected SystemConfigServiceMock $systemConfig;

    protected PurchaseUnitProvider $purchaseUnitProvider;

    protected LocaleCodeProvider&MockObject $localeCodeProvider;

    protected ItemListProvider $itemListProvider;

    protected VaultTokenService&MockObject $vaultTokenService;

    protected function setUp(): void
    {
        $priceFormatter = new PriceFormatter();
        $amountProvider = new AmountProvider($priceFormatter);
        $customIdProvider = static::createStub(CustomIdProvider::class);

        $addressProvider = new AddressProvider();
        $this->localeCodeProvider = $this->createMock(LocaleCodeProvider::class);
        $this->systemConfig = SystemConfigServiceMock::createWithCredentials();
        $this->purchaseUnitProvider = new PurchaseUnitProvider($amountProvider, $addressProvider, $customIdProvider, $this->systemConfig);
        $this->itemListProvider = new ItemListProvider($priceFormatter, $this->createMock(EventDispatcherInterface::class), new NullLogger());
        $this->vaultTokenService = $this->createMock(VaultTokenService::class);
    }

    public function testGetOrderHasShippingAddressName(): void
    {
        $orderTransaction = OrderFixture::createOrderTransaction();
        $order = OrderFixture::createOrder();
        $paymentTransaction = new PaymentTransactionStruct($orderTransaction->getId());

        $order = $this->getBuilder()->getOrder(
            $paymentTransaction,
            $orderTransaction,
            $order,
            Context::createDefaultContext(),
            new Request(),
        );

        $shipping = $order->getPurchaseUnits()->first()?->getShipping();
        static::assertSame(
            \sprintf('%s %s', OrderFixture::TEST_FIRST_NAME, OrderFixture::TEST_LAST_NAME),
            $shipping?->getName()->getFullName()
        );
        static::assertSame(OrderFixture::ADDRESS_LINE_1, $shipping->getAddress()->getAddressLine2());
        static::assertSame(OrderFixture::STATE_SHORT_CODE, $shipping->getAddress()->getAdminArea1());
    }

    public function testGetOrderNoShippingAddress(): void
    {
        $orderTransaction = OrderFixture::createOrderTransaction();
        $order = OrderFixture::createOrder();
        $order->getDeliveries()?->clear();
        $paymentTransaction = new PaymentTransactionStruct($orderTransaction->getId());

        $order = $this->getBuilder()->getOrder(
            $paymentTransaction,
            $orderTransaction,
            $order,
            Context::createDefaultContext(),
            new Request(),
        );

        static::assertSame(ExperienceContext::SHIPPING_PREFERENCE_NO_SHIPPING, $order->getPaymentSource()?->first($this->getPaymentSourceClass())?->getExperienceContext()?->getShippingPreference());
    }

    public function testGetOrderPrefix(): void
    {
        $orderTransaction = OrderFixture::createOrderTransaction();
        $order = OrderFixture::createOrder();
        $paymentTransaction = new PaymentTransactionStruct($orderTransaction->getId());

        $this->systemConfig->set(Settings::ORDER_NUMBER_PREFIX, 'foo');
        $this->systemConfig->set(Settings::ORDER_NUMBER_SUFFIX, 'bar');
        $order = $this->getBuilder()->getOrder(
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

    public function testGetOrderWithoutTransaction(): void
    {
        $salesChannelContext = $this->createSalesChannelContext();

        $this->expectException(PaymentException::class);
        $this->expectExceptionMessageMatches('/\A' . \preg_quote('The transaction with id  is invalid or could not be found.', '/') . '\z/');
        $this->getBuilder()->getOrderFromCart($this->createCart('', false), $salesChannelContext, new RequestDataBag());
    }

    public function testGetOrderInvalidIntent(): void
    {
        $salesChannelContext = $this->createSalesChannelContext();

        $this->expectException(PayPalSettingsInvalidException::class);
        $this->expectExceptionMessageMatches('/\A' . \preg_quote('Required setting "intent" is missing or invalid', '/') . '\z/');
        $this->systemConfig->set(Settings::INTENT, 'invalidIntent');
        $this->getBuilder()->getOrderFromCart($this->createCart(''), $salesChannelContext, new RequestDataBag());
    }

    public function testGetOrderInvalidLandingPageType(): void
    {
        $salesChannelContext = $this->createSalesChannelContext();

        $this->expectException(PayPalSettingsInvalidException::class);
        $this->expectExceptionMessageMatches('/\A' . \preg_quote('Required setting "landingPage" is missing or invalid', '/') . '\z/');
        $this->systemConfig->set(Settings::LANDING_PAGE, 'invalidLandingPageType');
        $this->getBuilder()->getOrderFromCart($this->createCart(''), $salesChannelContext, new RequestDataBag());
    }

    public function testGetOrderFromCartUsesRequestReturnUrls(): void
    {
        $salesChannelContext = $this->createSalesChannelContext();
        $requestData = new RequestDataBag([
            CreateOrderRoute::RETURN_URL => 'https://example.test/paypal/restore-context/token',
            CreateOrderRoute::CANCEL_URL => 'https://example.test/paypal/restore-context/token',
        ]);

        $order = $this->getBuilder()->getOrderFromCart($this->createCart(''), $salesChannelContext, $requestData);
        $experienceContext = $order->getPaymentSource()?->first($this->getPaymentSourceClass())?->getExperienceContext();
        static::assertNotNull($experienceContext);

        static::assertSame('https://example.test/paypal/restore-context/token', $experienceContext->getReturnUrl());
        static::assertSame('https://example.test/paypal/restore-context/token', $experienceContext->getCancelUrl());
    }

    public function testGetOrderUsesRequestReturnUrls(): void
    {
        $orderTransaction = OrderFixture::createOrderTransaction();
        $order = OrderFixture::createOrder();
        $paymentTransaction = new PaymentTransactionStruct($orderTransaction->getId());

        $order = $this->getBuilder()->getOrder(
            $paymentTransaction,
            $orderTransaction,
            $order,
            Context::createDefaultContext(),
            new Request([], [
                CreateOrderRoute::RETURN_URL => 'https://example.test/paypal/restore-context/token',
                CreateOrderRoute::CANCEL_URL => 'https://example.test/paypal/restore-context/token',
            ]),
        );

        $experienceContext = $order->getPaymentSource()?->first($this->getPaymentSourceClass())?->getExperienceContext();
        static::assertNotNull($experienceContext);

        static::assertSame('https://example.test/paypal/restore-context/token', $experienceContext->getReturnUrl());
        static::assertSame('https://example.test/paypal/restore-context/token', $experienceContext->getCancelUrl());
    }

    /**
     * @param array<string, string> $domainUrls domain URLs by language ID
     */
    #[DataProvider('dataProviderFallbackUrl')]
    public function testGetOrderFromCartUsesSalesChannelDomainAsFallbackUrl(array $domainUrls, string $expectedUrl): void
    {
        $salesChannelContext = $this->createSalesChannelContext();
        $salesChannelContext->getSalesChannel()->setDomains($this->createDomains($domainUrls));

        $order = $this->getBuilder()->getOrderFromCart($this->createCart(''), $salesChannelContext, new RequestDataBag());
        $experienceContext = $order->getPaymentSource()?->first($this->getPaymentSourceClass())?->getExperienceContext();
        static::assertNotNull($experienceContext);

        static::assertSame($expectedUrl, $experienceContext->getReturnUrl());
        static::assertSame($expectedUrl . '?cancel=1', $experienceContext->getCancelUrl());
    }

    /**
     * @param array<string, string> $domainUrls domain URLs by language ID
     */
    #[DataProvider('dataProviderFallbackUrl')]
    public function testGetOrderUsesSalesChannelDomainAsFallbackUrl(array $domainUrls, string $expectedUrl): void
    {
        $orderTransaction = OrderFixture::createOrderTransaction();
        $order = OrderFixture::createOrder();
        $order->getSalesChannel()?->setDomains($this->createDomains($domainUrls));

        $payPalOrder = $this->getBuilder()->getOrder(
            new PaymentTransactionStruct($orderTransaction->getId()),
            $orderTransaction,
            $order,
            Context::createDefaultContext(),
            new Request(),
        );

        $experienceContext = $payPalOrder->getPaymentSource()?->first($this->getPaymentSourceClass())?->getExperienceContext();
        static::assertNotNull($experienceContext);

        static::assertSame($expectedUrl, $experienceContext->getReturnUrl());
        static::assertSame($expectedUrl . '?cancel=1', $experienceContext->getCancelUrl());
    }

    public static function dataProviderFallbackUrl(): \Generator
    {
        yield 'domain of the context language' => [
            [Uuid::randomHex() => 'https://other-language.test', Defaults::LANGUAGE_SYSTEM => 'https://shop.test/en'],
            'https://shop.test/en',
        ];

        yield 'first domain without a domain of the context language' => [
            [Uuid::randomHex() => 'https://first.test', Uuid::randomHex() => 'https://second.test'],
            'https://first.test',
        ];

        yield 'placeholder URL without domains' => [
            [],
            CreateOrderRoute::FAKE_URL,
        ];
    }

    public function testGetOrderWithDisabledSubmitCartConfig(): void
    {
        $cart = $this->createCart('');
        $salesChannelContext = $this->createSalesChannelContext();

        $this->systemConfig->set(Settings::SUBMIT_CART, false);
        $order = $this->getBuilder()->getOrderFromCart($cart, $salesChannelContext, new RequestDataBag());
        $purchaseUnit = $order->getPurchaseUnits()->first();
        static::assertNotNull($purchaseUnit);
        static::assertNull($purchaseUnit->getAmount()->getBreakdown());
    }

    public function testGetOrderWithMismatchingAmount(): void
    {
        $cart = $this->createCartWithLineItem(new CalculatedPrice(5.0, 5.95, new CalculatedTaxCollection(), new TaxRuleCollection()));
        $salesChannelContext = $this->createSalesChannelContext();

        $this->systemConfig->set(Settings::SUBMIT_CART, false);
        $order = $this->getBuilder()->getOrderFromCart($cart, $salesChannelContext, new RequestDataBag());
        $purchaseUnit = $order->getPurchaseUnits()->first();
        static::assertNotNull($purchaseUnit);
        static::assertNull($purchaseUnit->getAmount()->getBreakdown());
        static::assertNull($purchaseUnit->getItems());
    }

    public function testGetOrderFromCartUsesTaxAdjustedCartTotalNotStaleTransactionAmount(): void
    {
        $salesChannelContext = $this->createSalesChannelContext();
        $this->systemConfig->set(Settings::SUBMIT_CART, false);

        // The cart transaction is calculated with the original product taxes, before a tax provider runs.
        $cart = $this->createCart('', true, 10.0, 10.0);
        // A tax provider (e.g. an app with net customer group) then adjusts the cart total. The transaction
        // amount is not refreshed and stays stale - PayPal must be charged the adjusted total nonetheless.
        $cart->setPrice($this->createCartPrice(15.0, 15.0, 15.0));

        $order = $this->getBuilder()->getOrderFromCart($cart, $salesChannelContext, new RequestDataBag());

        $purchaseUnit = $order->getPurchaseUnits()->first();
        static::assertNotNull($purchaseUnit);
        static::assertSame('15.00', $purchaseUnit->getAmount()->getValue());
    }

    public function testGetOrderFromCartWithSubmittedItemsChargesTaxAdjustedTotalAndReconcilesBreakdown(): void
    {
        $salesChannelContext = $this->createSalesChannelContext();
        // SUBMIT_CART is enabled by default in production, so the amount breakdown (items) is built as well.
        $this->systemConfig->set(Settings::SUBMIT_CART, true);

        // Transaction and line item carry the pre-tax-provider amounts.
        $cart = $this->createCart('', true, 10.0, 10.0);
        $cart->add($this->createLineItem(new CalculatedPrice(10.0, 10.0, new CalculatedTaxCollection(), new TaxRuleCollection())));
        // A tax provider raises the cart total afterwards without refreshing the transaction or line items.
        $cart->setPrice($this->createCartPrice(15.0, 15.0, 15.0));

        $order = $this->getBuilder()->getOrderFromCart($cart, $salesChannelContext, new RequestDataBag());

        $purchaseUnit = $order->getPurchaseUnits()->first();
        static::assertNotNull($purchaseUnit);

        $amount = $purchaseUnit->getAmount();
        static::assertSame('15.00', $amount->getValue());

        // The breakdown must still reconcile to the adjusted top-line total (PayPal rejects mismatches).
        $breakdown = $amount->getBreakdown();
        static::assertNotNull($breakdown);
        $itemTotal = $breakdown->getItemTotal();
        $taxTotal = $breakdown->getTaxTotal();
        $shipping = $breakdown->getShipping();
        $handling = $breakdown->getHandling();
        $discount = $breakdown->getDiscount();
        static::assertNotNull($itemTotal);
        static::assertNotNull($taxTotal);
        static::assertNotNull($shipping);
        static::assertNotNull($handling);
        static::assertNotNull($discount);
        $reconciled = (float) $itemTotal->getValue()
            + (float) $taxTotal->getValue()
            + (float) $shipping->getValue()
            + (float) $handling->getValue()
            - (float) $discount->getValue();
        static::assertEqualsWithDelta(15.0, $reconciled, 0.001);
    }

    public function testGetOrderUsesTaxAdjustedOrderTotalNotStaleTransactionAmount(): void
    {
        $this->systemConfig->set(Settings::SUBMIT_CART, false);

        // The order total (860.00) reflects the tax provider adjustment, but the order transaction was
        // persisted with the pre-adjustment amount. PayPal must be charged the order total, not the transaction.
        $order = OrderFixture::createOrder();
        $orderTransaction = OrderFixture::createOrderTransaction();
        $orderTransaction->setAmount(new CalculatedPrice(
            700.0,
            800.0,
            new CalculatedTaxCollection(),
            new TaxRuleCollection()
        ));

        $payPalOrder = $this->getBuilder()->getOrder(
            new PaymentTransactionStruct($orderTransaction->getId()),
            $orderTransaction,
            $order,
            Context::createDefaultContext(),
            new Request(),
        );

        $purchaseUnit = $payPalOrder->getPurchaseUnits()->first();
        static::assertNotNull($purchaseUnit);
        static::assertSame('860.00', $purchaseUnit->getAmount()->getValue());
    }

    public function testGetOrderWithProductWithZeroPrice(): void
    {
        $cart = $this->createCartWithLineItem(new CalculatedPrice(0, 0, new CalculatedTaxCollection(), new TaxRuleCollection()));
        $cart->setPrice($this->createCartPrice(0.0, 0.0, 0.0));
        $salesChannelContext = $this->createSalesChannelContext();
        $order = $this->getBuilder()->getOrderFromCart($cart, $salesChannelContext, new RequestDataBag());

        $paypalOrderItems = $order->getPurchaseUnits()->first()?->getItems()?->getElements();
        static::assertNotNull($paypalOrderItems);
        static::assertNotSame([], $paypalOrderItems);
        static::assertSame('0.00', $paypalOrderItems[0]->getUnitAmount()->getValue());
    }

    public function testGetOrderWithNegativePriceLineItemHasCorrectItemArray(): void
    {
        $salesChannelContext = $this->createSalesChannelContext();

        $cart = $this->createCart('', true, 9.84, 9.84);
        $discount = new CalculatedPrice(-2.5, -2.5, new CalculatedTaxCollection(), new TaxRuleCollection());
        $productPrice = new CalculatedPrice(12.34, 12.34, new CalculatedTaxCollection(), new TaxRuleCollection());
        $cart->add($this->createLineItem($discount, LineItem::PROMOTION_LINE_ITEM_TYPE));
        $cart->add($this->createLineItem($productPrice));

        $order = $this->getBuilder()->getOrderFromCart($cart, $salesChannelContext, new RequestDataBag());

        $paypalOrderItems = $order->getPurchaseUnits()->first()?->getItems()?->getElements();
        static::assertNotNull($paypalOrderItems);
        static::assertNotSame([], $paypalOrderItems);
        static::assertSame(0, \array_keys($paypalOrderItems)[0], 'First array key of the PayPal items array must be 0.');
    }

    public function testLineItemLabelTooLongIsTruncated(): void
    {
        $salesChannelContext = $this->createSalesChannelContext();

        $cart = $this->createCart('', true, 12.34, 12.34);
        $productPrice = new CalculatedPrice(12.34, 12.34, new CalculatedTaxCollection(), new TaxRuleCollection());
        $productName = 'Lorem ipsum dolor sit amet, consetetur sadipscing elitr, sed diam nonumy eirmod tempor invidunt ut labore et dolore magna aliquyam erat, sed diam volu';
        $cartLineItem = $this->createLineItem($productPrice);
        $cartLineItem->setLabel($productName);
        $cart->add($cartLineItem);

        $order = $this->getBuilder()->getOrderFromCart($cart, $salesChannelContext, new RequestDataBag());
        $paypalOrderItems = $order->getPurchaseUnits()->first()?->getItems()?->getElements();
        static::assertNotNull($paypalOrderItems);
        static::assertNotSame([], $paypalOrderItems);
        $expectedItemName = 'Lorem ipsum dolor sit amet, consetetur sadipscing elitr, sed diam nonumy eirmod tempor invidunt ut labore et dolore magn';
        static::assertSame($expectedItemName, $paypalOrderItems[0]->getName());
    }

    public function testLineItemProductNumberTooLongIsTruncated(): void
    {
        $salesChannelContext = $this->createSalesChannelContext();

        $cart = $this->createCart('', true, 12.34, 12.34);
        $productPrice = new CalculatedPrice(12.34, 12.34, new CalculatedTaxCollection(), new TaxRuleCollection());
        $productNumber = 'SW-100000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000';
        $cartLineItem = $this->createLineItem($productPrice);
        $cartLineItem->setPayloadValue('productNumber', $productNumber);
        $cart->add($cartLineItem);

        $order = $this->getBuilder()->getOrderFromCart($cart, $salesChannelContext, new RequestDataBag());
        $paypalOrderItems = $order->getPurchaseUnits()->first()?->getItems()?->getElements();
        static::assertNotNull($paypalOrderItems);
        static::assertNotSame([], $paypalOrderItems);
        $expectedItemSku = 'SW-1000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000';
        static::assertSame($expectedItemSku, $paypalOrderItems[0]->getSku());
    }

    public function testGetOrderFromNetCart(): void
    {
        $salesChannelContext = $this->createSalesChannelContext();
        $productNetPrice = 168.07;
        $productTax = 31.93;
        $taxRate = 19.0;

        $cart = $this->createCart('', true, $productNetPrice, $productNetPrice + $productTax);
        $cart->add($this->createLineItem(new CalculatedPrice($productNetPrice, $productNetPrice, new CalculatedTaxCollection([19 => new CalculatedTax($productTax, 19, $productNetPrice)]), new TaxRuleCollection())));
        $cartPrice = new CartPrice(
            $productNetPrice,
            $productNetPrice + $productTax,
            $productNetPrice,
            new CalculatedTaxCollection([new CalculatedTax($productTax, $taxRate, $productNetPrice)]),
            new TaxRuleCollection([new TaxRule($taxRate)]),
            CartPrice::TAX_STATE_NET
        );
        $cart->setPrice($cartPrice);
        $firstCartTransaction = $cart->getTransactions()->first();
        static::assertNotNull($firstCartTransaction);
        $firstCartTransaction->setAmount(
            new CalculatedPrice(
                $productNetPrice,
                $productNetPrice + $productTax,
                new CalculatedTaxCollection([new CalculatedTax($productTax, $taxRate, $productNetPrice)]),
                new TaxRuleCollection([new TaxRule($taxRate)])
            )
        );

        $order = $this->getBuilder()->getOrderFromCart($cart, $salesChannelContext, new RequestDataBag());
        $breakdown = $order->getPurchaseUnits()->first()?->getAmount()->getBreakdown();
        static::assertNotNull($breakdown);
        $taxTotal = $breakdown->getTaxTotal();
        static::assertNotNull($taxTotal);

        static::assertSame((string) $productTax, $taxTotal->getValue());
    }

    public function testGetOrderRequestsVaultingWithSubscription(): void
    {
        if (!\class_exists(SubscriptionDefinition::class)) {
            static::markTestSkipped('Commercial is not installed');
        }

        $orderTransaction = OrderFixture::createOrderTransaction();
        $order = OrderFixture::createOrder();
        $paymentTransaction = new PaymentTransactionStruct($orderTransaction->getId(), null, new RecurringDataStruct(Uuid::randomHex(), new \DateTime()));

        $this->vaultTokenService->expects($this->once())->method('shouldRequestVaulting')->willReturn(true);
        $this->vaultTokenService->expects($this->once())->method('getTokenForPayment')->willReturn(null);
        $this->vaultTokenService->expects($this->once())->method('requestVaulting');

        $this->getBuilder()->getOrder(
            $paymentTransaction,
            $orderTransaction,
            $order,
            Context::createDefaultContext(),
            new Request(),
        );
    }

    public function testGetOrderRequestsVaultingWithUserRequest(): void
    {
        $orderTransaction = OrderFixture::createOrderTransaction();
        $order = OrderFixture::createOrder();
        $paymentTransaction = new PaymentTransactionStruct($orderTransaction->getId(), null, new RecurringDataStruct(Uuid::randomHex(), new \DateTime()));

        $this->vaultTokenService->expects($this->once())->method('shouldRequestVaulting')->willReturn(true);
        $this->vaultTokenService->expects($this->once())->method('getTokenForPayment')->willReturn(null);
        $this->vaultTokenService->expects($this->once())->method('requestVaulting');

        $this->getBuilder()->getOrder(
            $paymentTransaction,
            $orderTransaction,
            $order,
            Context::createDefaultContext(),
            new Request([], [VaultTokenService::REQUEST_CREATE_VAULT => true]),
        );
    }

    public function testGetOrderUsesVaultTokenIfExists(): void
    {
        $orderTransaction = OrderFixture::createOrderTransaction();
        $order = OrderFixture::createOrder();
        $paymentTransaction = new PaymentTransactionStruct($orderTransaction->getId(), null, new RecurringDataStruct(Uuid::randomHex(), new \DateTime()));

        $vaultToken = new VaultTokenEntity();
        $vaultToken->setToken('testToken');

        $this->vaultTokenService->expects($this->once())->method('getTokenForPayment')->willReturn($vaultToken);

        $order = $this->getBuilder()->getOrder(
            $paymentTransaction,
            $orderTransaction,
            $order,
            Context::createDefaultContext(),
            new Request([], [VaultTokenService::REQUEST_CREATE_VAULT => true]),
        );

        $paymentSource = $order->getPaymentSource()?->first($this->getPaymentSourceClass())?->jsonSerialize();

        static::assertSame('testToken', $paymentSource['vault_id'] ?? null);
    }

    public function testGetOrderUsesTheSavedTokenAndRenewalsTheOneOfTheSubscription(): void
    {
        $orderTransaction = OrderFixture::createOrderTransaction();
        $order = OrderFixture::createOrder();
        $paymentTransaction = new PaymentTransactionStruct($orderTransaction->getId(), null, new RecurringDataStruct(Uuid::randomHex(), new \DateTime()));
        $context = Context::createDefaultContext();

        // the payer sees their saved token, while renewals keep the one the subscription was last paid with
        $this->vaultTokenService
            ->expects($this->exactly(2))
            ->method('getTokenForPayment')
            ->willReturnCallback(static function (PaymentTransactionStruct $struct, OrderTransactionEntity $orderTransaction, OrderEntity $order, Context $context, bool $isRecurring): VaultTokenEntity {
                $vaultToken = new VaultTokenEntity();
                $vaultToken->setToken($isRecurring ? 'subscriptionToken' : 'savedToken');

                return $vaultToken;
            });

        $payerSource = $this->getBuilder()
            ->getOrder($paymentTransaction, $orderTransaction, $order, $context, new Request())
            ->getPaymentSource()?->first($this->getPaymentSourceClass())?->jsonSerialize();
        $renewalSource = $this->getBuilder()
            ->getRecurringOrder($paymentTransaction, $orderTransaction, $order, $context)
            ->getPaymentSource()?->first($this->getPaymentSourceClass())?->jsonSerialize();

        static::assertSame('savedToken', $payerSource['vault_id'] ?? null);
        static::assertSame('subscriptionToken', $renewalSource['vault_id'] ?? null);
    }

    public function testGetOrderNotUsesVaultTokenIfPreliminary(): void
    {
        $orderTransaction = OrderFixture::createOrderTransaction();
        $order = OrderFixture::createOrder();
        $paymentTransaction = new PaymentTransactionStruct($orderTransaction->getId(), null, new RecurringDataStruct(Uuid::randomHex(), new \DateTime()));

        $this->vaultTokenService->expects($this->never())->method('getTokenForPayment');

        $order = $this->getBuilder()->getOrder(
            $paymentTransaction,
            $orderTransaction,
            $order,
            Context::createDefaultContext(),
            new Request([], [VaultTokenService::REQUEST_CREATE_VAULT => true], [AbstractOrderBuilder::PRELIMINARY_ATTRIBUTE => true]),
        );

        static::assertArrayNotHasKey('vault_id', $order->getPaymentSource()?->first($this->getPaymentSourceClass())?->jsonSerialize() ?? ['vault_id' => 'foo']);
    }

    abstract protected function getBuilder(): AbstractOrderBuilder;

    /**
     * @return class-string<AbstractPaymentSource>
     */
    abstract protected function getPaymentSourceClass(): string;

    protected function createCart(string $paymentMethodId, bool $withTransaction = true, float $netPrice = 9.0, float $totalPrice = 10.9): Cart
    {
        $cart = new Cart(Uuid::randomHex());
        if ($withTransaction) {
            $transaction = new Transaction(
                new CalculatedPrice(
                    $totalPrice,
                    $totalPrice,
                    new CalculatedTaxCollection(),
                    new TaxRuleCollection()
                ),
                $paymentMethodId
            );
            $cart->setTransactions(new TransactionCollection([$transaction]));
        }

        $cart->setPrice($this->createCartPrice($netPrice, $totalPrice, $netPrice));

        return $cart;
    }

    protected function createCartPrice(float $netPrice, float $totalPrice, float $positionPrice): CartPrice
    {
        return new CartPrice(
            $netPrice,
            $totalPrice,
            $positionPrice,
            new CalculatedTaxCollection(),
            new TaxRuleCollection(),
            CartPrice::TAX_STATE_GROSS
        );
    }

    protected function createLineItem(
        ?CalculatedPrice $lineItemPrice,
        string $lineItemType = LineItem::PRODUCT_LINE_ITEM_TYPE,
    ): LineItem {
        $lineItem = new LineItem(Uuid::randomHex(), $lineItemType);
        $lineItem->setLabel('Test product');
        if ($lineItemPrice !== null) {
            $lineItem->setPrice($lineItemPrice);
        } else {
            $lineItem->setPrice(new CalculatedPrice(10.9, 10.9, new CalculatedTaxCollection(), new TaxRuleCollection()));
        }

        return $lineItem;
    }

    protected function createSalesChannelContext(): SalesChannelContext
    {
        $salesChannelContext = Generator::generateSalesChannelContext();
        $salesChannelContext->getCurrency()->setIsoCode('EUR');
        $salesChannelContext->getCustomer()?->setEmail('test@example.com');
        $salesChannelContext->getCustomer()?->setFirstName('Test');
        $salesChannelContext->getCustomer()?->setLastName('Customer');

        $address = new CustomerAddressEntity();
        $address->setFirstName('FirstName');
        $address->setLastName('LastName');
        $address->setStreet('Street 1');
        $address->setAdditionalAddressLine1('Test address line 1');
        $address->setZipcode('12345');
        $address->setCity('City');
        $address->setPhoneNumber('+41 (0123) 49567-89'); // extra weird for filter testing
        $address->setId(Uuid::randomHex());
        $salesChannelContext->getCustomer()?->setActiveBillingAddress($address);
        $salesChannelContext->getCustomer()?->setActiveShippingAddress($address);

        return $salesChannelContext;
    }

    protected function createCartWithLineItem(?CalculatedPrice $lineItemPrice = null): Cart
    {
        $cart = $this->createCart('', true, $lineItemPrice ? $lineItemPrice->getTotalPrice() : 9.0, $lineItemPrice ? $lineItemPrice->getTotalPrice() : 10.9);
        $cart->add($this->createLineItem($lineItemPrice));

        return $cart;
    }

    /**
     * @param array<string, string> $domainUrls domain URLs by language ID
     */
    private function createDomains(array $domainUrls): SalesChannelDomainCollection
    {
        $domains = new SalesChannelDomainCollection();
        foreach ($domainUrls as $languageId => $url) {
            $domain = new SalesChannelDomainEntity();
            $domain->setId(Uuid::randomHex());
            $domain->setLanguageId($languageId);
            $domain->setUrl($url);
            $domains->add($domain);
        }

        return $domains;
    }
}
