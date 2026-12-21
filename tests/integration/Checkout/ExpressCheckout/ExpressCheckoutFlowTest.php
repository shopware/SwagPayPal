<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Integration\Checkout\ExpressCheckout;

use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionStates;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\IntegrationTestBehaviour;
use Shopware\Core\PlatformRequest;
use Swag\PayPal\Checkout\Payment\PayPalPaymentHandler;
use Swag\PayPal\RestApi\PartnerAttributionId;
use Swag\PayPal\SwagPayPal;
use Swag\PayPal\Test\Integration\Helper\StoreApiCheckoutTrait;
use Swag\PayPal\Test\Unit\_fixtures\RestApi\V2\CaptureOrderCapture;
use Swag\PayPal\Test\Unit\_fixtures\RestApi\V2\CreateOrderCapture;
use Swag\PayPal\Test\Unit\_fixtures\RestApi\V2\GetOrderCapture;
use Swag\PayPal\Util\Lifecycle\Method\PayPalMethodData;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * @internal
 */
#[Package('checkout')]
class ExpressCheckoutFlowTest extends TestCase
{
    use IntegrationTestBehaviour;
    use StoreApiCheckoutTrait;

    protected function setUp(): void
    {
        $this->startGuestCheckout(PayPalMethodData::class);
    }

    public function testGuestOrdersWithTheAddressOfTheirPayPalAccount(): void
    {
        $paypalOrderId = $this->openPayPalFromTheCart();
        $created = $this->sentPayPalRequestBody('POST', '/v2/checkout/orders');
        static::assertSame('200.00', $created['purchase_units'][0]['amount']['value']);
        static::assertSame('GET_FROM_FILE', $created['payment_source']['paypal']['experience_context']['shipping_preference']);
        static::assertSame('CONTINUE', $created['payment_source']['paypal']['experience_context']['user_action']);
        static::assertSame(PartnerAttributionId::PAYPAL_EXPRESS_CHECKOUT, $this->sentPayPalRequestHeader('POST', '/v2/checkout/orders', 'PayPal-Partner-Attribution-Id'));

        $this->returnFromPayPal($paypalOrderId, $this->approvedOrder('DE'));

        $customer = $this->storeApi('/store-api/account/customer', ['associations' => ['defaultShippingAddress' => ['associations' => ['country' => []]]]]);
        static::assertTrue($customer['guest']);
        static::assertSame(GetOrderCapture::PAYER_EMAIL_ADDRESS, $customer['email']);
        static::assertSame(GetOrderCapture::PAYER_NAME_GIVEN_NAME, $customer['firstName']);
        static::assertSame(GetOrderCapture::PAYER_NAME_SURNAME, $customer['lastName']);
        static::assertSame(GetOrderCapture::PAYER_ADDRESS_ADDRESS_LINE_1, $customer['defaultShippingAddress']['street']);
        static::assertSame(GetOrderCapture::PAYER_ADDRESS_ADMIN_AREA_2, $customer['defaultShippingAddress']['city']);
        static::assertSame('DE', $customer['defaultShippingAddress']['country']['iso']);

        $order = $this->storeApi('/store-api/checkout/order');
        $requestsBefore = \count($this->sentPayPalRequests());
        $this->queuePayPalResponses([], $this->approvedOrder('DE'), CaptureOrderCapture::get());
        $payment = $this->handlePayment($order['id'], ['paypalOrderId' => $paypalOrderId, PayPalPaymentHandler::PAYPAL_EXPRESS_CHECKOUT_ID => '1']);

        static::assertNull($payment['redirectUrl']);
        $transaction = $this->fetchTransaction($order['id']);
        static::assertSame(OrderTransactionStates::STATE_PAID, $transaction->getStateMachineState()?->getTechnicalName());
        static::assertSame($paypalOrderId, $transaction->getCustomFieldsValue(SwagPayPal::ORDER_TRANSACTION_CUSTOM_FIELDS_PAYPAL_ORDER_ID));
        static::assertSame(PartnerAttributionId::PAYPAL_EXPRESS_CHECKOUT, $transaction->getCustomFieldsValue(SwagPayPal::ORDER_TRANSACTION_CUSTOM_FIELDS_PAYPAL_PARTNER_ATTRIBUTION_ID));
        static::assertSame([
            'PATCH /v2/checkout/orders/' . $paypalOrderId,
            'GET /v2/checkout/orders/' . $paypalOrderId,
            'POST /v2/checkout/orders/' . $paypalOrderId . '/capture',
        ], \array_slice($this->sentPayPalRequests(), $requestsBefore));
        $patch = $this->sentPayPalRequestBody('PATCH', '/v2/checkout/orders/' . $paypalOrderId)[0]['value'];
        static::assertSame($order['orderNumber'], $patch['invoice_id']);
        static::assertSame('200.00', $patch['amount']['value']);
        static::assertSame(GetOrderCapture::PAYER_ADDRESS_ADDRESS_LINE_1, $patch['shipping']['address']['address_line_1']);
        static::assertSame('DE', $patch['shipping']['address']['country_code']);
    }

    public function testPayPalAddressInACountryTheShopDoesNotDeliverToIsRefused(): void
    {
        $paypalOrderId = $this->openPayPalFromTheCart();

        $this->queuePayPalResponses($this->approvedOrder('US'));
        $error = $this->storeApi('/store-api/paypal/express/prepare-checkout', ['token' => $paypalOrderId], Response::HTTP_BAD_REQUEST);

        static::assertSame('SWAG_PAYPAL__MISSING_COUNTRY_ID', $error['errors'][0]['code']);
        $this->storeApi('/store-api/account/customer', [], Response::HTTP_FORBIDDEN);
    }

    public function testPayPalOrderThePayerDidNotApproveIsRefused(): void
    {
        $paypalOrderId = $this->openPayPalFromTheCart();

        $this->queuePayPalResponses([...$this->approvedOrder('DE'), 'status' => 'CREATED']);
        $this->browser->request(Request::METHOD_POST, '/store-api/paypal/express/prepare-checkout', ['token' => $paypalOrderId]);

        static::assertGreaterThanOrEqual(Response::HTTP_BAD_REQUEST, $this->browser->getResponse()->getStatusCode());
        $this->storeApi('/store-api/account/customer', [], Response::HTTP_FORBIDDEN);
    }

    public function testPayPalOrderOfAnEarlierPurchaseIsRefused(): void
    {
        $paypalOrderId = $this->openPayPalFromTheCart();
        $this->returnFromPayPal($paypalOrderId, $this->approvedOrder('DE'));
        $order = $this->storeApi('/store-api/checkout/order');
        $this->queuePayPalResponses([], $this->approvedOrder('DE'), CaptureOrderCapture::get());
        $this->handlePayment($order['id'], ['paypalOrderId' => $paypalOrderId, PayPalPaymentHandler::PAYPAL_EXPRESS_CHECKOUT_ID => '1']);

        $this->addProductToCart();
        $this->queuePayPalResponses($this->approvedOrder('DE'));
        $this->browser->request(Request::METHOD_POST, '/store-api/paypal/express/prepare-checkout', ['token' => $paypalOrderId]);

        static::assertGreaterThanOrEqual(Response::HTTP_BAD_REQUEST, $this->browser->getResponse()->getStatusCode());
        static::assertStringContainsString('PAYPAL_ORDER_ALREADY_USED', (string) $this->browser->getResponse()->getContent());
    }

    public function testPayPalIsToldTheShippingCostsForTheAddressThePayerPicks(): void
    {
        $this->openPayPalFromTheCart();
        $callbackUrl = $this->sentPayPalRequestBody('POST', '/v2/checkout/orders')['payment_source']['paypal']['experience_context']['order_update_callback_config']['callback_url'];

        $answer = $this->storeApi((string) \parse_url($callbackUrl, \PHP_URL_PATH), $this->shippingCallback('DE'));

        static::assertSame(CreateOrderCapture::ID, $answer['id']);
        $purchaseUnit = $answer['purchase_units'][0];
        static::assertSame('200.00', $purchaseUnit['amount']['value']);
        static::assertCount(1, $purchaseUnit['shipping_options']);
        static::assertTrue($purchaseUnit['shipping_options'][0]['selected']);
        static::assertSame($this->getValidShippingMethodId(), $purchaseUnit['shipping_options'][0]['id']);
        static::assertSame($purchaseUnit['amount']['breakdown']['shipping'], $purchaseUnit['shipping_options'][0]['amount']);
    }

    public function testPayPalIsToldWhenTheShopDoesNotDeliverToTheAddressThePayerPicks(): void
    {
        $this->openPayPalFromTheCart();
        $callbackUrl = $this->sentPayPalRequestBody('POST', '/v2/checkout/orders')['payment_source']['paypal']['experience_context']['order_update_callback_config']['callback_url'];

        $answer = $this->storeApi((string) \parse_url($callbackUrl, \PHP_URL_PATH), $this->shippingCallback('US'), Response::HTTP_UNPROCESSABLE_ENTITY);

        static::assertSame(['name' => 'UNPROCESSABLE_ENTITY', 'details' => [['issue' => 'COUNTRY_ERROR']]], $answer);
    }

    private function openPayPalFromTheCart(): string
    {
        $this->addProductToCart();
        $this->queuePayPalResponses(CreateOrderCapture::get());

        return $this->storeApi('/store-api/paypal/express/create-order')['token'];
    }

    /**
     * @param array<string, mixed> $approvedOrder
     */
    private function returnFromPayPal(string $paypalOrderId, array $approvedOrder): void
    {
        $this->queuePayPalResponses($approvedOrder);
        $this->storeApi('/store-api/paypal/express/prepare-checkout', ['token' => $paypalOrderId]);
        $this->browser->setServerParameter('HTTP_SW_CONTEXT_TOKEN', (string) $this->browser->getResponse()->headers->get(PlatformRequest::HEADER_CONTEXT_TOKEN));
    }

    /**
     * @return array<string, mixed>
     */
    private function shippingCallback(string $country): array
    {
        return [
            'id' => CreateOrderCapture::ID,
            'shipping_address' => ['country_code' => $country, 'postal_code' => '48624', 'admin_area_2' => 'Schöppingen'],
            'purchase_units' => [[
                'reference_id' => 'default',
                'amount' => ['currency_code' => 'EUR', 'value' => '200.00'],
            ]],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function approvedOrder(string $shippingCountry): array
    {
        $order = GetOrderCapture::get();
        $order['id'] = CreateOrderCapture::ID;
        $order['purchase_units'][0]['shipping']['address']['country_code'] = $shippingCountry;
        unset($order['purchase_units'][0]['shipping']['address']['admin_area_1']);

        return $order;
    }
}
