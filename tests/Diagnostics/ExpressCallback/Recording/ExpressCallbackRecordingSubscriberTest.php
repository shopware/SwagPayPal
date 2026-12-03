<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Diagnostics\ExpressCallback\Recording;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\PlatformRequest;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\Test\Generator;
use Shopware\Core\Test\Stub\Framework\Adapter\Storage\ArrayKeyValueStorage;
use Swag\PayPal\Checkout\ExpressCheckout\Service\ShippingCallbackUrlGenerator;
use Swag\PayPal\Diagnostics\ExpressCallback\Recording\ExpressCallbackRecordingSubscriber;
use Swag\PayPal\Diagnostics\ExpressCallback\Recording\ExpressCallbackStorage;
use Swag\PayPal\Diagnostics\Reachability\ReachabilityProbe;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(ExpressCallbackRecordingSubscriber::class)]
class ExpressCallbackRecordingSubscriberTest extends TestCase
{
    private const CREATE_ORDER_ROUTE = 'store-api.paypal.express.create_order';

    private ExpressCallbackStorage $storage;

    private ExpressCallbackRecordingSubscriber $subscriber;

    private SalesChannelContext $context;

    protected function setUp(): void
    {
        $this->storage = new ExpressCallbackStorage(new ArrayKeyValueStorage(), new MockClock(), new NullLogger());
        $this->subscriber = new ExpressCallbackRecordingSubscriber($this->storage);
        $this->context = Generator::generateSalesChannelContext();
    }

    public function testSubscribesToTheResponse(): void
    {
        static::assertArrayHasKey(KernelEvents::RESPONSE, ExpressCallbackRecordingSubscriber::getSubscribedEvents());
    }

    public function testRecordsTheStoreApiBaseUrlAfterTheOrderWasCreated(): void
    {
        $request = Request::create('https://shop.example:8443/shop/store-api/paypal/express/create-order', 'POST', server: [
            'SCRIPT_FILENAME' => '/var/www/shop/index.php',
            'SCRIPT_NAME' => '/shop/index.php',
            'PHP_SELF' => '/shop/index.php',
        ]);

        $this->dispatch($request, self::CREATE_ORDER_ROUTE, new Response());

        static::assertSame('https://shop.example:8443/shop', $this->storage->getStoreApiUrl($this->context->getSalesChannelId()));
    }

    public function testDoesNotRecordTheStoreApiBaseUrlOfAFailedOrder(): void
    {
        $this->dispatch(Request::create('https://shop.example/store-api/paypal/express/create-order', 'POST'), self::CREATE_ORDER_ROUTE, new Response(status: Response::HTTP_INTERNAL_SERVER_ERROR));

        static::assertNull($this->storage->getStoreApiUrl($this->context->getSalesChannelId()));
    }

    /**
     * @return \Generator<string, array{string, int}>
     */
    public static function provideReceivedCallbacks(): \Generator
    {
        foreach ([ShippingCallbackUrlGenerator::STORE_API_ROUTE, ShippingCallbackUrlGenerator::STOREFRONT_ROUTE] as $route) {
            yield $route . ' answered' => [$route, Response::HTTP_OK];
            yield $route . ' without shipping' => [$route, Response::HTTP_UNPROCESSABLE_ENTITY];
            yield $route . ' failed' => [$route, Response::HTTP_INTERNAL_SERVER_ERROR];
        }
    }

    #[DataProvider('provideReceivedCallbacks')]
    public function testRecordsTheCallbackOrigin(string $route, int $status): void
    {
        $this->dispatch(Request::create('https://shop.example:8443/callback', 'POST'), $route, new Response(status: $status));

        static::assertSame('https://shop.example:8443', $this->storage->getLastCallback($this->context->getSalesChannelId())?->origin);
    }

    public function testDoesNotRecordTheCallbackOfAnInvalidPayload(): void
    {
        $this->dispatch(Request::create('https://shop.example/callback', 'POST'), ShippingCallbackUrlGenerator::STORE_API_ROUTE, new Response(status: Response::HTTP_BAD_REQUEST));

        static::assertNull($this->storage->getLastCallback($this->context->getSalesChannelId()));
    }

    public function testDoesNotRecordReachabilityProbes(): void
    {
        $request = Request::create('https://shop.example/callback', 'POST');
        $request->headers->set(ReachabilityProbe::HEADER, '1');

        $this->dispatch($request, ShippingCallbackUrlGenerator::STORE_API_ROUTE, new Response(status: Response::HTTP_NO_CONTENT));

        static::assertNull($this->storage->getLastCallback($this->context->getSalesChannelId()));
    }

    public function testIgnoresOtherRoutes(): void
    {
        $request = Request::create('https://shop.example/store-api/context', 'POST');

        $this->dispatch($request, 'store-api.context.load', new Response());

        static::assertNull($this->storage->getLastCallback($this->context->getSalesChannelId()));
        static::assertNull($this->storage->getStoreApiUrl($this->context->getSalesChannelId()));
    }

    public function testIgnoresSubRequests(): void
    {
        $this->dispatch(Request::create('https://shop.example/callback', 'POST'), ShippingCallbackUrlGenerator::STORE_API_ROUTE, new Response(), HttpKernelInterface::SUB_REQUEST);

        static::assertNull($this->storage->getLastCallback($this->context->getSalesChannelId()));
    }

    public function testRecordsNothingWithoutSalesChannelContext(): void
    {
        $this->dispatch(Request::create('https://shop.example/callback', 'POST'), ShippingCallbackUrlGenerator::STORE_API_ROUTE, new Response(), context: false);

        static::assertNull($this->storage->getLastCallback($this->context->getSalesChannelId()));
    }

    private function dispatch(Request $request, string $route, Response $response, int $type = HttpKernelInterface::MAIN_REQUEST, bool $context = true): void
    {
        $request->attributes->set('_route', $route);
        if ($context) {
            $request->attributes->set(PlatformRequest::ATTRIBUTE_SALES_CHANNEL_CONTEXT_OBJECT, $this->context);
        }

        $this->subscriber->record(new ResponseEvent($this->createMock(HttpKernelInterface::class), $request, $type, $response));
    }
}
