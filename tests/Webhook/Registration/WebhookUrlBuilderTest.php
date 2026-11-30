<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Webhook\Registration;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Swag\PayPal\Setting\Settings;
use Swag\PayPal\Test\Mock\Setting\Service\SystemConfigServiceMock;
use Swag\PayPal\Webhook\Exception\WebhookAppUrlMissingException;
use Swag\PayPal\Webhook\Registration\WebhookUrlBuilder;
use Swag\PayPal\Webhook\Registration\WebhookUrlSource;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Loader\ClosureLoader;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;
use Symfony\Component\Routing\Router;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(WebhookUrlBuilder::class)]
class WebhookUrlBuilderTest extends TestCase
{
    #[DataProvider('provideUrls')]
    public function testBuild(string $scheme, int $port, string $expectedHost): void
    {
        $router = $this->createRouter($scheme, $port);

        $url = $this->createBuilder($router, false, '')->build('token', null);

        static::assertSame('https://' . $expectedHost . '/api/_action/paypal/webhook/execute?sw-token=token', $url);
        static::assertSame($scheme, $router->getContext()->getScheme());
    }

    /**
     * The plugin registers HTTPS with the HTTPS port, not the port of the request.
     *
     * @return iterable<string, array{string, int, string}>
     */
    public static function provideUrls(): iterable
    {
        yield 'http on a custom port' => ['http', 8000, 'shop.example'];
        yield 'http on the default port' => ['http', 80, 'shop.example'];
        yield 'https on the default port' => ['https', 443, 'shop.example'];
        yield 'https on a custom port' => ['https', 8443, 'shop.example:8443'];
    }

    public function testSchemeIsRestoredWhenTheRouteIsMissing(): void
    {
        $router = new Router(
            new ClosureLoader(),
            static fn () => new RouteCollection(),
            [],
            new RequestContext(host: 'shop.example', scheme: 'http'),
        );

        try {
            $this->createBuilder($router, false, '')->build('token', null);
            static::fail('Expected an exception');
        } catch (\Exception) {
            static::assertSame('http', $router->getContext()->getScheme());
        }
    }

    public function testAdministrationSourceIsTheDefault(): void
    {
        $builder = $this->createBuilder($this->createRouter('http', 8000), true, 'https://app.example');

        static::assertSame(WebhookUrlSource::Administration, $builder->getSource(null));
        static::assertSame('https://shop.example/api/_action/paypal/webhook/execute?sw-token=t', $builder->build('t', null));
    }

    public function testAdministrationSourceFallsBackToTheAppUrlWithoutARequest(): void
    {
        $builder = $this->createBuilder($this->createRouter('http', 8000), false, 'https://app.example');

        static::assertSame('https://app.example/api/_action/paypal/webhook/execute?sw-token=t', $builder->build('t', null));
    }

    #[DataProvider('provideAppUrls')]
    public function testAppUrlSource(string $appUrl, ?string $expected): void
    {
        $router = $this->createRouter('http', 8000);
        $builder = $this->createBuilder($router, true, $appUrl, [Settings::WEBHOOK_URL_SOURCE => 'app_url']);
        $context = $router->getContext();

        if ($expected === null) {
            $this->expectException(WebhookAppUrlMissingException::class);
        }

        try {
            static::assertSame($expected, $builder->build('t', null));
        } finally {
            static::assertSame($context, $router->getContext());
            static::assertSame('http', $context->getScheme());
            static::assertSame('shop.example', $context->getHost());
        }
    }

    /**
     * @return iterable<string, array{string, string|null}>
     */
    public static function provideAppUrls(): iterable
    {
        yield 'https' => ['https://app.example', 'https://app.example/api/_action/paypal/webhook/execute?sw-token=t'];
        yield 'https on a custom port' => ['https://app.example:8443', 'https://app.example:8443/api/_action/paypal/webhook/execute?sw-token=t'];
        yield 'http drops its port' => ['http://app.example:8000', 'https://app.example/api/_action/paypal/webhook/execute?sw-token=t'];
        yield 'with a path' => ['https://app.example/shop', 'https://app.example/shop/api/_action/paypal/webhook/execute?sw-token=t'];
        yield 'empty' => ['', null];
        yield 'without a host' => ['/shop', null];
    }

    public function testMissingAppUrlHasItsOwnErrorCode(): void
    {
        $builder = $this->createBuilder($this->createRouter('http', 8000), true, '', [Settings::WEBHOOK_URL_SOURCE => 'app_url']);

        try {
            $builder->build('t', null);
            static::fail('Expected an exception');
        } catch (WebhookAppUrlMissingException $e) {
            static::assertSame(Response::HTTP_BAD_REQUEST, $e->getStatusCode());
            static::assertSame('SWAG_PAYPAL__WEBHOOK_APP_URL_MISSING', $e->getErrorCode());
        }
    }

    public function testSourceIsInheritedPerSalesChannel(): void
    {
        $salesChannelId = Uuid::randomHex();
        $otherSalesChannelId = Uuid::randomHex();
        $config = SystemConfigServiceMock::createWithoutCredentials([Settings::WEBHOOK_URL_SOURCE => 'app_url']);
        $config->set(Settings::WEBHOOK_URL_SOURCE, 'administration', $salesChannelId);
        $builder = new WebhookUrlBuilder($this->createRouter('http', 8000), $this->createRequestStack(true), $config, 'https://app.example');

        static::assertSame('https://app.example/api/_action/paypal/webhook/execute?sw-token=t', $builder->build('t', null));
        static::assertSame('https://shop.example/api/_action/paypal/webhook/execute?sw-token=t', $builder->build('t', $salesChannelId));
        static::assertSame('https://app.example/api/_action/paypal/webhook/execute?sw-token=t', $builder->build('t', $otherSalesChannelId));
    }

    public function testUnknownSourceIsTheAdministration(): void
    {
        $builder = $this->createBuilder($this->createRouter('http', 8000), true, 'https://app.example', [Settings::WEBHOOK_URL_SOURCE => 'other']);

        static::assertSame(WebhookUrlSource::Administration, $builder->getSource(null));
    }

    /**
     * @param list<array{source: string, host: string}> $expected
     */
    #[DataProvider('provideSources')]
    public function testGetSources(string $appUrl, array $expected): void
    {
        $builder = $this->createBuilder($this->createRouter('http', 8000), true, $appUrl);

        static::assertSame($expected, $builder->getSources());
    }

    /**
     * @return iterable<string, array{string, list<array{source: string, host: string}>}>
     */
    public static function provideSources(): iterable
    {
        yield 'without an APP_URL' => ['', [['source' => 'administration', 'host' => 'shop.example']]];
        yield 'with another host' => ['https://app.example', [
            ['source' => 'administration', 'host' => 'shop.example'],
            ['source' => 'app_url', 'host' => 'app.example'],
        ]];
        yield 'with a port' => ['https://app.example:8443', [
            ['source' => 'administration', 'host' => 'shop.example'],
            ['source' => 'app_url', 'host' => 'app.example:8443'],
        ]];
        yield 'with the same URL' => ['https://shop.example', [
            ['source' => 'administration', 'host' => 'shop.example'],
            ['source' => 'app_url', 'host' => 'shop.example'],
        ]];
    }

    public function testGetSourcesWithoutARequestListsBothSources(): void
    {
        $builder = $this->createBuilder($this->createRouter('http', 8000), false, 'https://app.example');

        static::assertSame([
            ['source' => 'administration', 'host' => 'app.example'],
            ['source' => 'app_url', 'host' => 'app.example'],
        ], $builder->getSources());
    }

    #[DataProvider('provideMaskedUrls')]
    public function testMaskToken(string $url, string $expected): void
    {
        static::assertSame($expected, WebhookUrlBuilder::maskToken($url));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideMaskedUrls(): iterable
    {
        yield 'only parameter' => ['https://shop.example/execute?sw-token=abc123', 'https://shop.example/execute?sw-token=<token>'];
        yield 'with other parameters' => ['https://shop.example/execute?a=1&sw-token=abc123&b=2', 'https://shop.example/execute?a=1&sw-token=<token>&b=2'];
        yield 'without a token' => ['https://shop.example/execute', 'https://shop.example/execute'];
    }

    /**
     * @param array<string, mixed> $config
     */
    private function createBuilder(Router $router, bool $withRequest, string $appUrl, array $config = []): WebhookUrlBuilder
    {
        return new WebhookUrlBuilder($router, $this->createRequestStack($withRequest), SystemConfigServiceMock::createWithoutCredentials($config), $appUrl);
    }

    private function createRequestStack(bool $withRequest): RequestStack
    {
        $stack = new RequestStack();
        if ($withRequest) {
            $stack->push(new Request());
        }

        return $stack;
    }

    private function createRouter(string $scheme, int $port): Router
    {
        $routes = new RouteCollection();
        $routes->add('api.action.paypal.webhook.execute', new Route('/api/_action/paypal/webhook/execute'));

        return new Router(
            new ClosureLoader(),
            static fn () => $routes,
            [],
            new RequestContext(host: 'shop.example', scheme: $scheme, httpPort: $scheme === 'http' ? $port : 80, httpsPort: $scheme === 'https' ? $port : 443),
        );
    }
}
