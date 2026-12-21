<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Integration\OrdersApi\Administration;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionStates;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\AdminApiTestBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\IntegrationTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Swag\PayPal\Setting\Settings;
use Swag\PayPal\SwagPayPal;
use Swag\PayPal\Test\Integration\Helper\StoreApiCheckoutTrait;
use Swag\PayPal\Test\Unit\_fixtures\RestApi\V2\AuthorizeOrderAuthorization;
use Swag\PayPal\Test\Unit\_fixtures\RestApi\V2\CaptureAuthorization;
use Swag\PayPal\Test\Unit\_fixtures\RestApi\V2\CreateOrderCapture;
use Swag\PayPal\Test\Unit\_fixtures\RestApi\V2\GetAuthorizedOrderAuthorization;
use Swag\PayPal\Test\Unit\_fixtures\RestApi\V2\GetOrderAuthorization;
use Swag\PayPal\Test\Unit\_fixtures\RestApi\V2\GetRefundedOrderCapture;
use Swag\PayPal\Test\Unit\_fixtures\RestApi\V2\RefundCapture;
use Swag\PayPal\Util\Lifecycle\Method\PayPalMethodData;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * @internal
 */
#[Package('checkout')]
class AdminPaymentActionsTest extends TestCase
{
    use AdminApiTestBehaviour;
    use IntegrationTestBehaviour;
    use StoreApiCheckoutTrait;

    private const AUTHORIZATION_ID = '98J050951B687083U';

    protected function setUp(): void
    {
        $this->startCheckout(PayPalMethodData::class);
        static::getContainer()->get(SystemConfigService::class)->set(Settings::INTENT, 'AUTHORIZE');
    }

    public function testAuthorizationIsCapturedInFull(): void
    {
        $order = $this->authorizeOrder();
        $transaction = $this->fetchTransaction($order['id']);

        $this->queuePayPalResponses([...CaptureAuthorization::get(), 'final_capture' => true]);
        $response = $this->adminApi($this->getBrowser(), '/api/_action/paypal-v2/capture-authorization/' . $transaction->getId() . '/' . self::AUTHORIZATION_ID, [
            'amount' => '200.00',
            'currency' => 'EUR',
            'isFinal' => true,
        ]);

        static::assertSame(Response::HTTP_OK, $response->getStatusCode(), (string) $response->getContent());
        static::assertSame(OrderTransactionStates::STATE_PAID, $this->fetchTransaction($order['id'])->getStateMachineState()?->getTechnicalName());
        $capture = $this->sentPayPalRequestBody('POST', '/v2/payments/authorizations/' . self::AUTHORIZATION_ID . '/capture');
        static::assertSame(['currency_code' => 'EUR', 'value' => '200.00'], $capture['amount']);
        static::assertTrue($capture['final_capture']);
    }

    public function testPartialCaptureLeavesTheOrderPartiallyPaid(): void
    {
        $order = $this->authorizeOrder();
        $transaction = $this->fetchTransaction($order['id']);

        $this->queuePayPalResponses(CaptureAuthorization::get());
        $response = $this->adminApi($this->getBrowser(), '/api/_action/paypal-v2/capture-authorization/' . $transaction->getId() . '/' . self::AUTHORIZATION_ID, [
            'amount' => '50.00',
            'currency' => 'EUR',
            'isFinal' => false,
        ]);

        static::assertSame(Response::HTTP_OK, $response->getStatusCode(), (string) $response->getContent());
        static::assertSame(OrderTransactionStates::STATE_PARTIALLY_PAID, $this->fetchTransaction($order['id'])->getStateMachineState()?->getTechnicalName());
        static::assertFalse($this->sentPayPalRequestBody('POST', '/v2/payments/authorizations/' . self::AUTHORIZATION_ID . '/capture')['final_capture']);
    }

    public function testVoidedAuthorizationCancelsThePayment(): void
    {
        $order = $this->authorizeOrder();
        $transaction = $this->fetchTransaction($order['id']);

        $this->queuePayPalResponses([]);
        $response = $this->adminApi($this->getBrowser(), '/api/_action/paypal-v2/void-authorization/' . $transaction->getId() . '/' . self::AUTHORIZATION_ID);

        static::assertSame(Response::HTTP_NO_CONTENT, $response->getStatusCode(), (string) $response->getContent());
        static::assertSame(OrderTransactionStates::STATE_CANCELLED, $this->fetchTransaction($order['id'])->getStateMachineState()?->getTechnicalName());
        static::assertContains('POST /v2/payments/authorizations/' . self::AUTHORIZATION_ID . '/void', $this->sentPayPalRequests());
    }

    #[DataProvider('dataProviderRefunds')]
    public function testCaptureIsRefunded(string $totalRefunded, string $expectedState): void
    {
        $order = $this->authorizeOrder();
        $transaction = $this->fetchTransaction($order['id']);
        $this->queuePayPalResponses([...CaptureAuthorization::get(), 'final_capture' => true]);
        $this->adminApi($this->getBrowser(), '/api/_action/paypal-v2/capture-authorization/' . $transaction->getId() . '/' . self::AUTHORIZATION_ID, ['amount' => '200.00', 'currency' => 'EUR']);

        $refund = RefundCapture::get();
        $refund['seller_payable_breakdown']['total_refunded_amount']['value'] = $totalRefunded;
        $this->queuePayPalResponses($refund, GetRefundedOrderCapture::get());
        $response = $this->adminApi($this->getBrowser(), '/api/_action/paypal-v2/refund-capture/' . $transaction->getId() . '/' . CaptureAuthorization::ID . '/' . CreateOrderCapture::ID, [
            'amount' => $totalRefunded,
            'currency' => 'EUR',
            'noteToPayer' => 'As agreed on the phone',
        ]);

        static::assertSame(Response::HTTP_OK, $response->getStatusCode(), (string) $response->getContent());
        static::assertSame($expectedState, $this->fetchTransaction($order['id'])->getStateMachineState()?->getTechnicalName());
        $sent = $this->sentPayPalRequestBody('POST', '/v2/payments/captures/' . CaptureAuthorization::ID . '/refund');
        static::assertSame(['currency_code' => 'EUR', 'value' => $totalRefunded], $sent['amount']);
        static::assertSame('As agreed on the phone', $sent['note_to_payer']);
    }

    public static function dataProviderRefunds(): \Generator
    {
        yield 'the whole order amount' => ['200.00', OrderTransactionStates::STATE_REFUNDED];
        yield 'a part of the order amount' => ['50.00', OrderTransactionStates::STATE_PARTIALLY_REFUNDED];
    }

    /**
     * @param list<string> $privileges
     */
    #[DataProvider('dataProviderMissingPrivileges')]
    public function testActionIsRefusedWithoutItsPrivilege(string $action, array $privileges): void
    {
        $order = $this->authorizeOrder();
        $transaction = $this->fetchTransaction($order['id']);
        $requestsBefore = $this->sentPayPalRequests();

        $response = $this->adminApi(
            $this->createClient(null, false, true, [], $privileges),
            \sprintf('/api/_action/paypal-v2/%s/%s/%s', $action, $transaction->getId(), self::AUTHORIZATION_ID . ($action === 'refund-capture' ? '/' . CreateOrderCapture::ID : '')),
            ['amount' => '200.00', 'currency' => 'EUR'],
        );

        static::assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode(), (string) $response->getContent());
        static::assertSame(OrderTransactionStates::STATE_AUTHORIZED, $this->fetchTransaction($order['id'])->getStateMachineState()?->getTechnicalName());
        static::assertSame($requestsBefore, $this->sentPayPalRequests());
    }

    public static function dataProviderMissingPrivileges(): \Generator
    {
        yield 'capture as a viewer' => ['capture-authorization', ['order.viewer']];
        yield 'void as a viewer' => ['void-authorization', ['order.viewer']];
        yield 'refund as an order editor' => ['refund-capture', ['order.viewer', 'order.editor', 'order_refund.viewer']];
    }

    public function testViewerReadsThePayPalOrderOfATransaction(): void
    {
        $order = $this->authorizeOrder();
        $transaction = $this->fetchTransaction($order['id']);

        $this->queuePayPalResponses(GetAuthorizedOrderAuthorization::get());
        $viewer = $this->createClient(null, false, true, [], ['order.viewer']);
        $viewer->request(Request::METHOD_GET, '/api/paypal-v2/order/' . $transaction->getId() . '/' . CreateOrderCapture::ID);

        static::assertSame(Response::HTTP_OK, $viewer->getResponse()->getStatusCode(), (string) $viewer->getResponse()->getContent());
        $paypalOrder = \json_decode((string) $viewer->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        static::assertSame(GetAuthorizedOrderAuthorization::ID, $paypalOrder['id']);
        static::assertSame('AUTHORIZE', $paypalOrder['intent']);
    }

    public function testActionForAnUnknownTransactionDoesNotReachPayPal(): void
    {
        $response = $this->adminApi($this->getBrowser(), '/api/_action/paypal-v2/void-authorization/' . Uuid::randomHex() . '/' . self::AUTHORIZATION_ID);

        static::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode(), (string) $response->getContent());
        static::assertSame([], $this->sentPayPalRequests());
    }

    /**
     * @param array<string, mixed> $body
     */
    private function adminApi(KernelBrowser $browser, string $path, array $body = []): Response
    {
        $browser->request(Request::METHOD_POST, $path, [], [], ['CONTENT_TYPE' => 'application/json'], \json_encode($body, \JSON_THROW_ON_ERROR));

        return $browser->getResponse();
    }

    /**
     * @return array<string, mixed>
     */
    private function authorizeOrder(): array
    {
        $order = $this->placeOrderOverStoreApi();
        $this->queuePayPalResponses(CreateOrderCapture::get());
        $this->handlePayment($order['id']);
        $paypalOrder = $this->sentPayPalRequestBody('POST', '/v2/checkout/orders');
        static::assertSame('AUTHORIZE', $paypalOrder['intent']);

        $this->queuePayPalResponses(GetOrderAuthorization::get(), AuthorizeOrderAuthorization::get());
        $this->browser->request(Request::METHOD_GET, $paypalOrder['payment_source']['paypal']['experience_context']['return_url']);
        static::assertSame(self::FINISH_URL, $this->browser->getResponse()->headers->get('Location'));
        $transaction = $this->fetchTransaction($order['id']);
        static::assertSame(OrderTransactionStates::STATE_AUTHORIZED, $transaction->getStateMachineState()?->getTechnicalName());
        static::assertSame(self::AUTHORIZATION_ID, $transaction->getCustomFieldsValue(SwagPayPal::ORDER_TRANSACTION_CUSTOM_FIELDS_PAYPAL_RESOURCE_ID));

        return $order;
    }
}
