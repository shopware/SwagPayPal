<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Unit\OrdersApi\Builder;

use PHPUnit\Framework\Attributes\CoversClass;
use Shopware\Core\Checkout\Order\OrderException;
use Shopware\Core\Checkout\Payment\Cart\PaymentTransactionStruct;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Validation\DataBag\RequestDataBag;
use Shopware\PayPalSDK\Struct\V2\Order\PaymentSource\Common\ExperienceContext;
use Shopware\PayPalSDK\Struct\V2\Order\PaymentSource\Paypal;
use Swag\PayPal\Checkout\Payment\Method\AbstractPaymentMethodHandler;
use Swag\PayPal\Checkout\Payment\Service\VaultTokenService;
use Swag\PayPal\Checkout\SalesChannel\CreateOrderRoute;
use Swag\PayPal\DataAbstractionLayer\VaultToken\VaultTokenEntity;
use Swag\PayPal\OrdersApi\Builder\AbstractOrderBuilder;
use Swag\PayPal\OrdersApi\Builder\PayPalOrderBuilder;
use Swag\PayPal\OrdersApi\Builder\Util\AddressProvider;
use Swag\PayPal\Setting\Settings;
use Swag\PayPal\Test\Unit\OrdersApi\Builder\_fixtures\OrderFixture;
use Symfony\Component\HttpFoundation\Request;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(PayPalOrderBuilder::class)]
class PayPalOrderBuilderTest extends AbstractVaultableOrderBuilderTestCase
{
    public function testGetOrderFromCartAddsAppSwitchContext(): void
    {
        $this->systemConfig->set(Settings::SPB_APP_SWITCH_ENABLED, true);

        $order = $this->getBuilder()->getOrderFromCart(
            $this->createCart(''),
            $this->createSalesChannelContext(),
            $this->createAppSwitchRequestData(),
        );

        $mobileWebContext = $order
            ->getPaymentSource()
            ?->getPaypal()
            ?->getExperienceContext()
            ?->getAppSwitchContext()
            ?->getMobileWeb();

        static::assertNotNull($mobileWebContext);
        static::assertSame('Mozilla/5.0 App Switch Test', $mobileWebContext->getBuyerUserAgent());
        static::assertSame('AUTO', $mobileWebContext->getReturnFlow());
    }

    public function testGetOrderFromCartSkipsAppSwitchContextWhenDisabled(): void
    {
        $order = $this->getBuilder()->getOrderFromCart(
            $this->createCart(''),
            $this->createSalesChannelContext(),
            $this->createAppSwitchRequestData(),
        );

        static::assertNull($order->getPaymentSource()?->getPaypal()?->getExperienceContext()?->getAppSwitchContext());
    }

    public function testGetOrderFromCartSkipsAppSwitchContextForVaulting(): void
    {
        $this->systemConfig->set(Settings::SPB_APP_SWITCH_ENABLED, true);
        $this->vaultTokenService
            ->method('shouldRequestVaulting')
            ->willReturn(true);
        $this->vaultTokenService
            ->expects($this->once())
            ->method('requestVaulting');

        $order = $this->getBuilder()->getOrderFromCart(
            $this->createCart(''),
            $this->createSalesChannelContext(),
            $this->createAppSwitchRequestData([VaultTokenService::REQUEST_CREATE_VAULT => true]),
        );

        static::assertNull($order->getPaymentSource()?->getPaypal()?->getExperienceContext()?->getAppSwitchContext());
    }

    public function testGetOrderAddsAppSwitchContext(): void
    {
        $this->systemConfig->set(Settings::SPB_APP_SWITCH_ENABLED, true);
        $orderTransaction = OrderFixture::createOrderTransaction();

        $order = $this->getBuilder()->getOrder(
            new PaymentTransactionStruct($orderTransaction->getId()),
            $orderTransaction,
            OrderFixture::createOrder(),
            Context::createDefaultContext(),
            new Request([], [
                'product' => 'spb',
                CreateOrderRoute::PAYPAL_BUYER_USER_AGENT => 'Mozilla/5.0 Edit Order App Switch Test',
            ], [
                AbstractOrderBuilder::PRELIMINARY_ATTRIBUTE => true,
            ]),
        );

        $mobileWebContext = $order
            ->getPaymentSource()
            ?->getPaypal()
            ?->getExperienceContext()
            ?->getAppSwitchContext()
            ?->getMobileWeb();

        static::assertNotNull($mobileWebContext);
        static::assertSame('Mozilla/5.0 Edit Order App Switch Test', $mobileWebContext->getBuyerUserAgent());
    }

    /**
     * The payment source a rejected capture is confirmed with must reopen an interactive approval
     * that returns into the transaction {@see AbstractPaymentMethodHandler::recoverFromPayerAction}.
     */
    public function testGetOrderForConfirmationStillVaultsWhenThePayerAskedFor(): void
    {
        $this->systemConfig->set(Settings::SPB_APP_SWITCH_ENABLED, true);
        // reusing a stored token would skip the payer entirely; storing a new one must not
        $this->vaultTokenService->expects($this->never())->method('getTokenForPayment');
        $this->vaultTokenService
            ->method('shouldRequestVaulting')
            ->willReturn(true);
        $this->vaultTokenService
            ->expects($this->once())
            ->method('requestVaulting');

        $orderTransaction = OrderFixture::createOrderTransaction();
        $confirmationRequest = new Request([], [VaultTokenService::REQUEST_CREATE_VAULT => true]);
        $confirmationRequest->attributes->set(AbstractOrderBuilder::PRELIMINARY_ATTRIBUTE, true);

        $order = $this->getBuilder()->getOrder(
            new PaymentTransactionStruct($orderTransaction->getId(), 'https://example.test/payment/finalize-transaction?_sw_payment_token=token'),
            $orderTransaction,
            OrderFixture::createOrder(),
            Context::createDefaultContext(),
            $confirmationRequest,
        );

        $paypal = $order->getPaymentSource()?->getPaypal();
        static::assertNotNull($paypal);
        static::assertFalse($paypal->isset('vaultId'));
        // vaulting suppresses App Switch on its own, so the return stays a plain web redirect
        static::assertNull($paypal->getExperienceContext()->getAppSwitchContext());
    }

    public function testGetOrderForConfirmationSkipsVaultTokenAndAppSwitchContext(): void
    {
        $this->systemConfig->set(Settings::SPB_APP_SWITCH_ENABLED, true);
        // the confirmation must stay an interactive consent, so the token is never even looked up
        $this->vaultTokenService->expects($this->never())->method('getTokenForPayment');

        $orderTransaction = OrderFixture::createOrderTransaction();
        $confirmationRequest = new Request();
        $confirmationRequest->attributes->set(AbstractOrderBuilder::PRELIMINARY_ATTRIBUTE, true);

        $order = $this->getBuilder()->getOrder(
            new PaymentTransactionStruct($orderTransaction->getId(), 'https://example.test/payment/finalize-transaction?_sw_payment_token=token'),
            $orderTransaction,
            OrderFixture::createOrder(),
            Context::createDefaultContext(),
            $confirmationRequest,
        );

        $paypal = $order->getPaymentSource()?->getPaypal();
        static::assertNotNull($paypal);
        static::assertFalse($paypal->isset('vaultId'));

        $experienceContext = $paypal->getExperienceContext();
        static::assertNull($experienceContext->getAppSwitchContext());
        static::assertSame('https://example.test/payment/finalize-transaction?_sw_payment_token=token', $experienceContext->getReturnUrl());
        static::assertSame('https://example.test/payment/finalize-transaction?_sw_payment_token=token&cancel=1', $experienceContext->getCancelUrl());
    }

    public function testGetOrderFromCartUsesRequestReturnUrls(): void
    {
        $order = $this->getBuilder()->getOrderFromCart(
            $this->createCart(''),
            $this->createSalesChannelContext(),
            new RequestDataBag([
                CreateOrderRoute::RETURN_URL => 'https://example.test/paypal/restore-context/token',
                CreateOrderRoute::CANCEL_URL => 'https://example.test/paypal/restore-context/token',
            ]),
        );

        $experienceContext = $order->getPaymentSource()?->getPaypal()?->getExperienceContext();
        static::assertNotNull($experienceContext);

        static::assertSame('https://example.test/paypal/restore-context/token', $experienceContext->getReturnUrl());
        static::assertSame('https://example.test/paypal/restore-context/token', $experienceContext->getCancelUrl());
    }

    public function testGetOrderUsesRequestReturnUrls(): void
    {
        $orderTransaction = OrderFixture::createOrderTransaction();
        $order = $this->getBuilder()->getOrder(
            new PaymentTransactionStruct($orderTransaction->getId()),
            $orderTransaction,
            OrderFixture::createOrder(),
            Context::createDefaultContext(),
            new Request([], [
                CreateOrderRoute::RETURN_URL => 'https://example.test/paypal/restore-context/token',
                CreateOrderRoute::CANCEL_URL => 'https://example.test/paypal/restore-context/token',
            ]),
        );

        $experienceContext = $order->getPaymentSource()?->getPaypal()?->getExperienceContext();
        static::assertNotNull($experienceContext);

        static::assertSame('https://example.test/paypal/restore-context/token', $experienceContext->getReturnUrl());
        static::assertSame('https://example.test/paypal/restore-context/token', $experienceContext->getCancelUrl());
    }

    public function testGetOrderFromCartUsesRequestUserAction(): void
    {
        $order = $this->getBuilder()->getOrderFromCart(
            $this->createCart(''),
            $this->createSalesChannelContext(),
            new RequestDataBag([CreateOrderRoute::USER_ACTION => ExperienceContext::USER_ACTION_CONTINUE]),
        );

        $experienceContext = $order->getPaymentSource()?->getPaypal()?->getExperienceContext();
        static::assertNotNull($experienceContext);
        static::assertSame(ExperienceContext::USER_ACTION_CONTINUE, $experienceContext->getUserAction());
    }

    public function testGetOrderUsesRequestUserAction(): void
    {
        $orderTransaction = OrderFixture::createOrderTransaction();
        $order = $this->getBuilder()->getOrder(
            new PaymentTransactionStruct($orderTransaction->getId()),
            $orderTransaction,
            OrderFixture::createOrder(),
            Context::createDefaultContext(),
            new Request([], [CreateOrderRoute::USER_ACTION => ExperienceContext::USER_ACTION_CONTINUE]),
        );

        $experienceContext = $order->getPaymentSource()?->getPaypal()?->getExperienceContext();
        static::assertNotNull($experienceContext);
        static::assertSame(ExperienceContext::USER_ACTION_CONTINUE, $experienceContext->getUserAction());
    }

    public function testGetOrderFromCartIgnoresUnknownUserAction(): void
    {
        $order = $this->getBuilder()->getOrderFromCart(
            $this->createCart(''),
            $this->createSalesChannelContext(),
            new RequestDataBag([CreateOrderRoute::USER_ACTION => 'SHIP_IT']),
        );

        $experienceContext = $order->getPaymentSource()?->getPaypal()?->getExperienceContext();
        static::assertNotNull($experienceContext);
        static::assertSame(ExperienceContext::USER_ACTION_PAY_NOW, $experienceContext->getUserAction());
    }

    public function testGetOrderFromCartPrefersSavedWallet(): void
    {
        $salesChannelContext = $this->createSalesChannelContext();
        $customerId = $salesChannelContext->getCustomer()?->getId();
        static::assertNotNull($customerId);

        $vaultToken = new VaultTokenEntity();
        $vaultToken->setToken('saved-wallet-vault-id');
        $this->vaultTokenService
            ->expects($this->once())
            ->method('getCustomerToken')
            ->with($customerId, $salesChannelContext->getPaymentMethod()->getId(), $salesChannelContext->getContext())
            ->willReturn($vaultToken);

        $order = $this->getBuilder()->getOrderFromCart(
            $this->createCart(''),
            $salesChannelContext,
            new RequestDataBag([CreateOrderRoute::VAULT => true]),
        );

        $experienceContext = $order->getPaymentSource()?->getPaypal()?->getExperienceContext();
        static::assertNotNull($experienceContext);
        static::assertSame('saved-wallet-vault-id', $experienceContext->getPreferredPaymentSource()?->getVaultId());
    }

    public function testGetOrderPrefersSavedWallet(): void
    {
        $orderTransaction = OrderFixture::createOrderTransaction();
        $orderTransaction->setPaymentMethodId('paypal-payment-method-id');
        $order = OrderFixture::createOrder();
        $order->getOrderCustomer()?->setCustomerId('customer-id');

        $vaultToken = new VaultTokenEntity();
        $vaultToken->setToken('saved-wallet-vault-id');
        $this->vaultTokenService
            ->expects($this->once())
            ->method('getCustomerToken')
            ->with('customer-id', 'paypal-payment-method-id', static::anything())
            ->willReturn($vaultToken);

        $paypalOrder = $this->getBuilder()->getOrder(
            new PaymentTransactionStruct($orderTransaction->getId()),
            $orderTransaction,
            $order,
            Context::createDefaultContext(),
            new Request([], [CreateOrderRoute::VAULT => '1'], [AbstractOrderBuilder::PRELIMINARY_ATTRIBUTE => true]),
        );

        $experienceContext = $paypalOrder->getPaymentSource()?->getPaypal()?->getExperienceContext();
        static::assertNotNull($experienceContext);
        static::assertSame('saved-wallet-vault-id', $experienceContext->getPreferredPaymentSource()?->getVaultId());
    }

    public function testGetOrderFromCartWithoutVaultRequestHasNoPreferredPaymentSource(): void
    {
        $this->vaultTokenService->expects($this->never())->method('getCustomerToken');

        $order = $this->getBuilder()->getOrderFromCart(
            $this->createCart(''),
            $this->createSalesChannelContext(),
            new RequestDataBag(),
        );

        $experienceContext = $order->getPaymentSource()?->getPaypal()?->getExperienceContext();
        static::assertNotNull($experienceContext);
        static::assertNull($experienceContext->getPreferredPaymentSource());
    }

    public function testGetOrderFromCartWithoutSavedWalletHasNoPreferredPaymentSource(): void
    {
        $this->vaultTokenService->expects($this->once())->method('getCustomerToken')->willReturn(null);

        $order = $this->getBuilder()->getOrderFromCart(
            $this->createCart(''),
            $this->createSalesChannelContext(),
            new RequestDataBag([CreateOrderRoute::VAULT => true]),
        );

        $experienceContext = $order->getPaymentSource()?->getPaypal()?->getExperienceContext();
        static::assertNotNull($experienceContext);
        static::assertNull($experienceContext->getPreferredPaymentSource());
    }

    public function testGetOrderNoBillingAddress(): void
    {
        $orderTransaction = OrderFixture::createOrderTransaction();
        $order = OrderFixture::createOrder();
        $paymentTransaction = new PaymentTransactionStruct($orderTransaction->getId());

        $order->assign(['billingAddress' => null]);

        $this->expectException(OrderException::class);
        $this->expectExceptionMessageMatches('/\A' . \preg_quote('The required association "billingAddress" is missing .', '/') . '\z/');
        $this->getBuilder()->getOrder(
            $paymentTransaction,
            $orderTransaction,
            $order,
            Context::createDefaultContext(),
            new Request(),
        );
    }

    protected function getBuilder(): AbstractOrderBuilder
    {
        return new PayPalOrderBuilder(
            $this->systemConfig,
            $this->purchaseUnitProvider,
            new AddressProvider(),
            $this->localeCodeProvider,
            $this->itemListProvider,
            $this->vaultTokenService,
        );
    }

    protected function getPaymentSourceClass(): string
    {
        return Paypal::class;
    }

    /**
     * @param array<string, mixed> $additionalData
     */
    private function createAppSwitchRequestData(array $additionalData = []): RequestDataBag
    {
        return new RequestDataBag([
            'product' => 'spb',
            CreateOrderRoute::RETURN_URL => 'https://example.test/paypal/restore-context/token',
            CreateOrderRoute::CANCEL_URL => 'https://example.test/paypal/restore-context/token',
            CreateOrderRoute::PAYPAL_BUYER_USER_AGENT => 'Mozilla/5.0 App Switch Test',
            ...$additionalData,
        ]);
    }
}
