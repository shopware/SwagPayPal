<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Integration\Checkout\Payment;

use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionStates;
use Shopware\Core\Checkout\Payment\Cart\PaymentRecurringProcessor;
use Shopware\Core\Checkout\Payment\PaymentException;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Pricing\CashRoundingConfig;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\IntegrationTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\StateMachine\Loader\InitialStateIdLoader;
use Swag\PayPal\Checkout\Payment\Service\VaultTokenService;
use Swag\PayPal\DataAbstractionLayer\VaultToken\VaultTokenCollection;
use Swag\PayPal\DataAbstractionLayer\VaultToken\VaultTokenEntity;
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
class SavedPaymentMethodTest extends TestCase
{
    use IntegrationTestBehaviour;
    use StoreApiCheckoutTrait;

    private const VAULT_TOKEN = '8kk845d9ax5hk';
    private const NEXT_PAYPAL_ORDER_ID = '7YH53119ML8957234';

    protected function setUp(): void
    {
        $this->startCheckout(PayPalMethodData::class);
    }

    public function testSavedPayPalAccountPaysTheNextOrderWithoutSendingThePayerToPayPal(): void
    {
        $this->payAndSaveThePayPalAccount($this->placeOrderOverStoreApi(), ['createVault' => true]);
        static::assertSame([self::VAULT_TOKEN], \array_values($this->savedTokens()));

        $nextOrder = $this->placeOrderOverStoreApi();
        $requestsBefore = \count($this->sentPayPalRequests());
        $this->queuePayPalResponses(CaptureOrderCapture::get());
        $payment = $this->handlePayment($nextOrder['id']);

        static::assertNull($payment['redirectUrl']);
        static::assertSame(OrderTransactionStates::STATE_PAID, $this->fetchTransaction($nextOrder['id'])->getStateMachineState()?->getTechnicalName());
        static::assertSame(['POST /v2/checkout/orders'], \array_slice($this->sentPayPalRequests(), $requestsBefore));
        $source = $this->sentPayPalRequestBody('POST', '/v2/checkout/orders')['payment_source']['paypal'];
        static::assertSame(self::VAULT_TOKEN, $source['vault_id']);
        static::assertNull($source['experience_context'] ?? null);
    }

    public function testNothingIsSavedForAPayerWhoDidNotAskForIt(): void
    {
        $this->payAndSaveThePayPalAccount($this->placeOrderOverStoreApi(), [], false);

        static::assertSame([], $this->savedTokens());
    }

    public function testAccountTheCustomerRemovedIsNotChargedAgain(): void
    {
        $this->payAndSaveThePayPalAccount($this->placeOrderOverStoreApi(), ['createVault' => true]);

        $this->browser->request(Request::METHOD_POST, '/store-api/paypal/vault/clear');
        static::assertSame(Response::HTTP_NO_CONTENT, $this->browser->getResponse()->getStatusCode(), (string) $this->browser->getResponse()->getContent());

        $nextOrder = $this->placeOrderOverStoreApi();
        $this->queuePayPalResponses([...CreateOrderCapture::get(), 'id' => self::NEXT_PAYPAL_ORDER_ID]);
        $payment = $this->handlePayment($nextOrder['id']);

        static::assertSame(CreateOrderCapture::APPROVE_URL, $payment['redirectUrl']);
        static::assertNull($this->sentPayPalRequestBody('POST', '/v2/checkout/orders')['payment_source']['paypal']['vault_id'] ?? null);
    }

    public function testAnotherCustomerDoesNotPayWithTheSavedAccount(): void
    {
        $this->payAndSaveThePayPalAccount($this->placeOrderOverStoreApi(), ['createVault' => true]);

        $this->customerId = $this->login($this->browser);
        $order = $this->placeOrderOverStoreApi();
        $this->queuePayPalResponses([...CreateOrderCapture::get(), 'id' => self::NEXT_PAYPAL_ORDER_ID]);
        $payment = $this->handlePayment($order['id']);

        static::assertSame(CreateOrderCapture::APPROVE_URL, $payment['redirectUrl']);
        static::assertNull($this->sentPayPalRequestBody('POST', '/v2/checkout/orders')['payment_source']['paypal']['vault_id'] ?? null);
    }

    public function testSubscriptionOrderSavesThePayPalAccountWithoutBeingAsked(): void
    {
        $order = $this->placeOrderOverStoreApi();
        $subscriptionId = $this->subscribeWith($order['id']);

        $this->payAndSaveThePayPalAccount($order);

        $tokens = $this->savedTokens();
        static::assertSame([self::VAULT_TOKEN], \array_values($tokens));
        static::assertSame(
            [\sprintf(VaultTokenService::CUSTOM_FIELD_SUBSCRIPTION_VAULT, $this->paymentMethodIds[PayPalMethodData::class]) => \array_key_first($tokens)],
            $this->subscriptionCustomFields($subscriptionId),
        );
    }

    public function testRenewalIsPaidWithTheSavedPayPalAccount(): void
    {
        $order = $this->placeOrderOverStoreApi();
        $subscriptionId = $this->subscribeWith($order['id']);
        $this->payAndSaveThePayPalAccount($order);

        $renewal = $this->placeRenewalOrder($subscriptionId);
        $requestsBefore = \count($this->sentPayPalRequests());
        $this->queuePayPalResponses(CaptureOrderCapture::get());
        static::getContainer()->get(PaymentRecurringProcessor::class)->processRecurring($renewal['id'], Context::createDefaultContext());

        static::assertSame(OrderTransactionStates::STATE_PAID, $this->fetchTransaction($renewal['id'])->getStateMachineState()?->getTechnicalName());
        static::assertSame(['POST /v2/checkout/orders'], \array_slice($this->sentPayPalRequests(), $requestsBefore));
        $source = $this->sentPayPalRequestBody('POST', '/v2/checkout/orders')['payment_source']['paypal'];
        static::assertSame(self::VAULT_TOKEN, $source['vault_id']);
        static::assertNull($source['experience_context'] ?? null);
    }

    public function testRenewalFailsWhenPayPalWantsThePayerToApprove(): void
    {
        $order = $this->placeOrderOverStoreApi();
        $subscriptionId = $this->subscribeWith($order['id']);
        $this->payAndSaveThePayPalAccount($order);

        $renewal = $this->placeRenewalOrder($subscriptionId);
        $this->queuePayPalResponses([...CreateOrderCapture::get(), 'id' => self::NEXT_PAYPAL_ORDER_ID, 'status' => 'PAYER_ACTION_REQUIRED']);

        try {
            static::getContainer()->get(PaymentRecurringProcessor::class)->processRecurring($renewal['id'], Context::createDefaultContext());
            static::fail('The renewal must not succeed');
        } catch (PaymentException $e) {
            static::assertSame(PaymentException::PAYMENT_RECURRING_PROCESS_INTERRUPTED, $e->getErrorCode());
        }

        static::assertSame(OrderTransactionStates::STATE_FAILED, $this->fetchTransaction($renewal['id'])->getStateMachineState()?->getTechnicalName());
    }

    /**
     * @param array<string, mixed> $order
     * @param array<string, mixed> $paymentDetails
     */
    private function payAndSaveThePayPalAccount(array $order, array $paymentDetails = [], bool $expectVaulting = true): void
    {
        $this->queuePayPalResponses(CreateOrderCapture::get());
        $this->handlePayment($order['id'], $paymentDetails);
        $paypalOrder = $this->sentPayPalRequestBody('POST', '/v2/checkout/orders');
        $source = $paypalOrder['payment_source']['paypal'];
        static::assertSame($expectVaulting ? 'ON_SUCCESS' : null, $source['attributes']['vault']['store_in_vault'] ?? null);
        static::assertSame($expectVaulting ? 'MERCHANT' : null, $source['attributes']['vault']['usage_type'] ?? null);

        $captured = CaptureOrderCapture::get();
        if ($expectVaulting) {
            $captured['payment_source'] = ['paypal' => [
                'email_address' => 'payer@example.com',
                'attributes' => ['vault' => ['id' => self::VAULT_TOKEN, 'status' => 'VAULTED', 'customer' => ['id' => 'paypalCustomerId']]],
            ]];
        }
        $this->queuePayPalResponses(GetOrderCapture::get(), $captured);
        $this->browser->request(Request::METHOD_GET, $source['experience_context']['return_url']);
        static::assertSame(OrderTransactionStates::STATE_PAID, $this->fetchTransaction($order['id'])->getStateMachineState()?->getTechnicalName());
    }

    /**
     * @return array<string, string> PayPal's tokens by the ID the shop keeps them under
     */
    private function savedTokens(): array
    {
        $criteria = (new Criteria())->addFilter(
            new EqualsFilter('mainMapping.customerId', $this->customerId),
            new EqualsFilter('mainMapping.paymentMethodId', $this->paymentMethodIds[PayPalMethodData::class]),
        );
        /** @var VaultTokenCollection $tokens */
        $tokens = static::getContainer()->get('swag_paypal_vault_token.repository')->search($criteria, Context::createDefaultContext())->getEntities();

        return $tokens->map(static fn (VaultTokenEntity $token) => $token->getToken());
    }

    private function subscribeWith(string $initialOrderId): string
    {
        if (!static::getContainer()->has('subscription.repository')) {
            static::markTestSkipped('Subscriptions need SwagCommercial');
        }

        $id = Uuid::randomHex();
        $address = [
            'countryId' => $this->getValidCountryId(),
            'firstName' => 'Max',
            'lastName' => 'Mustermann',
            'street' => 'Ebbinghoff 10',
            'city' => 'Schöppingen',
        ];
        $rounding = (new CashRoundingConfig(2, 0.01, true))->jsonSerialize();

        static::getContainer()->get('subscription.repository')->create([[
            'id' => $id,
            'convertedOrder' => [],
            'subscriptionNumber' => '10000',
            'nextSchedule' => new \DateTimeImmutable('+1 month'),
            'salesChannelId' => $this->salesChannelId,
            'subscriptionPlanName' => 'Monthly coffee',
            'subscriptionIntervalName' => 'Every month',
            'dateInterval' => 'P1M',
            'cronInterval' => '* * * * *',
            'initialExecutionCount' => 0,
            'remainingExecutionCount' => 0,
            'billingAddress' => ['id' => Uuid::randomHex(), 'subscriptionId' => $id, ...$address],
            'shippingAddress' => ['id' => Uuid::randomHex(), 'subscriptionId' => $id, ...$address],
            'shippingMethodId' => $this->getValidShippingMethodId(),
            'paymentMethodId' => $this->paymentMethodIds[PayPalMethodData::class],
            'currencyId' => Defaults::CURRENCY,
            'languageId' => Defaults::LANGUAGE_SYSTEM,
            'stateId' => static::getContainer()->get(InitialStateIdLoader::class)->get('subscription.state'),
            'itemRounding' => $rounding,
            'totalRounding' => $rounding,
            'initialOrderId' => $initialOrderId,
        ]], Context::createDefaultContext());
        // SwagCommercial for Shopware 6.7.0.0 finds the subscription of a payment only through its orders
        static::getContainer()->get('order.repository')->update([['id' => $initialOrderId, 'subscriptionId' => $id]], Context::createDefaultContext());

        return $id;
    }

    /**
     * @return array<string, mixed>
     */
    private function placeRenewalOrder(string $subscriptionId): array
    {
        $order = $this->placeOrderOverStoreApi();
        static::getContainer()->get('order.repository')->update([['id' => $order['id'], 'subscriptionId' => $subscriptionId]], Context::createDefaultContext());

        return $order;
    }

    /**
     * @return array<mixed>
     */
    private function subscriptionCustomFields(string $subscriptionId): array
    {
        $subscription = static::getContainer()->get('subscription.repository')->search(new Criteria([$subscriptionId]), Context::createDefaultContext())->getEntities()->first();
        static::assertNotNull($subscription);
        $customFields = $subscription->get('customFields');
        static::assertIsArray($customFields);

        return $customFields;
    }
}
