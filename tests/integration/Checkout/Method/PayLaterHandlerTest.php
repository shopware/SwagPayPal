<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Integration\Checkout\Method;

use Psr\Log\NullLogger;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionStateHandler;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionStates;
use Shopware\Core\Checkout\Payment\Cart\PaymentTransactionStruct;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\PayPalSDK\Struct\ConstantsV2;
use Shopware\PayPalSDK\Struct\V2\Order;
use Shopware\PayPalSDK\Struct\V2\Order\PaymentSource;
use Swag\PayPal\Checkout\Payment\Exception\PayerActionRequiredException;
use Swag\PayPal\Checkout\Payment\Method\AbstractPaymentMethodHandler;
use Swag\PayPal\Checkout\Payment\Method\PayLaterHandler;
use Swag\PayPal\Checkout\Payment\Service\OrderExecuteService;
use Swag\PayPal\Checkout\Payment\Service\OrderPatchService;
use Swag\PayPal\Checkout\Payment\Service\OrderTransactionService;
use Swag\PayPal\Checkout\Payment\Service\TransactionDataService;
use Swag\PayPal\Checkout\Payment\Service\VaultTokenService;
use Swag\PayPal\Checkout\SalesChannel\CreateOrderRoute;
use Swag\PayPal\Checkout\TestMode\TestModeScope;
use Swag\PayPal\OrdersApi\Patch\OrderNumberPatchBuilder;
use Swag\PayPal\OrdersApi\Patch\PurchaseUnitPatchBuilder;
use Swag\PayPal\RestApi\Exception\PayPalApiException;
use Swag\PayPal\RestApi\V2\Resource\OrderResource;
use Swag\PayPal\Setting\Service\CredentialsUtil;
use Swag\PayPal\Setting\Service\SettingsValidationService;
use Swag\PayPal\Setting\Settings;
use Swag\PayPal\SwagPayPal;
use Swag\PayPal\Test\Unit\_fixtures\RestApi\V2\GetOrderCapture;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * @internal
 */
#[Package('checkout')]
class PayLaterHandlerTest extends AbstractTestSyncAPMHandler
{
    public function testPayWithPayerActionRequiredConfirmsPaymentSourceAndRedirects(): void
    {
        $systemConfig = $this->createDefaultSystemConfig([Settings::SPB_APP_SWITCH_ENABLED => true]);
        $approvalUrl = 'https://www.sandbox.paypal.com/checkoutnow?token=' . GetOrderCapture::ID;
        $confirmedPaymentSource = null;
        $orderResource = $this->createMock(OrderResource::class);
        $orderResource->method('get')->willReturnCallback(static function (string $orderId): Order {
            static::assertSame(GetOrderCapture::ID, $orderId);

            return (new Order())->assign(GetOrderCapture::get());
        });
        $orderResource->expects($this->once())->method('capture')->willThrowException(
            new PayPalApiException('UNPROCESSABLE_ENTITY', 'Payer action required', Response::HTTP_UNPROCESSABLE_ENTITY, PayerActionRequiredException::ISSUE_PAYER_ACTION_REQUIRED),
        );
        $orderResource->expects($this->once())->method('confirm')
            ->with(GetOrderCapture::ID)
            ->willReturnCallback(static function (string $orderId, PaymentSource $paymentSource) use (&$confirmedPaymentSource, $approvalUrl): Order {
                $confirmedPaymentSource = $paymentSource;

                return (new Order())->assign([
                    'id' => $orderId,
                    'status' => ConstantsV2::ORDER_PAYER_ACTION_REQUIRED,
                    'links' => [['href' => $approvalUrl, 'rel' => 'payer-action', 'method' => 'GET']],
                ]);
            });
        $handler = new PayLaterHandler(
            new SettingsValidationService($systemConfig, new NullLogger(), new TestModeScope()),
            $this->stateMachineRegistry,
            new OrderExecuteService(
                $orderResource,
                new OrderTransactionStateHandler($this->stateMachineRegistry),
                new OrderNumberPatchBuilder(),
                new NullLogger(),
            ),
            new OrderPatchService($systemConfig, $this->getContainer()->get(PurchaseUnitPatchBuilder::class), $orderResource),
            new TransactionDataService(
                $this->orderTransactionRepo,
                new CredentialsUtil($systemConfig, new TestModeScope()),
                static::createStub(OrderTransactionService::class),
            ),
            $orderResource,
            static::createStub(VaultTokenService::class),
            $this->orderTransactionRepo,
            new NullLogger(),
            new TestModeScope(),
            $this->createOrderBuilder($systemConfig),
        );
        $context = Context::createDefaultContext();
        $transactionId = $this->getTransactionId($context, $this->getContainer());
        $returnUrl = 'https://example.com/payment/finalize-transaction?_sw_payment_token=testToken';

        $response = $handler->pay(new Request([], [
            AbstractPaymentMethodHandler::PAYPAL_PAYMENT_ORDER_ID_INPUT_NAME => GetOrderCapture::ID,
            'product' => 'spb',
            CreateOrderRoute::PAYPAL_BUYER_USER_AGENT => 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_5 like Mac OS X)',
        ]), new PaymentTransactionStruct($transactionId, $returnUrl), $context, null);

        static::assertNotNull($response);
        static::assertSame($approvalUrl, $response->getTargetUrl());

        static::assertInstanceOf(PaymentSource::class, $confirmedPaymentSource);
        $paypalSource = \json_decode((string) \json_encode($confirmedPaymentSource), true)['paypal'] ?? null;
        static::assertIsArray($paypalSource);
        static::assertSame($returnUrl, $paypalSource['experience_context']['return_url'] ?? null);
        static::assertSame($returnUrl . '&cancel=1', $paypalSource['experience_context']['cancel_url'] ?? null);
        static::assertSame('CONTINUE', $paypalSource['experience_context']['user_action'] ?? null);
        static::assertNull($paypalSource['experience_context']['app_switch_context'] ?? null);
        static::assertArrayNotHasKey('vault_id', $paypalSource);
        static::assertArrayNotHasKey('vault', $paypalSource['attributes'] ?? []);

        $transaction = $this->getTransaction($transactionId, $this->getContainer(), $context);
        static::assertNotNull($transaction);
        static::assertSame(
            GetOrderCapture::ID,
            $transaction->getCustomFieldsValue(SwagPayPal::ORDER_TRANSACTION_CUSTOM_FIELDS_PAYPAL_ORDER_ID),
        );
        $this->assertOrderTransactionState(OrderTransactionStates::STATE_UNCONFIRMED, $transactionId, $context);
    }

    protected function getPaymentHandlerClassName(): string
    {
        return PayLaterHandler::class;
    }
}
