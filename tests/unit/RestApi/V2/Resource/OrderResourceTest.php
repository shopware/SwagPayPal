<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Unit\RestApi\V2\Resource;

use GuzzleHttp\Psr7\Response;
use Monolog\Level;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Test\TestDefaults;
use Shopware\PayPalSDK\Struct\ConstantsV2;
use Shopware\PayPalSDK\Struct\V2\Order;
use Shopware\PayPalSDK\Test\Gateway\TestGateways;
use Shopware\PayPalSDK\Test\Request\TestClient;
use Swag\PayPal\RestApi\PartnerAttributionId;
use Swag\PayPal\RestApi\RequestService;
use Swag\PayPal\RestApi\V2\Resource\OrderResource;
use Swag\PayPal\Test\Unit\_fixtures\RestApi\V2\AuthorizeOrderAuthorization;
use Swag\PayPal\Test\Unit\_fixtures\RestApi\V2\CaptureOrderCapture;
use Swag\PayPal\Test\Unit\_fixtures\RestApi\V2\CreateOrderCapture;
use Swag\PayPal\Test\Unit\_fixtures\RestApi\V2\GetCapturedOrderCapture;
use Swag\PayPal\Test\Unit\_fixtures\RestApi\V2\GetOrderCapture;
use Swag\PayPal\Test\Unit\_fixtures\RestApi\V2\GetRefundedOrderCapture;
use Swag\PayPal\Test\Unit\Mock\RestApi\ApiContextFactoryMock;
use Swag\PayPal\Test\Unit\Util\Log\PayPalLogTrait;
use Swag\PayPal\Util\Log\Log;
use Swag\PayPal\Util\Log\LogCode;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(OrderResource::class)]
class OrderResourceTest extends TestCase
{
    use PayPalLogTrait;

    private TestClient $client;

    protected function setUp(): void
    {
        $this->client = new TestClient();
    }

    public function testGetCreated(): void
    {
        $orderId = GetOrderCapture::ID;
        $order = $this->createResource(GetOrderCapture::get())->get($orderId, TestDefaults::SALES_CHANNEL);

        static::assertSame($orderId, $order->getId());
        static::assertSame(ConstantsV2::INTENT_CAPTURE, $order->getIntent());
        static::assertSame('APPROVED', $order->getStatus());
    }

    public function testGetCaptured(): void
    {
        $orderId = GetCapturedOrderCapture::ID;
        $order = $this->createResource(GetCapturedOrderCapture::get())->get($orderId, TestDefaults::SALES_CHANNEL);

        static::assertSame($orderId, $order->getId());
        static::assertSame(ConstantsV2::INTENT_CAPTURE, $order->getIntent());
        static::assertSame('COMPLETED', $order->getStatus());
    }

    public function testGetRefunded(): void
    {
        $orderId = GetRefundedOrderCapture::ID;
        $order = $this->createResource(GetRefundedOrderCapture::get())->get($orderId, TestDefaults::SALES_CHANNEL);

        static::assertSame($orderId, $order->getId());
        $payments = $order->getPurchaseUnits()->first()?->getPayments();
        static::assertNotNull($payments);
        static::assertSame('PARTIALLY_REFUNDED', $payments->getCaptures()?->first()?->getStatus());
        static::assertCount(1, $payments->getRefunds() ?? []);
    }

    public function testCaptureReturnsTheOrderWithAFinalCaptureOnly(): void
    {
        $order = $this->createResource(CaptureOrderCapture::get())->capture('orderId', TestDefaults::SALES_CHANNEL, PartnerAttributionId::PAYPAL_CLASSIC);

        static::assertSame(CaptureOrderCapture::ID, $order->getId());
        $payments = $order->getPurchaseUnits()->first()?->getPayments();
        static::assertNotNull($payments);
        $captures = $payments->getCaptures();
        static::assertNotNull($captures);
        static::assertTrue($captures->first()?->isFinalCapture());
        static::assertNull($payments->getRefunds());
        static::assertNull($payments->getAuthorizations());
    }

    public function testCaptureAsksForTheFullOrderByDefault(): void
    {
        $this->createResource(CaptureOrderCapture::get())->capture('orderId', TestDefaults::SALES_CHANNEL, PartnerAttributionId::PAYPAL_CLASSIC);

        static::assertSame('return=representation', $this->lastPreferHeader());
    }

    public function testCaptureAsksForAMinimalResponseOnRequest(): void
    {
        $this->createResource(CaptureOrderCapture::get())->capture('orderId', TestDefaults::SALES_CHANNEL, PartnerAttributionId::PAYPAL_CLASSIC, true);

        static::assertSame('', $this->lastPreferHeader());
    }

    public function testCreateReturnsTheIdOfTheCreatedOrder(): void
    {
        $order = new Order();
        $order->setIntent(CreateOrderCapture::ID);

        $orderResponse = $this->createResource(CreateOrderCapture::get())->create($order, TestDefaults::SALES_CHANNEL, PartnerAttributionId::PAYPAL_CLASSIC);

        static::assertSame(CreateOrderCapture::ID, $orderResponse->getId());
    }

    public function testCreateAsksForAMinimalResponseByDefault(): void
    {
        $this->createResource(CreateOrderCapture::get())->create(new Order(), TestDefaults::SALES_CHANNEL, PartnerAttributionId::PAYPAL_CLASSIC);

        static::assertSame('', $this->lastPreferHeader());
    }

    public function testCreateAsksForTheFullOrderOnRequest(): void
    {
        $this->createResource(CreateOrderCapture::get())->create(new Order(), TestDefaults::SALES_CHANNEL, PartnerAttributionId::PAYPAL_CLASSIC, false);

        static::assertSame('return=representation', $this->lastPreferHeader());
    }

    public function testCreateLogsTheCreatedOrder(): void
    {
        $resource = $this->createResource(CreateOrderCapture::get(), $this->createPayPalLogger());

        $order = new Order();
        $order->setIntent(CreateOrderCapture::ID);
        $order->assign(['purchase_units' => [['amount' => ['value' => '10.00', 'currency_code' => 'EUR'], 'invoice_id' => 'INV-1']]]);
        $response = $resource->create($order, TestDefaults::SALES_CHANNEL, PartnerAttributionId::PAYPAL_CLASSIC);

        $this->assertPayPalLogged(LogCode::CHECKOUT_ORDER_CREATED, Level::Info, [
            Log::PAYPAL_ORDER_ID => $response->getId(),
            Log::SALES_CHANNEL_ID => TestDefaults::SALES_CHANNEL,
            Log::PARTNER_ATTRIBUTION_ID => PartnerAttributionId::PAYPAL_CLASSIC,
            // taken from the sent order, not the response
            Log::AMOUNT => '10.00',
            Log::CURRENCY => 'EUR',
            Log::INVOICE_ID => 'INV-1',
        ], 'Created PayPal order {paypalOrderId}');
    }

    public function testAuthorizeReturnsTheOrderWithACreatedAuthorizationOnly(): void
    {
        $order = $this->createResource(AuthorizeOrderAuthorization::get())->authorize('orderId', TestDefaults::SALES_CHANNEL, PartnerAttributionId::PAYPAL_CLASSIC);

        static::assertSame(AuthorizeOrderAuthorization::ID, $order->getId());
        $payments = $order->getPurchaseUnits()->first()?->getPayments();
        static::assertNotNull($payments);
        $authorizations = $payments->getAuthorizations();
        static::assertNotNull($authorizations);
        static::assertSame('CREATED', $authorizations->first()?->getStatus());
        static::assertNull($payments->getCaptures());
        static::assertNull($payments->getRefunds());
    }

    public function testAuthorizeAsksForTheFullOrderByDefault(): void
    {
        $this->createResource(AuthorizeOrderAuthorization::get())->authorize('orderId', TestDefaults::SALES_CHANNEL, PartnerAttributionId::PAYPAL_CLASSIC);

        static::assertSame('return=representation', $this->lastPreferHeader());
    }

    public function testAuthorizeAsksForAMinimalResponseOnRequest(): void
    {
        $this->createResource(AuthorizeOrderAuthorization::get())->authorize('orderId', TestDefaults::SALES_CHANNEL, PartnerAttributionId::PAYPAL_CLASSIC, true);

        static::assertSame('', $this->lastPreferHeader());
    }

    /**
     * @param array<mixed> $response
     */
    private function createResource(array $response, LoggerInterface $logger = new NullLogger()): OrderResource
    {
        $contextFactory = new ApiContextFactoryMock();
        $this->client->addResponse(new Response(200, [], \json_encode($response, \JSON_THROW_ON_ERROR)));
        $gateways = new TestGateways($this->client, new RequestService());
        $gateways->setCachedToken($contextFactory->getApiContext(TestDefaults::SALES_CHANNEL));

        return new OrderResource($gateways->orderGateway(), $contextFactory, $logger);
    }

    private function lastPreferHeader(): string
    {
        $request = $this->client->getLast()?->getRequest();
        static::assertNotNull($request);

        return $request->getHeaderLine('Prefer');
    }
}
