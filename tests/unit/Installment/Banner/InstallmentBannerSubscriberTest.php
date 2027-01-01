<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Unit\Installment\Banner;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Checkout\Cart\Price\Struct\CalculatedPrice;
use Shopware\Core\Checkout\Cart\Price\Struct\CartPrice;
use Shopware\Core\Checkout\Cart\Price\Struct\PriceCollection;
use Shopware\Core\Checkout\Cart\Tax\Struct\CalculatedTaxCollection;
use Shopware\Core\Checkout\Cart\Tax\Struct\TaxRuleCollection;
use Shopware\Core\Checkout\Customer\Aggregate\CustomerAddress\CustomerAddressEntity;
use Shopware\Core\Checkout\Payment\PaymentMethodCollection;
use Shopware\Core\Checkout\Payment\PaymentMethodEntity;
use Shopware\Core\Checkout\Shipping\ShippingMethodCollection;
use Shopware\Core\Content\Category\CategoryCollection;
use Shopware\Core\Content\Product\SalesChannel\SalesChannelProductEntity;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Struct\Struct;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\PlatformRequest;
use Shopware\Core\System\Country\CountryEntity;
use Shopware\Core\System\Language\LanguageCollection;
use Shopware\Core\System\Language\LanguageDefinition;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\Test\Generator;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;
use Shopware\Storefront\Page\Checkout\Cart\CheckoutCartPage;
use Shopware\Storefront\Page\Checkout\Cart\CheckoutCartPageLoadedEvent;
use Shopware\Storefront\Page\Checkout\Confirm\CheckoutConfirmPage;
use Shopware\Storefront\Page\Checkout\Confirm\CheckoutConfirmPageLoadedEvent;
use Shopware\Storefront\Page\Checkout\Offcanvas\OffcanvasCartPage;
use Shopware\Storefront\Page\Checkout\Offcanvas\OffcanvasCartPageLoadedEvent;
use Shopware\Storefront\Page\Checkout\Register\CheckoutRegisterPage;
use Shopware\Storefront\Page\Checkout\Register\CheckoutRegisterPageLoadedEvent;
use Shopware\Storefront\Page\Product\ProductPage;
use Shopware\Storefront\Page\Product\ProductPageLoadedEvent;
use Shopware\Storefront\Pagelet\Footer\FooterPagelet;
use Shopware\Storefront\Pagelet\Footer\FooterPageletLoadedEvent;
use Swag\CmsExtensions\Storefront\Pagelet\Quickview\QuickviewPageletLoadedEvent;
use Swag\PayPal\Checkout\Cart\Service\ExcludedProductValidator;
use Swag\PayPal\Checkout\Payment\PayPalPaymentHandler;
use Swag\PayPal\Checkout\TestMode\TestModeScope;
use Swag\PayPal\Installment\Banner\BannerData;
use Swag\PayPal\Installment\Banner\InstallmentBannerSubscriber;
use Swag\PayPal\Installment\Banner\Service\BannerDataService;
use Swag\PayPal\Setting\Service\CredentialsUtil;
use Swag\PayPal\Setting\Service\SettingsValidationService;
use Swag\PayPal\Setting\Settings;
use Swag\PayPal\Storefront\Data\Service\ScriptConfigService;
use Swag\PayPal\Test\Unit\Mock\Setting\Service\SystemConfigServiceMock;
use Swag\PayPal\Util\Lifecycle\Method\PayLaterMethodData;
use Swag\PayPal\Util\LocaleCodeProvider;
use Swag\PayPal\Util\PaymentMethodUtil;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\RouterInterface;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(InstallmentBannerSubscriber::class)]
class InstallmentBannerSubscriberTest extends TestCase
{
    private const CART_TOTAL_PRICE = 123.45;
    private const PRODUCT_PRICE = 678.9;
    private const ADVANCED_PRODUCT_PRICE = 111.22;

    private Stub&PaymentMethodUtil $paymentMethodUtil;

    private string $payPalPaymentMethodId;

    private Stub&ExcludedProductValidator $excludedProductValidator;

    /**
     * @var StaticEntityRepository<LanguageCollection>
     */
    private StaticEntityRepository $languageRepository;

    private Stub&LocaleCodeProvider $localeCodeProvider;

    private PayLaterMethodData $payLaterMethodData;

    protected function setUp(): void
    {
        $this->payPalPaymentMethodId = Uuid::randomHex();
        $this->paymentMethodUtil = static::createStub(PaymentMethodUtil::class);
        $this->paymentMethodUtil->method('getPayPalPaymentMethodId')->willReturn($this->payPalPaymentMethodId);
        $this->excludedProductValidator = static::createStub(ExcludedProductValidator::class);
        $this->languageRepository = new StaticEntityRepository([], new LanguageDefinition());
        $this->localeCodeProvider = static::createStub(LocaleCodeProvider::class);
        $this->payLaterMethodData = new PayLaterMethodData(static::createStub(ContainerInterface::class));
    }

    public function testGetSubscribedEvents(): void
    {
        $events = InstallmentBannerSubscriber::getSubscribedEvents();

        static::assertCount(7, $events);

        static::assertSame('addInstallmentBanner', $events[CheckoutCartPageLoadedEvent::class]);
        static::assertSame('addInstallmentBanner', $events[CheckoutConfirmPageLoadedEvent::class]);
        static::assertSame('addInstallmentBanner', $events[CheckoutRegisterPageLoadedEvent::class]);
        static::assertSame('addInstallmentBanner', $events[OffcanvasCartPageLoadedEvent::class]);
        static::assertSame('addInstallmentBanner', $events[ProductPageLoadedEvent::class]);

        static::assertSame('addInstallmentBannerPagelet', $events[FooterPageletLoadedEvent::class]);
        static::assertSame('addInstallmentBannerPagelet', $events[QuickviewPageletLoadedEvent::class]);
    }

    public function testAddInstallmentBannerPayPalNotInSalesChannel(): void
    {
        $event = $this->createCheckoutCartPageLoadedEvent(false);
        $this->paymentMethodUtil->method('isPaymentMethodActive')->willReturn(false);

        $this->createInstallmentBannerSubscriber()->addInstallmentBanner($event);

        static::assertCount(0, $event->getPage()->getExtensions());
    }

    public function testAddInstallmentBannerInvalidSettings(): void
    {
        $event = $this->createCheckoutCartPageLoadedEvent();
        $this->paymentMethodUtil->method('isPaymentMethodActive')->willReturn(true);

        $this->createInstallmentBannerSubscriber([
            Settings::CLIENT_ID => null,
            Settings::CLIENT_SECRET => null,
        ])->addInstallmentBanner($event);

        static::assertCount(0, $event->getPage()->getExtensions());
    }

    public function testAddInstallmentBannerCheckoutCartDisabled(): void
    {
        $event = $this->createCheckoutCartPageLoadedEvent();
        $this->paymentMethodUtil->method('isPaymentMethodActive')->willReturn(true);

        $this->createInstallmentBannerSubscriber([
            Settings::INSTALLMENT_BANNER_CART_ENABLED => false,
        ])->addInstallmentBanner($event);

        /** @var BannerData $bannerData */
        $bannerData = $event->getPage()->getExtension(InstallmentBannerSubscriber::PAYPAL_INSTALLMENT_BANNER_DATA_EXTENSION_ID);

        static::assertFalse($bannerData->getCartEnabled());
    }

    public function testAddInstallmentBannerCheckoutCart(): void
    {
        $event = $this->createCheckoutCartPageLoadedEvent();
        $this->paymentMethodUtil->method('isPaymentMethodActive')->willReturn(true);

        $this->createInstallmentBannerSubscriber()->addInstallmentBanner($event);

        $page = $event->getPage();
        $extensions = $page->getExtensions();
        static::assertCount(2, $extensions);

        /** @var BannerData|null $checkoutCartBannerData */
        $checkoutCartBannerData = $page->getExtension(
            InstallmentBannerSubscriber::PAYPAL_INSTALLMENT_BANNER_DATA_CART_PAGE_EXTENSION_ID
        );
        static::assertInstanceOf(BannerData::class, $checkoutCartBannerData);
        static::assertSame(self::CART_TOTAL_PRICE, $checkoutCartBannerData->getAmount());
        static::assertSame('flex', $checkoutCartBannerData->getLayout());
        static::assertSame('grey', $checkoutCartBannerData->getColor());

        $this->assertBannerData($page, self::CART_TOTAL_PRICE);
    }

    public function testAddInstallmentBannerCheckoutCartExcludedProduct(): void
    {
        $event = $this->createCheckoutCartPageLoadedEvent();
        $this->paymentMethodUtil->method('isPaymentMethodActive')->willReturn(true);
        $this->excludedProductValidator->method('cartContainsExcludedProduct')->willReturn(true);

        $this->createInstallmentBannerSubscriber()->addInstallmentBanner($event);

        static::assertCount(0, $event->getPage()->getExtensions());
    }

    public function testAddInstallmentBannerOffCanvasCartDisabled(): void
    {
        $event = $this->createOffCanvasCartPageLoadedEvent();
        $this->paymentMethodUtil->method('isPaymentMethodActive')->willReturn(true);

        $this->createInstallmentBannerSubscriber([
            Settings::INSTALLMENT_BANNER_OFF_CANVAS_CART_ENABLED => false,
        ])->addInstallmentBanner($event);

        /** @var BannerData $bannerData */
        $bannerData = $event->getPage()->getExtension(InstallmentBannerSubscriber::PAYPAL_INSTALLMENT_BANNER_DATA_EXTENSION_ID);

        static::assertFalse($bannerData->getOffCanvasCartEnabled());
    }

    public function testAddInstallmentBannerProductPage(): void
    {
        $event = $this->createProductPageLoadedEvent();
        $this->paymentMethodUtil->method('isPaymentMethodActive')->willReturn(true);

        $this->createInstallmentBannerSubscriber()->addInstallmentBanner($event);

        $page = $event->getPage();
        $extensions = $page->getExtensions();
        static::assertCount(1, $extensions);

        $this->assertBannerData($page, self::PRODUCT_PRICE);
    }

    public function testAddInstallmentBannerProductPageDisabled(): void
    {
        $event = $this->createProductPageLoadedEvent();
        $this->paymentMethodUtil->method('isPaymentMethodActive')->willReturn(true);

        $this->createInstallmentBannerSubscriber([
            Settings::INSTALLMENT_BANNER_DETAIL_PAGE_ENABLED => false,
        ])->addInstallmentBanner($event);

        /** @var BannerData $bannerData */
        $bannerData = $event->getPage()->getExtension(InstallmentBannerSubscriber::PAYPAL_INSTALLMENT_BANNER_DATA_EXTENSION_ID);

        static::assertFalse($bannerData->getDetailPageEnabled());
    }

    public function testAddInstallmentBannerProductPageExcludedProduct(): void
    {
        $event = $this->createProductPageLoadedEvent();
        $this->paymentMethodUtil->method('isPaymentMethodActive')->willReturn(true);
        $this->excludedProductValidator->method('isProductExcluded')->willReturn(true);

        $this->createInstallmentBannerSubscriber()->addInstallmentBanner($event);

        static::assertCount(0, $event->getPage()->getExtensions());
    }

    public function testAddInstallmentBannerProductPageWithAdvancedPrices(): void
    {
        $event = $this->createProductPageLoadedEvent(true);
        $this->paymentMethodUtil->method('isPaymentMethodActive')->willReturn(true);

        $this->createInstallmentBannerSubscriber()->addInstallmentBanner($event);

        $page = $event->getPage();
        $extensions = $page->getExtensions();
        static::assertCount(1, $extensions);

        $this->assertBannerData($page, self::ADVANCED_PRODUCT_PRICE);
    }

    public function testAddInstallmentBannerFooterPayPalNotInSalesChannel(): void
    {
        $event = $this->createFooterPageletLoadedEvent(false);
        $this->paymentMethodUtil->method('isPaymentMethodActive')->willReturn(false);

        $this->createInstallmentBannerSubscriber()->addInstallmentBannerPagelet($event);

        static::assertCount(0, $event->getPagelet()->getExtensions());
    }

    public function testAddInstallmentBannerFooterInvalidSettings(): void
    {
        $event = $this->createFooterPageletLoadedEvent();
        $this->paymentMethodUtil->method('isPaymentMethodActive')->willReturn(true);

        $this->createInstallmentBannerSubscriber([
            Settings::CLIENT_ID => null,
            Settings::CLIENT_SECRET => null,
        ])->addInstallmentBannerPagelet($event);

        static::assertCount(0, $event->getPagelet()->getExtensions());
    }

    public function testAddInstallmentBannerFooterDisabled(): void
    {
        $event = $this->createFooterPageletLoadedEvent();
        $this->paymentMethodUtil->method('isPaymentMethodActive')->willReturn(true);

        $this->createInstallmentBannerSubscriber([
            Settings::INSTALLMENT_BANNER_FOOTER_ENABLED => false,
        ])->addInstallmentBannerPagelet($event);

        /** @var BannerData $bannerData */
        $bannerData = $event->getPagelet()->getExtension(InstallmentBannerSubscriber::PAYPAL_INSTALLMENT_BANNER_DATA_EXTENSION_ID);

        static::assertFalse($bannerData->getFooterEnabled());
    }

    public function testAddInstallmentBannerFooterPagelet(): void
    {
        $event = $this->createFooterPageletLoadedEvent();
        $this->paymentMethodUtil->method('isPaymentMethodActive')->willReturn(true);

        $this->createInstallmentBannerSubscriber()->addInstallmentBannerPagelet($event);

        $pagelet = $event->getPagelet();
        $extensions = $pagelet->getExtensions();
        static::assertCount(1, $extensions);

        $this->assertBannerData($pagelet, 0);
    }

    public function testAddInstallmentBannerAccountLoginPageDisabled(): void
    {
        $event = $this->createCheckoutRegisterPageLoadedEvent();
        $this->paymentMethodUtil->method('isPaymentMethodActive')->willReturn(true);

        $this->createInstallmentBannerSubscriber([
            Settings::INSTALLMENT_BANNER_LOGIN_PAGE_ENABLED => false,
        ])->addInstallmentBanner($event);

        /** @var BannerData $bannerData */
        $bannerData = $event->getPage()->getExtension(InstallmentBannerSubscriber::PAYPAL_INSTALLMENT_BANNER_DATA_EXTENSION_ID);

        static::assertFalse($bannerData->getLoginPageEnabled());
    }

    public function testAddInstallmentBannerDoesNotAddBannerForPayLater(): void
    {
        $event = $this->createCheckoutRegisterPageLoadedEvent(price: 0.50);

        $this->createInstallmentBannerSubscriber()->addInstallmentBanner($event);

        static::assertCount(0, $event->getPage()->getExtensions());

        $event = $this->createOffCanvasCartPageLoadedEvent(price: 0.50);

        $this->createInstallmentBannerSubscriber()->addInstallmentBanner($event);

        static::assertCount(0, $event->getPage()->getExtensions());

        $event = $this->createCheckoutConfirmPageLoadedEvent(price: 0.50);

        $this->createInstallmentBannerSubscriber()->addInstallmentBanner($event);

        static::assertCount(0, $event->getPage()->getExtensions());

        $event = $this->createProductPageLoadedEvent(price: 0.50);

        $this->createInstallmentBannerSubscriber()->addInstallmentBanner($event);

        static::assertCount(0, $event->getPage()->getExtensions());
    }

    public function testTestSessionUsesTheSandboxExceptOnCacheablePages(): void
    {
        $this->paymentMethodUtil->method('isPaymentMethodActive')->willReturn(true);
        $subscriber = $this->createInstallmentBannerSubscriber([
            Settings::CLIENT_ID_SANDBOX => 'TestClientIdSandbox',
            Settings::CLIENT_SECRET_SANDBOX => 'TestClientSecretSandbox',
        ]);

        $cartEvent = $this->createCheckoutCartPageLoadedEvent();
        $cartEvent->getSalesChannelContext()->addState(TestModeScope::CONTEXT_STATE);
        $subscriber->addInstallmentBanner($cartEvent);

        $productEvent = $this->createProductPageLoadedEvent();
        $productEvent->getSalesChannelContext()->addState(TestModeScope::CONTEXT_STATE);
        $productEvent->getRequest()->attributes->set(PlatformRequest::ATTRIBUTE_HTTP_CACHE, true);
        $subscriber->addInstallmentBanner($productEvent);

        $footerEvent = $this->createFooterPageletLoadedEvent();
        $footerEvent->getSalesChannelContext()->addState(TestModeScope::CONTEXT_STATE);
        $subscriber->addInstallmentBannerPagelet($footerEvent);

        $id = InstallmentBannerSubscriber::PAYPAL_INSTALLMENT_BANNER_DATA_EXTENSION_ID;
        $cartBanner = $cartEvent->getPage()->getExtensionOfType($id, BannerData::class);
        static::assertSame('sandbox', $cartBanner?->getEnvironment());
        static::assertNull($cartBanner->getScriptConfigUrl());

        $productBanner = $productEvent->getPage()->getExtensionOfType($id, BannerData::class);
        static::assertSame('production', $productBanner?->getEnvironment());
        static::assertSame((new TestModeScope())->supportsTestOrders() ? 'frontend.paypal.script_config' : null, $productBanner->getScriptConfigUrl());

        static::assertSame('sandbox', $footerEvent->getPagelet()->getExtensionOfType($id, BannerData::class)?->getEnvironment());

        $footerEvent->getRequest()->attributes->set(PlatformRequest::ATTRIBUTE_HTTP_CACHE, true);
        $subscriber->addInstallmentBannerPagelet($footerEvent);
        static::assertSame('production', $footerEvent->getPagelet()->getExtensionOfType($id, BannerData::class)?->getEnvironment());
    }

    private function assertBannerData(Struct $page, float $price): void
    {
        /** @var BannerData|null $bannerData */
        $bannerData = $page->getExtension(InstallmentBannerSubscriber::PAYPAL_INSTALLMENT_BANNER_DATA_EXTENSION_ID);
        static::assertInstanceOf(BannerData::class, $bannerData);
        static::assertSame($price, $bannerData->getAmount());
        static::assertSame('text', $bannerData->getLayout());
        static::assertSame('blue', $bannerData->getColor());
        static::assertSame('8x1', $bannerData->getRatio());
        static::assertSame(BannerData::LOGO_TYPE_WORDMARK, $bannerData->getLogoType());
        static::assertSame('monochrome', $bannerData->getTextColor());
        static::assertSame(12, $bannerData->getTextSize());
        static::assertTrue($bannerData->getFooterEnabled());
        static::assertTrue($bannerData->getCartEnabled());
        static::assertTrue($bannerData->getOffCanvasCartEnabled());
        static::assertTrue($bannerData->getLoginPageEnabled());
        static::assertTrue($bannerData->getDetailPageEnabled());
    }

    private function createInstallmentBannerSubscriber(array $settings = []): InstallmentBannerSubscriber
    {
        $settings = SystemConfigServiceMock::createWithCredentials([
            Settings::SDK_V6_ENABLED => true,
            ...$settings,
        ]);
        $testModeScope = new TestModeScope();
        $credentialsUtil = new CredentialsUtil($settings, $testModeScope);
        $router = static::createStub(RouterInterface::class);
        $router->method('generate')->willReturnArgument(0);

        return new InstallmentBannerSubscriber(
            new SettingsValidationService($settings, new NullLogger(), $testModeScope),
            $this->paymentMethodUtil,
            new BannerDataService(
                $this->localeCodeProvider,
                $settings,
                $credentialsUtil,
                $router,
                new ScriptConfigService($credentialsUtil, $router, $testModeScope),
                $this->paymentMethodUtil,
                $this->languageRepository
            ),
            $this->excludedProductValidator,
            $this->payLaterMethodData,
            $testModeScope,
        );
    }

    private function createCheckoutCartPageLoadedEvent(bool $withPayPalInContext = true): CheckoutCartPageLoadedEvent
    {
        return new CheckoutCartPageLoadedEvent(
            $this->createCheckoutCartPage(),
            $this->createSalesChannelContext($withPayPalInContext),
            $this->createRequest()
        );
    }

    private function createCheckoutCartPage(): CheckoutCartPage
    {
        $page = new CheckoutCartPage();
        $cart = new Cart('testToken');
        $cart->setPrice(
            new CartPrice(
                0,
                self::CART_TOTAL_PRICE,
                0,
                new CalculatedTaxCollection(),
                new TaxRuleCollection(),
                CartPrice::TAX_STATE_GROSS
            )
        );
        $page->setCart($cart);

        return $page;
    }

    private function createOffCanvasCartPageLoadedEvent(
        bool $withPayPalInContext = true,
        float $price = self::CART_TOTAL_PRICE,
    ): OffcanvasCartPageLoadedEvent {
        return new OffcanvasCartPageLoadedEvent(
            $this->createOffCanvasCartPage($price),
            $this->createSalesChannelContext($withPayPalInContext),
            $this->createRequest()
        );
    }

    private function createOffCanvasCartPage(float $price): OffcanvasCartPage
    {
        $page = new OffcanvasCartPage();
        $cart = new Cart('testToken');
        $cart->setPrice(
            new CartPrice(
                0,
                $price,
                0,
                new CalculatedTaxCollection(),
                new TaxRuleCollection(),
                CartPrice::TAX_STATE_GROSS
            )
        );
        $page->setCart($cart);

        return $page;
    }

    private function createCheckoutRegisterPageLoadedEvent(
        bool $withPayPalInContext = true,
        float $price = self::CART_TOTAL_PRICE,
    ): CheckoutRegisterPageLoadedEvent {
        return new CheckoutRegisterPageLoadedEvent(
            $this->createCheckoutRegisterPage($price),
            $this->createSalesChannelContext($withPayPalInContext),
            $this->createRequest()
        );
    }

    private function createCheckoutRegisterPage(float $price): CheckoutRegisterPage
    {
        $page = new CheckoutRegisterPage();
        $cart = new Cart('testToken');
        $cart->setPrice(
            new CartPrice(
                0,
                $price,
                0,
                new CalculatedTaxCollection(),
                new TaxRuleCollection(),
                CartPrice::TAX_STATE_GROSS
            )
        );
        $page->setCart($cart);

        return $page;
    }

    private function createCheckoutConfirmPageLoadedEvent(
        bool $withPayPalInContext = true,
        float $price = self::CART_TOTAL_PRICE,
    ): CheckoutConfirmPageLoadedEvent {
        return new CheckoutConfirmPageLoadedEvent(
            $this->createCheckoutConfirmPage($price),
            $this->createSalesChannelContext($withPayPalInContext),
            $this->createRequest()
        );
    }

    private function createCheckoutConfirmPage(float $price): CheckoutConfirmPage
    {
        $page = new CheckoutConfirmPage();
        $cart = new Cart('testToken');
        $cart->setPrice(
            new CartPrice(
                0,
                $price,
                0,
                new CalculatedTaxCollection(),
                new TaxRuleCollection(),
                CartPrice::TAX_STATE_GROSS
            )
        );
        $page->setCart($cart);

        return $page;
    }

    private function createProductPageLoadedEvent(
        bool $withAdvancedPrices = false,
        float $price = self::PRODUCT_PRICE,
    ): ProductPageLoadedEvent {
        return new ProductPageLoadedEvent(
            $this->createProductPage($price, $withAdvancedPrices),
            $this->createSalesChannelContext(),
            $this->createRequest()
        );
    }

    private function createProductPage(
        float $price,
        bool $withAdvancedPrices = false,
    ): ProductPage {
        $page = new ProductPage();
        $product = new SalesChannelProductEntity();
        $product->setCalculatedPrice(
            new CalculatedPrice(
                $price,
                $price,
                new CalculatedTaxCollection(),
                new TaxRuleCollection()
            )
        );
        $calculatedPrices = [];
        if ($withAdvancedPrices) {
            $calculatedPrices[] = new CalculatedPrice(
                self::ADVANCED_PRODUCT_PRICE,
                self::ADVANCED_PRODUCT_PRICE,
                new CalculatedTaxCollection(),
                new TaxRuleCollection()
            );
        }
        $product->setCalculatedPrices(new PriceCollection($calculatedPrices));

        $page->setProduct($product);

        return $page;
    }

    private function createFooterPageletLoadedEvent(bool $withPayPalInContext = true): FooterPageletLoadedEvent
    {
        return new FooterPageletLoadedEvent(
            new FooterPagelet(null, new CategoryCollection(), new PaymentMethodCollection(), new ShippingMethodCollection()),
            $this->createSalesChannelContext($withPayPalInContext),
            $this->createRequest()
        );
    }

    private function createSalesChannelContext(bool $withPayPalInContext = true): SalesChannelContext
    {
        $country = new CountryEntity();
        $country->setId(Uuid::randomHex());
        $country->setIso('DE');

        $shipping = new CustomerAddressEntity();
        $shipping->setId(Uuid::randomHex());
        $shipping->setCountry($country);

        $salesChannelContext = Generator::generateSalesChannelContext(customerAddress: $shipping, country: $country);
        $salesChannelContext->getCurrency()->setIsoCode('EUR');
        $salesChannelContext->getSalesChannel()->setPaymentMethods(new PaymentMethodCollection([
            $salesChannelContext->getPaymentMethod(),
        ]));

        if ($withPayPalInContext) {
            $paypalPaymentMethod = new PaymentMethodEntity();
            $paypalPaymentMethod->setId($this->payPalPaymentMethodId);
            $paypalPaymentMethod->setHandlerIdentifier(PayPalPaymentHandler::class);
            $paypalPaymentMethod->setActive(true);

            $salesChannelContext->getSalesChannel()->getPaymentMethods()?->add($paypalPaymentMethod);
        }

        return $salesChannelContext;
    }

    private function createRequest(): Request
    {
        return new Request();
    }
}
