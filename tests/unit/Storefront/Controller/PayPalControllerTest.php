<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Unit\Storefront\Controller;

use Monolog\Level;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Checkout\Cart\LineItem\LineItem;
use Shopware\Core\Checkout\Cart\Price\Struct\CartPrice;
use Shopware\Core\Checkout\Cart\SalesChannel\AbstractCartDeleteRoute;
use Shopware\Core\Checkout\Cart\SalesChannel\CartService;
use Shopware\Core\Checkout\Cart\Tax\Struct\CalculatedTaxCollection;
use Shopware\Core\Checkout\Cart\Tax\Struct\TaxRuleCollection;
use Shopware\Core\Checkout\Order\SalesChannel\OrderService;
use Shopware\Core\Checkout\Payment\PaymentMethodEntity;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\JWT\JWTException;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Routing\RoutingException;
use Shopware\Core\Framework\Validation\DataBag\RequestDataBag;
use Shopware\Core\System\Currency\CurrencyEntity;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextService;
use Shopware\Core\System\SalesChannel\ContextTokenResponse;
use Shopware\Core\System\SalesChannel\SalesChannel\AbstractContextSwitchRoute;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\Test\Generator;
use Shopware\PayPalSDK\Struct\V2\Order\PaymentSource\PayUponInvoice;
use Swag\PayPal\Checkout\Cart\Service\CartPriceService;
use Swag\PayPal\Checkout\Exception\EmptyCartException;
use Swag\PayPal\Checkout\Exception\MissingCountryIdException;
use Swag\PayPal\Checkout\ExpressCheckout\SalesChannel\AbstractExpressCreateOrderRoute;
use Swag\PayPal\Checkout\ExpressCheckout\SalesChannel\AbstractExpressPrepareCheckoutRoute;
use Swag\PayPal\Checkout\ExpressCheckout\SalesChannel\AbstractExpressShippingCallbackRoute;
use Swag\PayPal\Checkout\PUI\SalesChannel\AbstractPUIPaymentInstructionsRoute;
use Swag\PayPal\Checkout\PUI\SalesChannel\PUIPaymentInstructionsResponse;
use Swag\PayPal\Checkout\SalesChannel\AbstractClearVaultRoute;
use Swag\PayPal\Checkout\SalesChannel\AbstractClientTokenRoute;
use Swag\PayPal\Checkout\SalesChannel\AbstractCreateOrderRoute;
use Swag\PayPal\Checkout\SalesChannel\AbstractMethodEligibilityRoute;
use Swag\PayPal\Checkout\SalesChannel\CreateOrderRoute;
use Swag\PayPal\Checkout\TokenResponse;
use Swag\PayPal\RestApi\Exception\PayPalApiException;
use Swag\PayPal\Setting\Settings;
use Swag\PayPal\Storefront\Controller\PayPalController;
use Swag\PayPal\Storefront\Data\Struct\AbstractScriptData;
use Swag\PayPal\Storefront\Service\ReturnToken;
use Swag\PayPal\Storefront\Service\ReturnTokenService;
use Swag\PayPal\Storefront\Service\SavedPaymentMethodEditService;
use Swag\PayPal\Test\Unit\Mock\Setting\Service\SystemConfigServiceMock;
use Swag\PayPal\Test\Unit\Util\Log\PayPalLogTrait;
use Swag\PayPal\Util\Log\Log;
use Swag\PayPal\Util\Log\LogCode;
use Swag\PayPal\Util\PriceFormatter;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Routing\RouterInterface;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(PayPalController::class)]
class PayPalControllerTest extends TestCase
{
    use PayPalLogTrait;

    private AbstractCreateOrderRoute&MockObject $createOrderRoute;

    private AbstractExpressCreateOrderRoute&MockObject $expressCreateOrderRoute;

    private RouterInterface&Stub $router;

    private ReturnTokenService&MockObject $returnTokenService;

    private AbstractClearVaultRoute&MockObject $clearVaultRoute;

    private AbstractMethodEligibilityRoute&MockObject $methodEligibilityRoute;

    private AbstractPUIPaymentInstructionsRoute&MockObject $puiPaymentInstructionsRoute;

    private AbstractExpressPrepareCheckoutRoute&MockObject $expressPrepareCheckoutRoute;

    private AbstractExpressShippingCallbackRoute&MockObject $expressShippingCallbackRoute;

    private AbstractClientTokenRoute&MockObject $clientTokenRoute;

    private AbstractContextSwitchRoute&MockObject $contextSwitchRoute;

    private AbstractCartDeleteRoute&MockObject $cartDeleteRoute;

    private CartService&MockObject $cartService;

    private PayPalController&MockObject $controller;

    private SystemConfigServiceMock $systemConfigService;

    private SavedPaymentMethodEditService&MockObject $savedPaymentMethodEditService;

    protected function setUp(): void
    {
        $this->createOrderRoute = $this->createMock(AbstractCreateOrderRoute::class);
        $this->expressCreateOrderRoute = $this->createMock(AbstractExpressCreateOrderRoute::class);
        $this->returnTokenService = $this->createMock(ReturnTokenService::class);
        $this->clearVaultRoute = $this->createMock(AbstractClearVaultRoute::class);
        $this->methodEligibilityRoute = $this->createMock(AbstractMethodEligibilityRoute::class);
        $this->puiPaymentInstructionsRoute = $this->createMock(AbstractPUIPaymentInstructionsRoute::class);
        $this->expressPrepareCheckoutRoute = $this->createMock(AbstractExpressPrepareCheckoutRoute::class);
        $this->expressShippingCallbackRoute = $this->createMock(AbstractExpressShippingCallbackRoute::class);
        $this->clientTokenRoute = $this->createMock(AbstractClientTokenRoute::class);
        $this->contextSwitchRoute = $this->createMock(AbstractContextSwitchRoute::class);
        $this->cartDeleteRoute = $this->createMock(AbstractCartDeleteRoute::class);
        $this->cartService = $this->createMock(CartService::class);
        $this->savedPaymentMethodEditService = $this->createMock(SavedPaymentMethodEditService::class);
        $this->returnTokenService
            ->method('generate')
            ->willReturn('return-token');
        $this->router = static::createStub(RouterInterface::class);
        $this->router
            ->method('generate')
            ->willReturnMap([
                ['frontend.paypal.restore_context', ['token' => 'return-token'], UrlGeneratorInterface::ABSOLUTE_URL, 'https://example.test/paypal/restore-context/return-token'],
                ['frontend.checkout.cart.page', [], UrlGeneratorInterface::ABSOLUTE_URL, 'https://example.test/checkout/cart'],
                ['frontend.checkout.register.page', [], UrlGeneratorInterface::ABSOLUTE_URL, 'https://example.test/checkout/register'],
            ]);
        $this->systemConfigService = new SystemConfigServiceMock();

        $this->controller = $this->getMockBuilder(PayPalController::class)
            ->onlyMethods(['trans', 'addFlash', 'redirectToRoute'])
            ->setConstructorArgs([
                $this->createOrderRoute,
                $this->methodEligibilityRoute,
                $this->puiPaymentInstructionsRoute,
                $this->expressPrepareCheckoutRoute,
                $this->expressCreateOrderRoute,
                $this->expressShippingCallbackRoute,
                $this->contextSwitchRoute,
                $this->cartDeleteRoute,
                $this->cartService,
                new CartPriceService(new PriceFormatter()),
                $this->clearVaultRoute,
                $this->clientTokenRoute,
                $this->createPayPalLogger(),
                $this->returnTokenService,
                $this->router,
                $this->systemConfigService,
                $this->savedPaymentMethodEditService,
            ])
            ->getMock();
    }

    public function testCreateOrderWillReturnErrorResponseOnThrownPayPalApiException(): void
    {
        $exception = new PayPalApiException('test', 'message', issue: 'issue');

        $this->createOrderRoute
            ->expects($this->once())
            ->method('createPayPalOrder')
            ->willThrowException($exception);

        $response = $this->controller->createOrder($this->generateSalesChannelContext(), new Request());

        static::assertIsString($response->getContent());
        $json = \json_decode($response->getContent(), true);
        static::assertIsArray($json);

        $errors = $json['errors'];
        static::assertCount(1, $errors);
        static::assertSame('SWAG_PAYPAL__API_issue', $json['errors'][0]['code']);
    }

    public function testCreateOrderAddsRestoreUrls(): void
    {
        $request = new Request();

        $this->createOrderRoute
            ->expects($this->once())
            ->method('createPayPalOrder')
            ->with(static::isInstanceOf(SalesChannelContext::class), static::callback(static function (Request $request): bool {
                return $request->request->get(CreateOrderRoute::RETURN_URL) === 'https://example.test/paypal/restore-context/return-token'
                    && $request->request->get(CreateOrderRoute::CANCEL_URL) === 'https://example.test/paypal/restore-context/return-token';
            }))
            ->willReturn(new TokenResponse('paypal-order-id'));

        $this->controller->createOrder($this->generateSalesChannelContext(), $request);
    }

    #[DataProvider('dataProviderExpressCancelUrl')]
    public function testExpressCreateOrderAddsCancelUrl(bool $addProductToCart, string $expectedUrl): void
    {
        $request = new Request($addProductToCart ? ['addProductToCart' => '1'] : []);

        $this->expressCreateOrderRoute
            ->expects($this->once())
            ->method('createPayPalOrder')
            ->with(static::callback(static function (Request $request) use ($expectedUrl): bool {
                return $request->request->get(CreateOrderRoute::RETURN_URL) === $expectedUrl
                    && $request->request->get(CreateOrderRoute::CANCEL_URL) === $expectedUrl;
            }), static::isInstanceOf(SalesChannelContext::class))
            ->willReturn(new TokenResponse('paypal-order-id'));

        $this->controller->expressCreateOrder($request, $this->generateSalesChannelContext());
    }

    public static function dataProviderExpressCancelUrl(): \Generator
    {
        yield 'product added to cart' => [true, 'https://example.test/checkout/cart'];
        yield 'existing cart' => [false, 'https://example.test/checkout/register'];
    }

    public function testOnHandleErrorWithTranslatableErrorCodeAddsFlash(): void
    {
        $request = new Request(request: [
            'code' => 'SWAG_PAYPAL__TRANSLATABLE_ERROR_CODE',
            'isCheckout' => true,
            'plugin' => 'test',
            'step' => null,
        ]);

        $matcher = $this->exactly(2);
        $this->controller
            ->expects($matcher)
            ->method('trans')
            ->willReturnCallback(static function (string $key) use (&$matcher) {
                match ($matcher->numberOfInvocations()) {
                    1 => static::assertSame('paypal.error.SWAG_PAYPAL__TRANSLATABLE_ERROR_CODE', $key),
                    2 => static::assertSame('paypal.error.test_handler.SWAG_PAYPAL__TRANSLATABLE_ERROR_CODE', $key),
                    default => static::fail('Unexpected number of invocations'),
                };

                return 'Translated error message';
            });

        $this->controller
            ->expects($this->once())
            ->method('addFlash')
            ->with('danger', 'Translated error message');

        $this->controller->onHandleError($request, $this->generateSalesChannelContext());

        $this->assertPayPalLogged(LogCode::STOREFRONT_ERROR_REPORTED, Level::Warning, [Log::CLIENT_CODE => 'SWAG_PAYPAL__TRANSLATABLE_ERROR_CODE', Log::FATAL => false]);
    }

    public function testOnHandleErrorWithTranslatableErrorCodeSkipsFlash(): void
    {
        $request = new Request(request: [
            'code' => 'SWAG_PAYPAL__TRANSLATABLE_ERROR_CODE',
            'isCheckout' => false,
            'plugin' => 'test',
            'step' => null,
        ]);

        $this->controller
            ->expects($this->never())
            ->method('trans');

        $this->controller
            ->expects($this->never())
            ->method('addFlash');

        $this->controller->onHandleError($request, $this->generateSalesChannelContext());

        $this->assertPayPalLogged(LogCode::STOREFRONT_ERROR_REPORTED, Level::Warning, [Log::CLIENT_CODE => 'SWAG_PAYPAL__TRANSLATABLE_ERROR_CODE', Log::FATAL => false]);
    }

    public function testOnHandleErrorWithNonTranslatableErrorCodeAddsFlash(): void
    {
        $request = new Request(request: [
            'code' => 'SWAG_PAYPAL__NON_TRANSLATABLE_ERROR_CODE',
            'isCheckout' => true,
            'plugin' => 'test',
            'step' => null,
        ]);

        $this->controller
            ->expects($this->exactly(3))
            ->method('trans')
            ->willReturnCallback(static fn (string $key) => $key);

        $this->controller
            ->expects($this->once())
            ->method('addFlash')
            ->with('danger', 'paypal.error.SWAG_PAYPAL__GENERIC_ERROR');

        $this->controller->onHandleError($request, $this->generateSalesChannelContext());

        $this->assertPayPalLogged(LogCode::STOREFRONT_ERROR_REPORTED, Level::Warning, [Log::CLIENT_CODE => 'SWAG_PAYPAL__NON_TRANSLATABLE_ERROR_CODE', Log::FATAL => false]);
    }

    public function testOnHandleErrorWithNonTranslatableErrorCodeSkipsFlash(): void
    {
        $request = new Request(request: [
            'code' => 'SWAG_PAYPAL__NON_TRANSLATABLE_ERROR_CODE',
            'isCheckout' => false,
            'plugin' => 'test',
            'step' => null,
        ]);

        $this->controller
            ->expects($this->never())
            ->method('trans');

        $this->controller
            ->expects($this->never())
            ->method('addFlash');

        $this->controller->onHandleError($request, $this->generateSalesChannelContext());

        $this->assertPayPalLogged(LogCode::STOREFRONT_ERROR_REPORTED, Level::Warning, [Log::CLIENT_CODE => 'SWAG_PAYPAL__NON_TRANSLATABLE_ERROR_CODE', Log::FATAL => false]);
    }

    #[DataProvider('onHandleErrorDataProvider')]
    public function testOnHandleError(string $code, bool $fatal, Level $level, ?string $logCode, string $message, ?string $step = null): void
    {
        $salesChannelContext = $this->generateSalesChannelContext();
        $request = new Request(request: [
            'code' => $code,
            'fatal' => $fatal,
            'plugin' => 'test',
            'step' => $step,
            'pageType' => 'checkout',
            'error' => 'Something happened',
        ]);

        $session = new Session(new MockArraySessionStorage());
        $request->setSession($session);

        $this->controller->onHandleError($request, $salesChannelContext);

        static::assertSame(
            $fatal ? $salesChannelContext->getPaymentMethod()->getId() : null,
            $session->get(PayPalController::PAYMENT_METHOD_FATAL_ERROR),
        );

        $this->assertPayPalLogged($logCode, $level, [
            Log::PAGE_TYPE => 'checkout',
            Log::PAYMENT_METHOD => 'swag_paypal_test',
            Log::CLIENT_CODE => $code,
            Log::FATAL => $fatal,
            Log::CLIENT_ERROR => 'Something happened',
        ], $message);
    }

    public static function onHandleErrorDataProvider(): \Generator
    {
        $cancelled = 'The browser reported that the buyer closed the PayPal window';
        $declined = 'The browser reported that PayPal declined the payment method';
        $script = 'The browser reported that the PayPal script failed';
        $reported = 'The browser reported a PayPal error';
        $unavailable = 'The browser reported that PayPal is unavailable for this buyer';

        foreach ([true, false] as $fatal) {
            $suffix = $fatal ? ' (fatal)' : '';
            yield 'user cancelled' . $suffix => ['SWAG_PAYPAL__USER_CANCELLED', $fatal, Level::Notice, LogCode::STOREFRONT_BUYER_CANCELLED, $cancelled];
            yield 'express user cancelled' . $suffix => ['SWAG_PAYPAL__EXPRESS_USER_CANCELLED', $fatal, Level::Notice, LogCode::STOREFRONT_BUYER_CANCELLED, $cancelled];
            yield 'declined' . $suffix => ['SWAG_PAYPAL__DECLINED_ERROR', $fatal, Level::Notice, LogCode::STOREFRONT_PAYMENT_DECLINED, $declined];
            yield 'script error' . $suffix => ['SWAG_PAYPAL__SCRIPT_ERROR', $fatal, Level::Warning, LogCode::STOREFRONT_SCRIPT_FAILED, $script];
            yield 'script not loaded' . $suffix => ['SWAG_PAYPAL__SCRIPT_NOT_LOADED', $fatal, Level::Warning, LogCode::STOREFRONT_SCRIPT_FAILED, $script];
            yield 'generic error' . $suffix => ['SWAG_PAYPAL__GENERIC_ERROR', $fatal, Level::Warning, LogCode::STOREFRONT_ERROR_REPORTED, $reported];
            yield 'script load failed' . $suffix => ['SWAG_PAYPAL__GENERIC_ERROR', $fatal, Level::Warning, LogCode::STOREFRONT_SCRIPT_FAILED, $script, 'SCRIPT_LOAD'];
            yield 'browser unsupported' . $suffix => ['SWAG_PAYPAL__BROWSER_UNSUPPORTED', $fatal, Level::Debug, null, $unavailable];
            yield 'not eligible' . $suffix => ['SWAG_PAYPAL__NOT_ELIGIBLE', $fatal, Level::Debug, null, $unavailable];
        }
    }

    public function testOnHandleErrorWithUnknownBrowserValues(): void
    {
        $request = new Request(request: [
            'code' => 'EVIL {pageType} CODE',
            Log::PAGE_TYPE => 'checkout {code} <script>',
            'error' => \str_repeat('e', 300),
        ]);
        $request->setSession(new Session(new MockArraySessionStorage()));

        $this->controller->onHandleError($request, $this->generateSalesChannelContext());

        $this->assertPayPalLogged(LogCode::STOREFRONT_ERROR_REPORTED, Level::Warning, [
            Log::PAGE_TYPE => 'checkout {code} <script>',
            Log::CLIENT_CODE => 'EVIL {pageType} CODE',
            Log::CLIENT_ERROR => \str_repeat('e', 200),
        ], 'The browser reported a PayPal error');
    }

    public function testRestoreContextWithInvalidTokenLogsWarning(): void
    {
        $this->returnTokenService->method('parse')->willThrowException(JWTException::invalidJwt('Invalid token'));

        $this->controller->method('redirectToRoute')->willReturn(new RedirectResponse('/checkout/confirm'));

        $this->controller->restoreContext($this->generateSalesChannelContext(), new Request(), 'invalid-token');

        $record = $this->assertPayPalLogged(LogCode::STOREFRONT_RETURN_TOKEN_INVALID, Level::Warning);
        static::assertSame(JWTException::class, $record->context[Log::EXCEPTION]['class'] ?? null);
    }

    #[DataProvider('onHandleErrorDataProviderSetFatal')]
    public function testOnHandleErrorSetFatal(bool $fatal, string $pageType, bool $expectedFatal): void
    {
        $this->systemConfigService->set(Settings::SDK_V6_ENABLED, true);

        $salesChannelContext = $this->generateSalesChannelContext();
        $request = new Request(request: [
            'code' => 'SWAG_PAYPAL__SCRIPT_ERROR',
            'fatal' => $fatal,
            'plugin' => 'test',
            'step' => null,
            'pageType' => $pageType,
        ]);

        $session = new Session(new MockArraySessionStorage());
        $request->setSession($session);

        $this->controller->onHandleError($request, $salesChannelContext);

        static::assertSame(
            $expectedFatal ? $salesChannelContext->getPaymentMethod()->getId() : null,
            $session->get(PayPalController::PAYMENT_METHOD_FATAL_ERROR),
        );
    }

    public static function onHandleErrorDataProviderSetFatal(): \Generator
    {
        yield 'fatal script error' => [true, AbstractScriptData::PAGE_TYPE_CHECKOUT, true];
        yield 'non-fatal script error' => [false, AbstractScriptData::PAGE_TYPE_CHECKOUT, false];
        yield 'fatal script error on non-checkout page' => [true, AbstractScriptData::PAGE_TYPE_PRODUCT_DETAILS, false];
        yield 'non-fatal script error on non-checkout page' => [false, AbstractScriptData::PAGE_TYPE_PRODUCT_DETAILS, false];
    }

    /**
     * @param array<string, string> $headers
     */
    #[DataProvider('dataProviderClearVaultRequests')]
    public function testClearVaultOnlyClearsGetRequestsFromTheShop(string $method, array $headers, bool $expectCleared): void
    {
        $request = Request::create('https://example.test/paypal/vault/clear', $method);
        $request->headers->add($headers);

        $this->clearVaultRoute
            ->expects($expectCleared ? $this->once() : $this->never())
            ->method('clearVault');
        $this->savedPaymentMethodEditService
            ->expects($expectCleared ? $this->once() : $this->never())
            ->method('forgetAll');

        $this->controller->clearVault($request, $this->generateSalesChannelContext());
    }

    public static function dataProviderClearVaultRequests(): \Generator
    {
        yield 'POST' => [Request::METHOD_POST, [], true];
        yield 'GET from the shop' => [Request::METHOD_GET, ['Sec-Fetch-Site' => 'same-origin'], true];
        yield 'GET from another website' => [Request::METHOD_GET, ['Sec-Fetch-Site' => 'cross-site', 'Referer' => 'https://example.test/'], false];
        yield 'GET from another subdomain' => [Request::METHOD_GET, ['Sec-Fetch-Site' => 'same-site'], false];
        yield 'GET from the address bar' => [Request::METHOD_GET, ['Sec-Fetch-Site' => 'none'], false];
        yield 'HEAD from another website' => [Request::METHOD_HEAD, ['Sec-Fetch-Site' => 'cross-site'], false];
        yield 'GET without fetch metadata from the shop' => [Request::METHOD_GET, ['Referer' => 'https://example.test/checkout/confirm'], true];
        yield 'GET without fetch metadata from another website' => [Request::METHOD_GET, ['Referer' => 'https://example.test.attacker.test/'], false];
        yield 'GET without fetch metadata and referer' => [Request::METHOD_GET, [], false];
    }

    public function testEditSavedPaymentMethodRemembersTheApprovedOrderForTheOrderEditPage(): void
    {
        $salesChannelContext = $this->generateSalesChannelContext();

        $this->savedPaymentMethodEditService
            ->expects($this->once())
            ->method('remember')
            ->with($salesChannelContext, 'orderId', 'paypalOrderId')
            ->willReturn(true);

        $response = $this->controller->editSavedPaymentMethod(
            new Request(request: ['paypalOrderId' => 'paypalOrderId', 'orderId' => 'orderId']),
            $salesChannelContext,
        );

        static::assertSame(Response::HTTP_NO_CONTENT, $response->getStatusCode());
    }

    public function testEditSavedPaymentMethodRemembersTheApprovedOrderForTheCart(): void
    {
        $salesChannelContext = $this->generateSalesChannelContext();

        $this->savedPaymentMethodEditService
            ->expects($this->once())
            ->method('remember')
            ->with($salesChannelContext, null, 'paypalOrderId')
            ->willReturn(true);

        $response = $this->controller->editSavedPaymentMethod(
            new Request(request: ['paypalOrderId' => 'paypalOrderId', 'orderId' => null]),
            $salesChannelContext,
        );

        static::assertSame(Response::HTTP_NO_CONTENT, $response->getStatusCode());
    }

    public function testEditSavedPaymentMethodRejectsARequestWithoutPayPalOrder(): void
    {
        $this->savedPaymentMethodEditService->expects($this->never())->method('remember');

        $this->expectException(RoutingException::class);

        $this->controller->editSavedPaymentMethod(new Request(), $this->generateSalesChannelContext());
    }

    public function testEditSavedPaymentMethodRejectsAPayPalOrderThatIsNotApproved(): void
    {
        $this->savedPaymentMethodEditService
            ->expects($this->once())
            ->method('remember')
            ->willReturn(false);

        $this->expectException(RoutingException::class);

        $this->controller->editSavedPaymentMethod(
            new Request(request: ['paypalOrderId' => 'paypalOrderId']),
            $this->generateSalesChannelContext(),
        );
    }

    public function testRestoreContextRedirectsToConfirmPage(): void
    {
        $context = $this->generateSalesChannelContext();
        $request = new Request();
        $returnToken = new ReturnToken('context-token', $context->getSalesChannelId(), ReturnToken::TARGET_CHECKOUT_CONFIRM);
        $redirect = new RedirectResponse('/checkout/confirm');

        $this->returnTokenService
            ->expects($this->once())
            ->method('parse')
            ->with('valid-token', $context->getSalesChannelId())
            ->willReturn($returnToken);
        $this->returnTokenService
            ->expects($this->once())
            ->method('restoreContextToken')
            ->with($request, $returnToken);
        $this->controller
            ->expects($this->once())
            ->method('redirectToRoute')
            ->with('frontend.checkout.confirm.page', [])
            ->willReturn($redirect);

        $response = $this->controller->restoreContext($context, $request, 'valid-token');
        static::assertInstanceOf(RedirectResponse::class, $response);
        static::assertSame('/checkout/confirm', $response->getTargetUrl());
    }

    public function testRestoreContextRedirectsToEditOrderPage(): void
    {
        $request = new Request();
        $orderId = '0190a1a2b3c47d5e8f9a0b1c2d3e4f5a';
        $returnToken = new ReturnToken('context-token', 'sales-channel-id', ReturnToken::TARGET_ACCOUNT_ORDER_EDIT, $orderId);
        $redirect = new RedirectResponse('/account/order/edit/' . $orderId);

        $this->returnTokenService->method('parse')->willReturn($returnToken);
        $this->returnTokenService
            ->expects($this->once())
            ->method('restoreContextToken')
            ->with($request, $returnToken);
        $this->controller
            ->expects($this->once())
            ->method('redirectToRoute')
            ->with('frontend.account.edit-order.page', ['orderId' => $orderId])
            ->willReturn($redirect);

        $response = $this->controller->restoreContext($this->generateSalesChannelContext(), $request, 'valid-token');
        static::assertInstanceOf(RedirectResponse::class, $response);
        static::assertSame('/account/order/edit/' . $orderId, $response->getTargetUrl());
    }

    public function testExpressPrepareCartValidatesCartAndKeepsIt(): void
    {
        $context = $this->generateSalesChannelContext();
        $this->cartService
            ->expects($this->once())
            ->method('getCart')
            ->with($context->getToken(), $context)
            ->willReturn($this->createCart(true));
        $this->contextSwitchRoute
            ->expects($this->once())
            ->method('switchContext')
            ->with(static::callback(static fn (RequestDataBag $data): bool => $data->all() === [SalesChannelContextService::PAYMENT_METHOD_ID => 'bodyMethod1']), $context);
        $this->cartDeleteRoute->expects($this->never())->method('delete');

        $response = $this->controller->expressPrepareCart(new Request(request: ['paymentMethodId' => 'bodyMethod1']), $context);

        static::assertSame(Response::HTTP_NO_CONTENT, $response->getStatusCode());
    }

    public function testExpressPrepareCartRejectsEmptyCart(): void
    {
        $this->cartService->method('getCart')->willReturn($this->createCart(false));
        $this->contextSwitchRoute->expects($this->never())->method('switchContext');
        $this->cartDeleteRoute->expects($this->never())->method('delete');

        $this->expectException(EmptyCartException::class);

        $this->controller->expressPrepareCart(new Request(), $this->generateSalesChannelContext());
    }

    public function testExpressPrepareCartWithDeleteCartSkipsValidationAndDeletesCart(): void
    {
        $context = $this->generateSalesChannelContext();
        $this->cartService->expects($this->never())->method('getCart');
        $this->contextSwitchRoute
            ->expects($this->once())
            ->method('switchContext')
            ->with(static::anything(), $context);
        $this->cartDeleteRoute
            ->expects($this->once())
            ->method('delete')
            ->with($context);

        $response = $this->controller->expressPrepareCart(new Request(request: ['deleteCart' => '1', 'paymentMethodId' => 'bodyMethod1']), $context);

        static::assertSame(Response::HTTP_NO_CONTENT, $response->getStatusCode());
    }

    #[DataProvider('expressPaymentMethodIdProvider')]
    public function testExpressPrepareCartReadsPaymentMethodId(Request $request, string $expectedId): void
    {
        $this->contextSwitchRoute
            ->expects($this->once())
            ->method('switchContext')
            ->with(static::callback(static fn (RequestDataBag $data): bool => $data->all() === [SalesChannelContextService::PAYMENT_METHOD_ID => $expectedId]), static::anything());

        $this->controller->expressPrepareCart($request, $this->generateSalesChannelContext());
    }

    public static function expressPaymentMethodIdProvider(): \Generator
    {
        $body = ['deleteCart' => '1'];

        yield 'from body' => [new Request(['paymentMethodId' => 'queryMethod'], $body + ['paymentMethodId' => 'bodyMethod']), 'bodyMethod'];
        yield 'from query' => [new Request(['paymentMethodId' => 'queryMethod'], $body), 'queryMethod'];
        yield 'filters non alphanumeric characters' => [new Request(request: $body + ['paymentMethodId' => 'abc-12_3']), 'abc123'];
    }

    public function testExpressPrepareCheckoutCopiesCodesFromSession(): void
    {
        $context = $this->generateSalesChannelContext();
        $request = new Request();
        $session = new Session(new MockArraySessionStorage());
        $session->set(OrderService::AFFILIATE_CODE_KEY, 'affiliate');
        $session->set(OrderService::CAMPAIGN_CODE_KEY, 'campaign');
        $request->setSession($session);

        $this->expressPrepareCheckoutRoute
            ->expects($this->once())
            ->method('prepareCheckout')
            ->with($context, static::callback(static fn (Request $request): bool => $request->request->get(OrderService::AFFILIATE_CODE_KEY) === 'affiliate'
                && $request->request->get(OrderService::CAMPAIGN_CODE_KEY) === 'campaign'))
            ->willReturn(new ContextTokenResponse('context-token'));

        $response = $this->controller->expressPrepareCheckout($request, $context);
        static::assertInstanceOf(ContextTokenResponse::class, $response);
        static::assertSame('context-token', $response->getToken());
    }

    public function testExpressPrepareCheckoutWithoutCodesInSession(): void
    {
        $request = new Request();
        $request->setSession(new Session(new MockArraySessionStorage()));

        $this->expressPrepareCheckoutRoute
            ->expects($this->once())
            ->method('prepareCheckout')
            ->with(static::anything(), static::callback(static fn (Request $request): bool => !$request->request->has(OrderService::AFFILIATE_CODE_KEY)
                && !$request->request->has(OrderService::CAMPAIGN_CODE_KEY)))
            ->willReturn(new ContextTokenResponse('context-token'));

        $this->controller->expressPrepareCheckout($request, $this->generateSalesChannelContext());
    }

    #[DataProvider('expressPrepareCheckoutExceptionProvider')]
    public function testExpressPrepareCheckoutReturnsErrorResponse(\Throwable $exception, string $expectedCode): void
    {
        $request = new Request();
        $request->setSession(new Session(new MockArraySessionStorage()));

        $this->expressPrepareCheckoutRoute
            ->method('prepareCheckout')
            ->willThrowException($exception);

        $response = $this->controller->expressPrepareCheckout($request, $this->generateSalesChannelContext());

        static::assertInstanceOf(JsonResponse::class, $response);
        static::assertIsString($response->getContent());
        $json = \json_decode($response->getContent(), true);
        static::assertIsArray($json);
        static::assertSame($expectedCode, $json['errors'][0]['code']);
    }

    public static function expressPrepareCheckoutExceptionProvider(): \Generator
    {
        yield 'PayPal API exception' => [new PayPalApiException('test', 'message', issue: 'issue'), 'SWAG_PAYPAL__API_issue'];
        yield 'missing country' => [new MissingCountryIdException('order-id', 'DE'), 'SWAG_PAYPAL__MISSING_COUNTRY_ID'];
    }

    public function testClientTokenDelegatesToRoute(): void
    {
        $request = new Request();
        $context = $this->generateSalesChannelContext();
        $response = new Response('client-token');

        $this->clientTokenRoute
            ->expects($this->once())
            ->method('getClientToken')
            ->with($request, $context)
            ->willReturn($response);

        static::assertSame('client-token', $this->controller->clientToken($request, $context)->getContent());
    }

    public function testPaymentMethodEligibilityDelegatesToRoute(): void
    {
        $request = new Request();
        $context = Context::createDefaultContext();
        $response = new Response('eligibility');

        $this->methodEligibilityRoute
            ->expects($this->once())
            ->method('setPaymentMethodEligibility')
            ->with($request, $context)
            ->willReturn($response);

        static::assertSame('eligibility', $this->controller->paymentMethodEligibility($request, $context)->getContent());
    }

    public function testPuiPaymentInstructionsDelegatesToRoute(): void
    {
        $context = $this->generateSalesChannelContext();
        $payUponInvoice = new PayUponInvoice();

        $this->puiPaymentInstructionsRoute
            ->expects($this->once())
            ->method('getPaymentInstructions')
            ->with('transaction-id', $context)
            ->willReturn(new PUIPaymentInstructionsResponse($payUponInvoice));

        static::assertSame($payUponInvoice, $this->controller->puiPaymentInstructions('transaction-id', $context)->getPaymentInstructions());
    }

    public function testExpressShippingCallbackDelegatesToRoute(): void
    {
        $request = new Request();
        $context = $this->generateSalesChannelContext();
        $response = new Response('shipping-callback');

        $this->expressShippingCallbackRoute
            ->expects($this->once())
            ->method('handleCallback')
            ->with($request, $context)
            ->willReturn($response);

        static::assertSame('shipping-callback', $this->controller->expressShippingCallback($request, $context)->getContent());
    }

    private function createCart(bool $withLineItem): Cart
    {
        $cart = new Cart('cart-token');
        $cart->setPrice(new CartPrice(10.0, 10.0, 10.0, new CalculatedTaxCollection(), new TaxRuleCollection(), CartPrice::TAX_STATE_GROSS));
        if ($withLineItem) {
            $cart->add(new LineItem('line-item', LineItem::PRODUCT_LINE_ITEM_TYPE));
        }

        return $cart;
    }

    private function generateSalesChannelContext(): SalesChannelContext
    {
        $paymentMethod = (new PaymentMethodEntity())->assign([
            'id' => 'test',
            'name' => 'Generated Payment',
            'technicalName' => 'swag_paypal_test',
            'active' => true,
            'formattedHandlerIdentifier' => 'test_handler',
        ]);

        $currency = (new CurrencyEntity())->assign(['id' => 'currency', 'isoCode' => 'EUR']);

        return Generator::generateSalesChannelContext(currency: $currency, paymentMethod: $paymentMethod);
    }
}
