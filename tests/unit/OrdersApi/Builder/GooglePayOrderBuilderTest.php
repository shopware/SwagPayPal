<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Unit\OrdersApi\Builder;

use PHPUnit\Framework\Attributes\CoversClass;
use Shopware\Core\Checkout\Payment\Cart\PaymentTransactionStruct;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Validation\DataBag\RequestDataBag;
use Shopware\PayPalSDK\Struct\V2\Order\PaymentSource\Common\Attributes\Verification;
use Shopware\PayPalSDK\Struct\V2\Order\PaymentSource\Common\ExperienceContext;
use Shopware\PayPalSDK\Struct\V2\Order\PaymentSource\GooglePay;
use Swag\PayPal\OrdersApi\Builder\AbstractOrderBuilder;
use Swag\PayPal\OrdersApi\Builder\GooglePayOrderBuilder;
use Swag\PayPal\OrdersApi\Builder\Util\AddressProvider;
use Swag\PayPal\Setting\Settings;
use Swag\PayPal\Test\Unit\OrdersApi\Builder\_fixtures\OrderFixture;
use Symfony\Component\HttpFoundation\Request;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(GooglePayOrderBuilder::class)]
class GooglePayOrderBuilderTest extends AbstractOrderBuilderTestCase
{
    public function testGetOrderSetsWalletSourceWithExperienceContext(): void
    {
        $this->systemConfig->set(Settings::BRAND_NAME, 'Test brand');
        $this->localeCodeProvider->method('getLocaleCodeFromContext')->willReturn('de-DE');
        $orderTransaction = OrderFixture::createOrderTransaction();

        $paypalOrder = $this->getBuilder()->getOrder(
            new PaymentTransactionStruct($orderTransaction->getId()),
            $orderTransaction,
            OrderFixture::createOrder(),
            Context::createDefaultContext(),
            new Request(),
        );

        $paymentSource = $paypalOrder->getPaymentSource();
        static::assertNotNull($paymentSource);
        $experienceContext = $paymentSource->first(GooglePay::class)?->getExperienceContext();
        static::assertNotNull($experienceContext);
        static::assertSame('Test brand', $experienceContext->getBrandName());
        static::assertSame('de-DE', $experienceContext->getLocale());
        static::assertSame(ExperienceContext::SHIPPING_PREFERENCE_SET_PROVIDED_ADDRESS, $experienceContext->getShippingPreference());
    }

    public function testGetOrderFromCartSetsWalletSourceWithExperienceContext(): void
    {
        $this->systemConfig->set(Settings::BRAND_NAME, 'Test brand');
        $this->localeCodeProvider->method('getLocaleCodeFromContext')->willReturn('de-DE');

        $paypalOrder = $this->getBuilder()->getOrderFromCart($this->createCart(''), $this->createSalesChannelContext(), new RequestDataBag());

        $paymentSource = $paypalOrder->getPaymentSource();
        static::assertNotNull($paymentSource);
        $experienceContext = $paymentSource->first(GooglePay::class)?->getExperienceContext();
        static::assertNotNull($experienceContext);
        static::assertSame('Test brand', $experienceContext->getBrandName());
        static::assertSame('de-DE', $experienceContext->getLocale());
    }

    public function testGetOrderUsesTheSdkDefaultScaAlways(): void
    {
        $orderTransaction = OrderFixture::createOrderTransaction();

        $paypalOrder = $this->getBuilder()->getOrder(
            new PaymentTransactionStruct($orderTransaction->getId()),
            $orderTransaction,
            OrderFixture::createOrder(),
            Context::createDefaultContext(),
            new Request(),
        );

        $source = $paypalOrder->getPaymentSource()?->first(GooglePay::class);
        static::assertSame(Verification::METHOD_SCA_ALWAYS, $source?->getAttributes()?->getVerification()?->getMethod());
    }

    public function testGetOrderFromCartUsesScaWhenRequired(): void
    {
        $paypalOrder = $this->getBuilder()->getOrderFromCart($this->createCart(''), $this->createSalesChannelContext(), new RequestDataBag());

        $source = $paypalOrder->getPaymentSource()?->first(GooglePay::class);
        static::assertSame(Verification::METHOD_SCA_WHEN_REQUIRED, $source?->getAttributes()?->getVerification()?->getMethod());
    }

    protected function getBuilder(): AbstractOrderBuilder
    {
        return new GooglePayOrderBuilder(
            $this->systemConfig,
            $this->purchaseUnitProvider,
            new AddressProvider(),
            $this->localeCodeProvider,
            $this->itemListProvider,
        );
    }

    protected function getPaymentSourceClass(): string
    {
        return GooglePay::class;
    }
}
