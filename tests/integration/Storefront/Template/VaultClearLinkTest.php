<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Integration\Storefront\Template;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Struct\ArrayStruct;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Test\Generator;
use Shopware\Storefront\Page\Account\Order\AccountEditOrderPage;
use Shopware\Storefront\Page\Checkout\Confirm\CheckoutConfirmPage;
use Swag\PayPal\Storefront\Controller\PayPalController;
use Swag\PayPal\Storefront\Data\Struct\VaultData;
use Swag\PayPal\Storefront\Data\VaultSubscriber;
use Symfony\Bridge\Twig\AppVariable;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Routing\RouterInterface;
use Twig\Environment;

/**
 * @internal
 */
#[Package('checkout')]
class VaultClearLinkTest extends TestCase
{
    use KernelTestBehaviour;

    private const TEMPLATE = '@SwagPayPal/storefront/component/payment/payment-method.html.twig';
    private const BLOCK = 'component_payment_method_description_paypal_vault';
    private const FORM_TEMPLATE = '@SwagPayPal/storefront/component/payment/payment-form.html.twig';
    private const FORM_BLOCK = 'component_payment_form_paypal_vault_clear';
    private const FORM_ID = 'swagPayPalVaultClearForm';
    private const SUBSCRIPTION_TOKEN = '9b1c3a7e5d2f4086a1e3c5b7d9f02468';
    private const PAYMENT_METHOD_ID = 'c4d2e6f8a0b14c3d9e5f7a1b3c5d7e9f';

    public function testClearButtonSubmitsClearForm(): void
    {
        $vaultData = new VaultData();
        $vaultData->setIdentifier('Visa **1881');
        $vaultData->setSnippetType(VaultData::SNIPPET_TYPE_CARD);

        $twig = static::getContainer()->get('twig');
        static::assertInstanceOf(Environment::class, $twig);

        $html = $twig->load(self::TEMPLATE)->renderBlock(self::BLOCK, ['payPalVaultData' => $vaultData]);

        // a separate form, as pressing Enter on a payment method would submit the button inside the payment method form
        static::assertSame(1, \preg_match('/<button\s[^>]*>/', $html, $button), $html);
        static::assertStringContainsString('type="submit"', $button[0]);
        static::assertStringContainsString('form="' . self::FORM_ID . '"', $button[0]);
    }

    /**
     * @param array<string, string> $pathParameters
     */
    #[DataProvider('dataProviderRoutes')]
    public function testClearFormRedirectsBackToCurrentRoute(
        string $routeName,
        array $pathParameters,
        ?string $orderId,
        ?string $subscriptionToken,
        string $expectedClearPath,
        string $expectedRedirectPath,
    ): void {
        $router = static::getContainer()->get('router');
        static::assertInstanceOf(RouterInterface::class, $router);

        $route = $router->getRouteCollection()->get($routeName);
        if ($route === null) {
            static::markTestSkipped(\sprintf('Route "%s" is not available', $routeName));
        }

        // the route parameters of the current request contain the route defaults, as set by the Symfony router listener
        $routeParameters = \array_merge($route->getDefaults(), $pathParameters);
        unset($routeParameters['_controller']);

        $request = new Request();
        $request->attributes->set('_route', $routeName);
        $request->attributes->set('_route_params', $routeParameters);

        $page = new CheckoutConfirmPage();
        if ($orderId !== null) {
            $order = new OrderEntity();
            $order->setId($orderId);
            $page = new AccountEditOrderPage();
            $page->setOrder($order);
        }

        $context = Generator::generateSalesChannelContext();
        if ($subscriptionToken !== null) {
            // the separate subscription checkout renders with the subscription context, see SubscriptionContextStruct of SwagCommercial
            $context->addExtension('subscription', new ArrayStruct(['subscriptionToken' => $subscriptionToken]));
        }

        $vaultData = new VaultData();
        $vaultData->setPaymentMethodId(self::PAYMENT_METHOD_ID);
        $vaultData->setIdentifier('Visa **1881');
        $vaultData->setSnippetType(VaultData::SNIPPET_TYPE_CARD);
        $page->addExtension(VaultSubscriber::VAULT_EXTENSION, $vaultData);

        // a separate app variable per data set, so the rendering does not depend on the request stack of the container
        $requestStack = new RequestStack();
        $requestStack->push($request);
        $app = new AppVariable();
        $app->setRequestStack($requestStack);

        $twig = static::getContainer()->get('twig');
        static::assertInstanceOf(Environment::class, $twig);

        $html = $twig->load(self::FORM_TEMPLATE)->renderBlock(self::FORM_BLOCK, [
            'app' => $app,
            'context' => $context,
            'activeRoute' => $routeName,
            'page' => $page,
        ]);

        static::assertSame(1, \preg_match('/<form id="' . self::FORM_ID . '"[^>]*>/', $html, $form), $html);
        static::assertStringContainsString('method="post"', $form[0]);
        static::assertSame(1, \preg_match('/action="([^"]+)"/', $form[0], $matches), $form[0]);
        $clearUrl = \html_entity_decode($matches[1]);
        static::assertSame($expectedClearPath, \parse_url($clearUrl, \PHP_URL_PATH));

        \parse_str((string) \parse_url($clearUrl, \PHP_URL_QUERY), $query);
        static::assertSame(self::PAYMENT_METHOD_ID, $query['paymentMethodId'] ?? null);
        static::assertSame($routeName, $query['redirectTo'] ?? null);
        static::assertIsString($query['redirectParameters'] ?? null);

        // the vault clear controller redirects with these parameters, see StorefrontController::createActionResponse
        $redirectParameters = \json_decode($query['redirectParameters'], true, 512, \JSON_THROW_ON_ERROR);
        static::assertIsArray($redirectParameters);
        static::assertSame($expectedRedirectPath, $router->generate($routeName, $redirectParameters));
    }

    /**
     * @return iterable<string, array{0: string, 1: array<string, string>, 2: string|null, 3: string|null, 4: string, 5: string}>
     */
    public static function dataProviderRoutes(): iterable
    {
        yield 'checkout confirm page' => [
            'frontend.checkout.confirm.page',
            [],
            null,
            null,
            '/paypal/vault/clear',
            '/checkout/confirm',
        ];

        yield 'account edit order page' => [
            'frontend.account.edit-order.page',
            ['orderId' => 'b8bf1d9f9a6a4d0a8e3c1f2e4d5c6b7a'],
            'b8bf1d9f9a6a4d0a8e3c1f2e4d5c6b7a',
            null,
            '/paypal/vault/clear',
            '/account/order/edit/b8bf1d9f9a6a4d0a8e3c1f2e4d5c6b7a?paymentMethodId=' . self::PAYMENT_METHOD_ID,
        ];

        yield 'route with another mandatory parameter' => [
            'frontend.detail.page',
            ['productId' => 'a1f2e3d4c5b6a7f8e9d0c1b2a3f4e5d6'],
            null,
            null,
            '/paypal/vault/clear',
            '/detail/a1f2e3d4c5b6a7f8e9d0c1b2a3f4e5d6',
        ];

        // only available with SwagCommercial
        yield 'subscription checkout confirm page' => [
            'frontend.subscription.checkout.confirm.page',
            ['subscriptionToken' => self::SUBSCRIPTION_TOKEN],
            null,
            self::SUBSCRIPTION_TOKEN,
            '/subscription/paypal/vault/clear/' . self::SUBSCRIPTION_TOKEN,
            '/subscription/checkout/confirm/' . self::SUBSCRIPTION_TOKEN,
        ];
    }

    /**
     * @param list<string> $expectedMethods
     */
    #[DataProvider('dataProviderClearRoutes')]
    public function testClearRouteOnlyAcceptsLoggedInCustomers(string $routeName, array $expectedMethods): void
    {
        $router = static::getContainer()->get('router');
        static::assertInstanceOf(RouterInterface::class, $router);

        $route = $router->getRouteCollection()->get($routeName);
        static::assertNotNull($route);

        static::assertSame($expectedMethods, $route->getMethods());
        static::assertTrue($route->getDefault('_loginRequired'));
        static::assertNull($route->getDefault('_loginRequiredAllowGuest'));
    }

    /**
     * @return iterable<string, array{0: string, 1: list<string>}>
     */
    public static function dataProviderClearRoutes(): iterable
    {
        // @deprecated tag:v11.0.0 - only POST
        yield 'default' => ['frontend.paypal.vault.clear', ['GET', 'POST']];
        yield 'subscription' => ['frontend.subscription.paypal.vault.clear', ['POST']];
    }

    public function testSubscriptionClearRouteUsesSubscriptionContext(): void
    {
        $router = static::getContainer()->get('router');
        static::assertInstanceOf(RouterInterface::class, $router);

        $route = $router->getRouteCollection()->get('frontend.subscription.paypal.vault.clear');
        static::assertNotNull($route);
        static::assertSame('/subscription/paypal/vault/clear/{subscriptionToken}', $route->getPath());
        static::assertSame(PayPalController::class . '::clearVault', $route->getDefault('_controller'));

        // SwagCommercial passes the subscription context, and with it the payment method of the subscription, to these routes
        static::assertTrue($route->getDefault('_subscriptionCart'));
        static::assertTrue($route->getDefault('_subscriptionContext'));
    }
}
