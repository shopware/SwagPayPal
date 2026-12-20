<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Integration\Webhook;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionStates;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\IntegrationTestBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\KernelLifecycleManager;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Swag\PayPal\DataAbstractionLayer\VaultToken\VaultTokenCollection;
use Swag\PayPal\DataAbstractionLayer\VaultToken\VaultTokenEntity;
use Swag\PayPal\Setting\Settings;
use Swag\PayPal\SwagPayPal;
use Swag\PayPal\Test\Integration\Helper\StoreApiCheckoutTrait;
use Swag\PayPal\Test\Integration\Webhook\_fixtures\WebhookSignatureFixture;
use Swag\PayPal\Test\Unit\_fixtures\RestApi\V2\CreateOrderCapture;
use Swag\PayPal\Test\Unit\_fixtures\RestApi\V2\GetCapturedOrderCapture;
use Swag\PayPal\Test\Unit\_fixtures\RestApi\V2\GetRefundedOrderCapture;
use Swag\PayPal\Util\Lifecycle\Method\PayPalMethodData;
use Swag\PayPal\Webhook\Validation\WebhookSignatureValidator;
use Swag\PayPal\Webhook\WebhookService;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * @internal
 */
#[Package('checkout')]
class WebhookEndpointTest extends TestCase
{
    use IntegrationTestBehaviour;
    use StoreApiCheckoutTrait;

    private const TOKEN = 'webhookExecuteToken123';
    private const WEBHOOK_ID = '3S847613MC8104301';

    private string $certificateUrl;

    protected function setUp(): void
    {
        $this->startCheckout(PayPalMethodData::class);

        $systemConfig = static::getContainer()->get(SystemConfigService::class);
        $systemConfig->set(Settings::WEBHOOK_EXECUTE_TOKEN, self::TOKEN);
        $systemConfig->set(Settings::WEBHOOK_ID, self::WEBHOOK_ID);

        $this->certificateUrl = 'https://api.paypal.com/v1/notifications/certs/CERT-' . Uuid::randomHex();
        $this->certificateClient()->setResponseFactory(static fn () => new MockResponse(WebhookSignatureFixture::getCertificate()));
    }

    protected function tearDown(): void
    {
        $this->certificateClient()->setResponseFactory(null);
    }

    public function testCompletedCaptureMarksTheOrderAsPaid(): void
    {
        $order = $this->payWithoutReturning();
        $transactionId = $this->fetchTransaction($order['id'])->getId();

        $this->queuePayPalResponses(GetCapturedOrderCapture::get());
        $response = $this->deliver($this->event('PAYMENT.CAPTURE.COMPLETED', 'capture', $transactionId));

        static::assertSame(Response::HTTP_OK, $response->getStatusCode(), (string) $response->getContent());
        $transaction = $this->fetchTransaction($order['id']);
        static::assertSame(OrderTransactionStates::STATE_PAID, $transaction->getStateMachineState()?->getTechnicalName());
        static::assertSame('6F970540CL012725M', $transaction->getCustomFieldsValue(SwagPayPal::ORDER_TRANSACTION_CUSTOM_FIELDS_PAYPAL_RESOURCE_ID));
        static::assertSame('GET /v2/checkout/orders/' . CreateOrderCapture::ID, $this->sentPayPalRequests()[1]);
    }

    public function testEventDeliveredTwiceKeepsTheOrderPaid(): void
    {
        $order = $this->payWithoutReturning();
        $event = $this->event('PAYMENT.CAPTURE.COMPLETED', 'capture', $this->fetchTransaction($order['id'])->getId());
        $this->queuePayPalResponses(GetCapturedOrderCapture::get(), GetCapturedOrderCapture::get());
        $this->deliver($event);

        $response = $this->deliver($event);

        static::assertSame(Response::HTTP_OK, $response->getStatusCode(), (string) $response->getContent());
        static::assertSame(OrderTransactionStates::STATE_PAID, $this->fetchTransaction($order['id'])->getStateMachineState()?->getTechnicalName());
    }

    public function testDeniedCaptureCancelsThePayment(): void
    {
        $order = $this->payWithoutReturning();

        $response = $this->deliver($this->event('PAYMENT.CAPTURE.DENIED', 'capture', $this->fetchTransaction($order['id'])->getId()));

        static::assertSame(Response::HTTP_OK, $response->getStatusCode(), (string) $response->getContent());
        static::assertSame(OrderTransactionStates::STATE_CANCELLED, $this->fetchTransaction($order['id'])->getStateMachineState()?->getTechnicalName());
    }

    #[DataProvider('dataProviderRefunds')]
    public function testRefundAtPayPalIsAppliedToThePaidOrder(string $totalRefunded, string $expectedState): void
    {
        $order = $this->payWithoutReturning();
        $transactionId = $this->fetchTransaction($order['id'])->getId();
        $this->queuePayPalResponses(GetCapturedOrderCapture::get());
        $this->deliver($this->event('PAYMENT.CAPTURE.COMPLETED', 'capture', $transactionId));

        $refund = $this->event('PAYMENT.CAPTURE.REFUNDED', 'refund', $transactionId);
        $refund['resource']['seller_payable_breakdown'] = ['total_refunded_amount' => ['currency_code' => 'EUR', 'value' => $totalRefunded]];
        $this->queuePayPalResponses(GetRefundedOrderCapture::get());
        $response = $this->deliver($refund);

        static::assertSame(Response::HTTP_OK, $response->getStatusCode(), (string) $response->getContent());
        static::assertSame($expectedState, $this->fetchTransaction($order['id'])->getStateMachineState()?->getTechnicalName());
    }

    public static function dataProviderRefunds(): \Generator
    {
        yield 'the whole order amount' => ['200.00', OrderTransactionStates::STATE_REFUNDED];
        yield 'a part of the order amount' => ['50.00', OrderTransactionStates::STATE_PARTIALLY_REFUNDED];
    }

    public function testPayPalAccountSavedAtPayPalIsStoredAndForgottenWhenPayPalRemovesIt(): void
    {
        $this->payWithoutReturning();
        $paypalOrder = GetCapturedOrderCapture::get();
        $paypalOrder['payment_source'] = ['paypal' => ['email_address' => 'payer@example.com']];
        $token = [
            'id' => 'WH-' . Uuid::randomHex(),
            'event_type' => 'VAULT.PAYMENT-TOKEN.CREATED',
            'resource_type' => 'payment_token',
            'resource_version' => '3.0',
            'resource' => [
                'id' => '8kk845d9ax5hk',
                'customer' => ['id' => 'paypalCustomerId'],
                'metadata' => ['order_id' => CreateOrderCapture::ID],
            ],
        ];

        $this->queuePayPalResponses($paypalOrder);
        $response = $this->deliver($token);

        static::assertSame(Response::HTTP_OK, $response->getStatusCode(), (string) $response->getContent());
        static::assertSame(['8kk845d9ax5hk' => 'payer@example.com'], $this->savedPayPalAccounts());

        $response = $this->deliver([...$token, 'event_type' => 'VAULT.PAYMENT-TOKEN.DELETED']);

        static::assertSame(Response::HTTP_OK, $response->getStatusCode(), (string) $response->getContent());
        static::assertSame([], $this->savedPayPalAccounts());
    }

    public function testDeliveryWithAnotherTokenIsRejected(): void
    {
        $order = $this->payWithoutReturning();

        $response = $this->deliver($this->event('PAYMENT.CAPTURE.COMPLETED', 'capture', $this->fetchTransaction($order['id'])->getId()), token: 'anotherToken');

        static::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        static::assertSame(OrderTransactionStates::STATE_UNCONFIRMED, $this->fetchTransaction($order['id'])->getStateMachineState()?->getTechnicalName());
    }

    public function testDeliverySignedForAnotherWebhookIsRejected(): void
    {
        $order = $this->payWithoutReturning();

        $response = $this->deliver($this->event('PAYMENT.CAPTURE.COMPLETED', 'capture', $this->fetchTransaction($order['id'])->getId()), signedForWebhookId: 'anotherWebhookId');

        static::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        static::assertSame(OrderTransactionStates::STATE_UNCONFIRMED, $this->fetchTransaction($order['id'])->getStateMachineState()?->getTechnicalName());
    }

    public function testReplayedDeliveryFromLastWeekIsRejected(): void
    {
        $order = $this->payWithoutReturning();

        $response = $this->deliver(
            $this->event('PAYMENT.CAPTURE.COMPLETED', 'capture', $this->fetchTransaction($order['id'])->getId()),
            transmissionTime: WebhookSignatureFixture::getTransmissionTime(-7 * 86400),
        );

        static::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        static::assertSame(OrderTransactionStates::STATE_UNCONFIRMED, $this->fetchTransaction($order['id'])->getStateMachineState()?->getTechnicalName());
    }

    public function testEventForAnUnknownTransactionIsRejectedSoPayPalSendsItAgain(): void
    {
        $response = $this->deliver($this->event('PAYMENT.CAPTURE.COMPLETED', 'capture', Uuid::randomHex()));

        static::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
    }

    public function testEventOfAnotherShopUsingTheSamePayPalAccountIsAccepted(): void
    {
        $event = $this->event('PAYMENT.CAPTURE.COMPLETED', 'capture', Uuid::randomHex());
        $event['resource']['custom_id'] = 'order-4711-of-another-system';

        $response = $this->deliver($event);

        static::assertSame(Response::HTTP_OK, $response->getStatusCode(), (string) $response->getContent());
    }

    public function testEventTypeThePluginDoesNotHandleIsAccepted(): void
    {
        $response = $this->deliver($this->event('CUSTOMER.DISPUTE.CREATED', 'dispute', Uuid::randomHex()));

        static::assertSame(Response::HTTP_OK, $response->getStatusCode(), (string) $response->getContent());
    }

    /**
     * The payer is still at PayPal: the transaction knows its PayPal order, but nothing is captured yet.
     *
     * @return array<string, mixed>
     */
    private function payWithoutReturning(): array
    {
        $order = $this->placeOrderOverStoreApi();
        $this->queuePayPalResponses(CreateOrderCapture::get());
        $this->handlePayment($order['id']);
        static::assertSame(OrderTransactionStates::STATE_UNCONFIRMED, $this->fetchTransaction($order['id'])->getStateMachineState()?->getTechnicalName());

        return $order;
    }

    /**
     * @return array<string, mixed>
     */
    private function event(string $eventType, string $resourceType, string $orderTransactionId): array
    {
        return [
            'id' => 'WH-' . Uuid::randomHex(),
            'event_type' => $eventType,
            'resource_type' => $resourceType,
            'resource_version' => '2.0',
            'resource' => [
                'id' => '6F970540CL012725M',
                'status' => 'COMPLETED',
                'final_capture' => true,
                'amount' => ['currency_code' => 'EUR', 'value' => '200.00'],
                'custom_id' => \json_encode(['orderTransactionId' => $orderTransactionId], \JSON_THROW_ON_ERROR),
            ],
        ];
    }

    /**
     * @param array<string, mixed> $event
     */
    private function deliver(array $event, string $token = self::TOKEN, string $signedForWebhookId = self::WEBHOOK_ID, ?string $transmissionTime = null): Response
    {
        $body = \json_encode($event, \JSON_THROW_ON_ERROR);
        $server = ['CONTENT_TYPE' => 'application/json'];
        $headers = WebhookSignatureFixture::createHeaders($body, $signedForWebhookId, $transmissionTime);
        $headers[WebhookSignatureValidator::HEADER_CERT_URL] = $this->certificateUrl;
        foreach ($headers as $header => $value) {
            $server['HTTP_' . \strtoupper(\str_replace('-', '_', $header))] = $value;
        }

        $browser = KernelLifecycleManager::createBrowser(static::getKernel());
        $browser->request(Request::METHOD_POST, '/api/_action/paypal/webhook/execute?' . WebhookService::PAYPAL_WEBHOOK_TOKEN_NAME . '=' . $token, [], [], $server, $body);

        return $browser->getResponse();
    }

    /**
     * @return array<string, string> the payer's PayPal account by PayPal's token
     */
    private function savedPayPalAccounts(): array
    {
        $criteria = (new Criteria())->addFilter(new EqualsFilter('mainMapping.customerId', $this->customerId));
        /** @var VaultTokenCollection $tokens */
        $tokens = static::getContainer()->get('swag_paypal_vault_token.repository')->search($criteria, Context::createDefaultContext())->getEntities();

        return \array_column(\array_map(static fn (VaultTokenEntity $token) => [$token->getToken(), $token->getIdentifier()], \array_values($tokens->getElements())), 1, 0);
    }

    private function certificateClient(): MockHttpClient
    {
        // @phpstan-ignore symfonyContainer.serviceNotFound (only registered in the test environment)
        $client = static::getContainer()->get('swag_paypal.webhook.certificate_client');
        static::assertInstanceOf(MockHttpClient::class, $client);

        return $client;
    }
}
