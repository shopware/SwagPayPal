<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Integration\Checkout\Order\Shipping;

use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionStates;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\AdminApiTestBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\IntegrationTestBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\QueueTestBehaviour;
use Swag\PayPal\SwagPayPal;
use Swag\PayPal\Test\Integration\Helper\StoreApiCheckoutTrait;
use Swag\PayPal\Test\Unit\_fixtures\RestApi\V2\CaptureOrderCapture;
use Swag\PayPal\Test\Unit\_fixtures\RestApi\V2\CreateOrderCapture;
use Swag\PayPal\Test\Unit\_fixtures\RestApi\V2\GetCapturedOrderCapture;
use Swag\PayPal\Test\Unit\_fixtures\RestApi\V2\GetOrderCapture;
use Swag\PayPal\Util\Lifecycle\Method\PayPalMethodData;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * @internal
 */
#[Package('checkout')]
class ShippingTrackingTest extends TestCase
{
    use AdminApiTestBehaviour;
    use IntegrationTestBehaviour;
    use QueueTestBehaviour;
    use StoreApiCheckoutTrait;

    private const TRACKING_CODE = '00340434161094042557';
    private const CAPTURE_ID = '6F970540CL012725M';

    protected function setUp(): void
    {
        $this->startCheckout(PayPalMethodData::class);
    }

    public function testTrackingCodeEnteredInTheAdministrationIsSentToPayPal(): void
    {
        $order = $this->payOrder();
        $requestsBefore = \count($this->sentPayPalRequests());

        $this->queuePayPalResponses(GetCapturedOrderCapture::get(), []);
        $this->writeTrackingCodes($order, [self::TRACKING_CODE]);
        static::assertCount($requestsBefore, $this->sentPayPalRequests(), 'Saving the order must not wait for PayPal');
        $this->runWorker();

        static::assertSame([
            'GET /v2/checkout/orders/' . CreateOrderCapture::ID,
            'POST /v2/checkout/orders/' . CreateOrderCapture::ID . '/track',
        ], \array_slice($this->sentPayPalRequests(), $requestsBefore));
        $tracker = $this->sentPayPalRequestBody('POST', '/v2/checkout/orders/' . CreateOrderCapture::ID . '/track');
        static::assertSame(self::CAPTURE_ID, $tracker['capture_id']);
        static::assertSame(self::TRACKING_CODE, $tracker['tracking_number']);
        static::assertSame('OTHER', $tracker['carrier']);
        static::assertSame($order['deliveries'][0]['shippingMethod']['name'], $tracker['carrier_name_other']);
    }

    public function testCarrierOfTheShippingMethodIsSentWithTheTrackingCode(): void
    {
        static::getContainer()->get('shipping_method.repository')->update([[
            'id' => $this->getValidShippingMethodId(),
            'customFields' => [SwagPayPal::SHIPPING_METHOD_CUSTOM_FIELDS_CARRIER => 'DHL_DEUTSCHE_POST'],
        ]], Context::createDefaultContext());
        $order = $this->payOrder();

        $this->queuePayPalResponses(GetCapturedOrderCapture::get(), []);
        $this->writeTrackingCodes($order, [self::TRACKING_CODE]);
        $this->runWorker();

        $tracker = $this->sentPayPalRequestBody('POST', '/v2/checkout/orders/' . CreateOrderCapture::ID . '/track');
        static::assertSame('DHL_DEUTSCHE_POST', $tracker['carrier']);
        static::assertNull($tracker['carrier_name_other'] ?? null);
    }

    public function testTrackingCodeRemovedInTheAdministrationIsCancelledAtPayPal(): void
    {
        $order = $this->payOrder();
        $this->queuePayPalResponses(GetCapturedOrderCapture::get(), []);
        $this->writeTrackingCodes($order, [self::TRACKING_CODE]);
        $this->runWorker();
        $requestsBefore = \count($this->sentPayPalRequests());

        $shipped = GetCapturedOrderCapture::get();
        $shipped['purchase_units'][0]['shipping']['trackers'] = [['id' => self::CAPTURE_ID . '-' . self::TRACKING_CODE, 'status' => 'SHIPPED']];
        $this->queuePayPalResponses($shipped, []);
        $this->writeTrackingCodes($order, []);
        $this->runWorker();

        $trackerPath = '/v2/checkout/orders/' . CreateOrderCapture::ID . '/trackers/' . self::CAPTURE_ID . '-' . self::TRACKING_CODE;
        static::assertSame([
            'GET /v2/checkout/orders/' . CreateOrderCapture::ID,
            'PATCH ' . $trackerPath,
        ], \array_slice($this->sentPayPalRequests(), $requestsBefore));
        static::assertSame([['op' => 'replace', 'path' => '/status', 'value' => 'CANCELLED']], $this->sentPayPalRequestBody('PATCH', $trackerPath));
    }

    public function testNothingIsSentForAnOrderThatWasNotPaidWithPayPal(): void
    {
        $order = $this->placeOrderOverStoreApi();

        $this->writeTrackingCodes($order, [self::TRACKING_CODE]);
        $this->runWorker();

        static::assertSame([], $this->sentPayPalRequests());
    }

    public function testOrderPayPalDoesNotKnowAnymoreDoesNotBlockTheQueue(): void
    {
        $order = $this->payOrder();
        $requestsBefore = \count($this->sentPayPalRequests());

        $this->queuePayPalError(Response::HTTP_NOT_FOUND, ['name' => 'RESOURCE_NOT_FOUND', 'message' => 'The specified resource does not exist.', 'details' => [['issue' => 'INVALID_RESOURCE_ID']]]);
        $this->writeTrackingCodes($order, [self::TRACKING_CODE]);
        $this->runWorker();

        static::assertSame(['GET /v2/checkout/orders/' . CreateOrderCapture::ID], \array_slice($this->sentPayPalRequests(), $requestsBefore));
    }

    /**
     * @return array<string, mixed>
     */
    private function payOrder(): array
    {
        $order = $this->placeOrderOverStoreApi();
        $this->queuePayPalResponses(CreateOrderCapture::get());
        $this->handlePayment($order['id']);
        $returnUrl = $this->sentPayPalRequestBody('POST', '/v2/checkout/orders')['payment_source']['paypal']['experience_context']['return_url'];
        $this->queuePayPalResponses(GetOrderCapture::get(), CaptureOrderCapture::get());
        $this->browser->request(Request::METHOD_GET, $returnUrl);
        static::assertSame(OrderTransactionStates::STATE_PAID, $this->fetchTransaction($order['id'])->getStateMachineState()?->getTechnicalName());

        return $order;
    }

    /**
     * @param array<string, mixed> $order
     * @param list<string> $trackingCodes
     */
    private function writeTrackingCodes(array $order, array $trackingCodes): void
    {
        $this->getBrowser()->request(Request::METHOD_PATCH, '/api/order-delivery/' . $order['deliveries'][0]['id'], [], [], ['CONTENT_TYPE' => 'application/json'], \json_encode(['trackingCodes' => $trackingCodes], \JSON_THROW_ON_ERROR));
        static::assertSame(Response::HTTP_NO_CONTENT, $this->getBrowser()->getResponse()->getStatusCode(), (string) $this->getBrowser()->getResponse()->getContent());
    }
}
