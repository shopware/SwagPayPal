<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Unit\Checkout\ExpressCheckout\Service;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Swag\PayPal\Checkout\ExpressCheckout\Service\ShippingCallbackUrlGenerator;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;
use Symfony\Component\Routing\RouterInterface;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(ShippingCallbackUrlGenerator::class)]
class ShippingCallbackUrlGeneratorTest extends TestCase
{
    private const SALES_CHANNEL_ID = '98432def39fc4624b33213a56b8c944d';

    private const TOKEN = '3c7f1d2e9a8b4c5d6e7f8091a2b3c4d5';

    public function testGeneratesTheAbsoluteUrlOfTheStorefrontRoute(): void
    {
        $router = $this->createMock(RouterInterface::class);
        $router->expects($this->once())
            ->method('generate')
            ->with(ShippingCallbackUrlGenerator::STOREFRONT_ROUTE, ['salesChannelId' => self::SALES_CHANNEL_ID, 'token' => self::TOKEN], UrlGeneratorInterface::ABSOLUTE_URL)
            ->willReturn('https://shop.example/callback');

        static::assertSame('https://shop.example/callback', (new ShippingCallbackUrlGenerator($router))->generate(self::SALES_CHANNEL_ID, self::TOKEN, true));
    }

    public function testGeneratesTheAbsoluteUrlOfTheStoreApiRoute(): void
    {
        $router = $this->createMock(RouterInterface::class);
        $router->expects($this->once())
            ->method('generate')
            ->with(ShippingCallbackUrlGenerator::STORE_API_ROUTE, ['salesChannelId' => self::SALES_CHANNEL_ID, 'token' => self::TOKEN], UrlGeneratorInterface::ABSOLUTE_URL)
            ->willReturn('https://shop.example/store-api/callback');

        static::assertSame('https://shop.example/store-api/callback', (new ShippingCallbackUrlGenerator($router))->generate(self::SALES_CHANNEL_ID, self::TOKEN, false));
    }

    public function testGetsThePathFromTheRouteCollection(): void
    {
        $generator = new ShippingCallbackUrlGenerator($this->createRouter());

        static::assertSame('/paypal/express/shipping-callback/' . self::SALES_CHANNEL_ID . '/' . self::TOKEN, $generator->getPath(self::SALES_CHANNEL_ID, self::TOKEN, true));
        static::assertSame('/store-api/paypal/express/shipping-callback/' . self::SALES_CHANNEL_ID . '/' . self::TOKEN, $generator->getPath(self::SALES_CHANNEL_ID, self::TOKEN, false));
    }

    public function testGetsNoPathOfAMissingRoute(): void
    {
        $generator = new ShippingCallbackUrlGenerator($this->createRouter(withStorefront: false));

        static::assertNull($generator->getPath(self::SALES_CHANNEL_ID, self::TOKEN, true));
        static::assertNotNull($generator->getPath(self::SALES_CHANNEL_ID, self::TOKEN, false));
    }

    private function createRouter(bool $withStorefront = true): RouterInterface
    {
        $routes = new RouteCollection();
        if ($withStorefront) {
            $routes->add(ShippingCallbackUrlGenerator::STOREFRONT_ROUTE, new Route('/paypal/express/shipping-callback/{salesChannelId}/{token}'));
        }
        $routes->add(ShippingCallbackUrlGenerator::STORE_API_ROUTE, new Route('/store-api/paypal/express/shipping-callback/{salesChannelId}/{token}'));

        $router = static::createStub(RouterInterface::class);
        $router->method('getRouteCollection')->willReturn($routes);

        return $router;
    }
}
