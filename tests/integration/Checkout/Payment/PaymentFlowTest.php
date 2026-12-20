<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Integration\Checkout\Payment;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionStates;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\IntegrationTestBehaviour;
use Swag\PayPal\SwagPayPal;
use Swag\PayPal\Test\Integration\Helper\StoreApiCheckoutTrait;
use Swag\PayPal\Test\Unit\_fixtures\RestApi\V2\CaptureOrderCapture;
use Swag\PayPal\Test\Unit\_fixtures\RestApi\V2\CaptureOrderDeclined;
use Swag\PayPal\Test\Unit\_fixtures\RestApi\V2\CreateOrderAPM;
use Swag\PayPal\Test\Unit\_fixtures\RestApi\V2\CreateOrderCapture;
use Swag\PayPal\Test\Unit\_fixtures\RestApi\V2\GetOrderAPM;
use Swag\PayPal\Test\Unit\_fixtures\RestApi\V2\GetOrderCapture;
use Swag\PayPal\Util\Lifecycle\Method\BancontactMethodData;
use Swag\PayPal\Util\Lifecycle\Method\PayLaterMethodData;
use Swag\PayPal\Util\Lifecycle\Method\PayPalMethodData;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * @internal
 */
#[Package('checkout')]
class PaymentFlowTest extends TestCase
{
    use IntegrationTestBehaviour;
    use StoreApiCheckoutTrait;

    protected function setUp(): void
    {
        $this->startCheckout(PayPalMethodData::class, PayLaterMethodData::class, BancontactMethodData::class);
    }

    public function testPayerIsSentToPayPalAndTheOrderIsPaidOnReturn(): void
    {
        $order = $this->placeOrderOverStoreApi();

        $this->queuePayPalResponses(CreateOrderCapture::get());
        $response = $this->handlePayment($order['id']);

        static::assertSame(CreateOrderCapture::APPROVE_URL, $response['redirectUrl']);
        $transaction = $this->fetchTransaction($order['id']);
        static::assertSame(OrderTransactionStates::STATE_UNCONFIRMED, $transaction->getStateMachineState()?->getTechnicalName());
        static::assertSame(CreateOrderCapture::ID, $transaction->getCustomFieldsValue(SwagPayPal::ORDER_TRANSACTION_CUSTOM_FIELDS_PAYPAL_ORDER_ID));

        $paypalOrder = $this->sentPayPalRequestBody('POST', '/v2/checkout/orders');
        static::assertSame('CAPTURE', $paypalOrder['intent']);
        static::assertSame(['currency_code' => 'EUR', 'value' => '200.00'], \array_diff_key($paypalOrder['purchase_units'][0]['amount'], ['breakdown' => true]));
        static::assertSame($order['orderNumber'], $paypalOrder['purchase_units'][0]['invoice_id']);
        static::assertSame($transaction->getId(), \json_decode($paypalOrder['purchase_units'][0]['custom_id'], true, 512, \JSON_THROW_ON_ERROR)['orderTransactionId']);
        $experienceContext = $paypalOrder['payment_source']['paypal']['experience_context'];
        static::assertStringContainsString('/payment/finalize-transaction?_sw_payment_token=', $experienceContext['return_url']);
        static::assertSame($experienceContext['return_url'] . '&cancel=1', $experienceContext['cancel_url']);

        $this->queuePayPalResponses(GetOrderCapture::get(), CaptureOrderCapture::get());
        $this->browser->request(Request::METHOD_GET, $experienceContext['return_url']);

        static::assertSame(self::FINISH_URL, $this->redirectTarget());
        $transaction = $this->fetchTransaction($order['id']);
        static::assertSame(OrderTransactionStates::STATE_PAID, $transaction->getStateMachineState()?->getTechnicalName());
        static::assertSame(CaptureOrderCapture::CAPTURE_ID, $transaction->getCustomFieldsValue(SwagPayPal::ORDER_TRANSACTION_CUSTOM_FIELDS_PAYPAL_RESOURCE_ID));
        static::assertSame([
            'POST /v2/checkout/orders',
            'GET /v2/checkout/orders/' . CreateOrderCapture::ID,
            'POST /v2/checkout/orders/' . GetOrderCapture::ID . '/capture',
        ], $this->sentPayPalRequests());
    }

    public function testUsingTheReturnUrlTwiceDoesNotCaptureAgain(): void
    {
        $order = $this->placeOrderOverStoreApi();
        $this->queuePayPalResponses(CreateOrderCapture::get());
        $this->handlePayment($order['id']);
        $returnUrl = $this->sentPayPalRequestBody('POST', '/v2/checkout/orders')['payment_source']['paypal']['experience_context']['return_url'];
        $this->queuePayPalResponses(GetOrderCapture::get(), CaptureOrderCapture::get());
        $this->browser->request(Request::METHOD_GET, $returnUrl);
        static::assertSame(self::FINISH_URL, $this->redirectTarget());

        $this->browser->request(Request::METHOD_GET, $returnUrl);

        static::assertCount(3, $this->sentPayPalRequests());
        static::assertSame(OrderTransactionStates::STATE_PAID, $this->fetchTransaction($order['id'])->getStateMachineState()?->getTechnicalName());
    }

    public function testPayerCancellingAtPayPalIsSentToTheErrorUrlAndTheTransactionIsCancelled(): void
    {
        $order = $this->placeOrderOverStoreApi();
        $this->queuePayPalResponses(CreateOrderCapture::get());
        $this->handlePayment($order['id']);
        $cancelUrl = $this->sentPayPalRequestBody('POST', '/v2/checkout/orders')['payment_source']['paypal']['experience_context']['cancel_url'];

        $this->queuePayPalResponses(\array_merge(GetOrderCapture::get(), ['id' => CreateOrderCapture::ID, 'status' => 'CREATED']));
        $this->browser->request(Request::METHOD_GET, $cancelUrl);

        static::assertSame(self::ERROR_URL . '?error-code=CHECKOUT__CUSTOMER_CANCELED_EXTERNAL_PAYMENT', $this->redirectTarget());
        static::assertSame(OrderTransactionStates::STATE_CANCELLED, $this->fetchTransaction($order['id'])->getStateMachineState()?->getTechnicalName());
    }

    public function testCancelUrlDoesNotCancelAnOrderThePayerAlreadyApproved(): void
    {
        $order = $this->placeOrderOverStoreApi();
        $this->queuePayPalResponses(CreateOrderCapture::get());
        $this->handlePayment($order['id']);
        $cancelUrl = $this->sentPayPalRequestBody('POST', '/v2/checkout/orders')['payment_source']['paypal']['experience_context']['cancel_url'];

        $this->queuePayPalResponses(\array_merge(GetOrderCapture::get(), ['id' => CreateOrderCapture::ID]));
        $this->browser->request(Request::METHOD_GET, $cancelUrl);

        static::assertSame(self::FINISH_URL, $this->redirectTarget());
        static::assertSame(OrderTransactionStates::STATE_UNCONFIRMED, $this->fetchTransaction($order['id'])->getStateMachineState()?->getTechnicalName());
    }

    public function testPayPalRefusingTheOrderFailsTheTransaction(): void
    {
        $order = $this->placeOrderOverStoreApi();

        $this->queuePayPalError(Response::HTTP_UNPROCESSABLE_ENTITY, [
            'name' => 'UNPROCESSABLE_ENTITY',
            'message' => 'The requested action could not be performed, semantically incorrect, or failed business validation.',
            'details' => [['issue' => 'PAYEE_ACCOUNT_RESTRICTED', 'description' => 'The merchant account is restricted.']],
        ]);
        $response = $this->handlePayment($order['id']);

        static::assertSame(self::ERROR_URL . '?error-code=SWAG_PAYPAL__API_PAYEE_ACCOUNT_RESTRICTED', $response['redirectUrl']);
        $transaction = $this->fetchTransaction($order['id']);
        static::assertSame(OrderTransactionStates::STATE_FAILED, $transaction->getStateMachineState()?->getTechnicalName());
        static::assertNull($transaction->getCustomFieldsValue(SwagPayPal::ORDER_TRANSACTION_CUSTOM_FIELDS_PAYPAL_ORDER_ID));
    }

    public function testDeclinedCaptureOnReturnSendsThePayerToTheErrorUrl(): void
    {
        $order = $this->placeOrderOverStoreApi();
        $this->queuePayPalResponses(CreateOrderCapture::get());
        $this->handlePayment($order['id']);
        $returnUrl = $this->sentPayPalRequestBody('POST', '/v2/checkout/orders')['payment_source']['paypal']['experience_context']['return_url'];

        $this->queuePayPalResponses(GetOrderCapture::get(), CaptureOrderDeclined::get());
        $this->browser->request(Request::METHOD_GET, $returnUrl);

        static::assertStringStartsWith(self::ERROR_URL . '?error-code=', $this->redirectTarget());
        static::assertSame(OrderTransactionStates::STATE_FAILED, $this->fetchTransaction($order['id'])->getStateMachineState()?->getTechnicalName());
    }

    public function testOrderApprovedInThePaymentButtonsIsCapturedWithoutARedirect(): void
    {
        $order = $this->placeOrderOverStoreApi(PayLaterMethodData::class);

        $this->queuePayPalResponses([], GetOrderCapture::get(), CaptureOrderCapture::get());
        $response = $this->handlePayment($order['id'], ['paypalOrderId' => GetOrderCapture::ID]);

        static::assertNull($response['redirectUrl']);
        $transaction = $this->fetchTransaction($order['id']);
        static::assertSame(OrderTransactionStates::STATE_PAID, $transaction->getStateMachineState()?->getTechnicalName());
        static::assertSame(GetOrderCapture::ID, $transaction->getCustomFieldsValue(SwagPayPal::ORDER_TRANSACTION_CUSTOM_FIELDS_PAYPAL_ORDER_ID));
        static::assertSame(CaptureOrderCapture::CAPTURE_ID, $transaction->getCustomFieldsValue(SwagPayPal::ORDER_TRANSACTION_CUSTOM_FIELDS_PAYPAL_RESOURCE_ID));
        static::assertSame([
            'PATCH /v2/checkout/orders/' . GetOrderCapture::ID,
            'GET /v2/checkout/orders/' . GetOrderCapture::ID,
            'POST /v2/checkout/orders/' . GetOrderCapture::ID . '/capture',
        ], $this->sentPayPalRequests());
        $patch = $this->sentPayPalRequestBody('PATCH', '/v2/checkout/orders/' . GetOrderCapture::ID)[0];
        static::assertSame('replace', $patch['op']);
        static::assertSame('200.00', $patch['value']['amount']['value']);
        static::assertSame($order['orderNumber'], $patch['value']['invoice_id']);
    }

    public function testPaymentButtonMethodWithoutAnApprovedOrderFailsTheTransaction(): void
    {
        $order = $this->placeOrderOverStoreApi(PayLaterMethodData::class);

        $response = $this->handlePayment($order['id']);

        static::assertStringStartsWith(self::ERROR_URL . '?error-code=', $response['redirectUrl']);
        static::assertSame(OrderTransactionStates::STATE_FAILED, $this->fetchTransaction($order['id'])->getStateMachineState()?->getTechnicalName());
        static::assertSame([], $this->sentPayPalRequests());
    }

    public function testMethodPayPalDoesNotOfferForTheBillingCountryCanNotBeOrdered(): void
    {
        $this->selectPaymentMethod(BancontactMethodData::class);
        $this->addProductToCart();

        $response = $this->storeApi('/store-api/checkout/order', [], Response::HTTP_INTERNAL_SERVER_ERROR);

        static::assertSame('CHECKOUT__CART_INVALID', $response['errors'][0]['code']);
        static::assertStringContainsString('payment-method-blocked', $response['errors'][0]['detail']);
    }

    public function testRedirectMethodIsNotCapturedByTheShopOnReturn(): void
    {
        $this->moveBillingAddressTo('BE');
        $order = $this->placeOrderOverStoreApi(BancontactMethodData::class);

        $this->queuePayPalResponses(CreateOrderAPM::get());
        $response = $this->handlePayment($order['id']);

        static::assertSame('https://sandbox.paypal.com/payment/ideal?token=' . CreateOrderAPM::ID, $response['redirectUrl']);
        $paypalOrder = $this->sentPayPalRequestBody('POST', '/v2/checkout/orders');
        static::assertSame('ORDER_COMPLETE_ON_PAYMENT_APPROVAL', $paypalOrder['processing_instruction']);
        static::assertSame('BE', $paypalOrder['payment_source']['bancontact']['country_code']);
        $returnUrl = $paypalOrder['payment_source']['bancontact']['experience_context']['return_url'];
        static::assertStringContainsString('/payment/finalize-transaction?_sw_payment_token=', $returnUrl);

        $this->queuePayPalResponses(GetOrderAPM::get());
        $this->browser->request(Request::METHOD_GET, $returnUrl);

        static::assertSame(self::FINISH_URL, $this->redirectTarget());
        static::assertSame(OrderTransactionStates::STATE_UNCONFIRMED, $this->fetchTransaction($order['id'])->getStateMachineState()?->getTechnicalName());
        static::assertSame([
            'POST /v2/checkout/orders',
            'GET /v2/checkout/orders/' . CreateOrderAPM::ID,
        ], $this->sentPayPalRequests());
    }

    private function redirectTarget(): string
    {
        $response = $this->browser->getResponse();
        static::assertSame(Response::HTTP_FOUND, $response->getStatusCode(), (string) $response->getContent());

        return (string) $response->headers->get('Location');
    }

    private function moveBillingAddressTo(string $countryIso): void
    {
        $countryId = static::getContainer()->get(Connection::class)->fetchOne('SELECT LOWER(HEX(id)) FROM country WHERE iso = ?', [$countryIso]);
        static::assertIsString($countryId);

        static::getContainer()->get('sales_channel.repository')->update([[
            'id' => $this->salesChannelId,
            'countries' => [['id' => $countryId]],
        ]], Context::createDefaultContext());
        static::getContainer()->get('customer.repository')->update([[
            'id' => $this->customerId,
            'defaultBillingAddress' => [
                'customerId' => $this->customerId,
                'firstName' => 'Max',
                'lastName' => 'Mustermann',
                'street' => 'Grote Markt 1',
                'city' => 'Brussel',
                'zipcode' => '1000',
                'salutationId' => $this->getValidSalutationId(),
                'countryId' => $countryId,
            ],
        ]], Context::createDefaultContext());
    }
}
