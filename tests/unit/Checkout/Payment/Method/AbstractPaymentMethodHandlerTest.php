<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Unit\Checkout\Payment\Method;

use Monolog\Level;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Log\NullLogger;
use Shopware\Core\Checkout\Order\Aggregate\OrderCustomer\OrderCustomerEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionDefinition;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionEntity;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Checkout\Payment\Cart\PaymentTransactionStruct;
use Shopware\Core\Checkout\Payment\PaymentException;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\System\StateMachine\StateMachineRegistry;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;
use Shopware\Core\Test\TestDefaults;
use Shopware\PayPalSDK\Exception\ApiException;
use Shopware\PayPalSDK\Struct\V2\Common\Link;
use Shopware\PayPalSDK\Struct\V2\Common\LinkCollection;
use Shopware\PayPalSDK\Struct\V2\Order;
use Shopware\PayPalSDK\Struct\V2\Order\PaymentSource;
use Shopware\PayPalSDK\Struct\V2\Order\PaymentSource\Common\Attributes;
use Shopware\PayPalSDK\Struct\V2\Order\PaymentSource\Common\Attributes\Vault;
use Shopware\PayPalSDK\Struct\V2\Order\PaymentSource\Common\ExperienceContext;
use Shopware\PayPalSDK\Struct\V2\Order\PaymentSource\Paypal;
use Shopware\PayPalSDK\Struct\V2\Order\PaymentSource\Venmo;
use Swag\PayPal\Checkout\Payment\Exception\PayerActionRequiredException;
use Swag\PayPal\Checkout\Payment\Method\AbstractPaymentMethodHandler;
use Swag\PayPal\Checkout\Payment\Method\VenmoHandler;
use Swag\PayPal\Checkout\Payment\PayPalPaymentHandler;
use Swag\PayPal\Checkout\Payment\Service\OrderExecuteService;
use Swag\PayPal\Checkout\Payment\Service\OrderPatchService;
use Swag\PayPal\Checkout\Payment\Service\TransactionDataService;
use Swag\PayPal\Checkout\Payment\Service\VaultTokenService;
use Swag\PayPal\Checkout\SalesChannel\CreateOrderRoute;
use Swag\PayPal\Checkout\TestMode\TestModeScope;
use Swag\PayPal\DataAbstractionLayer\VaultToken\VaultTokenEntity;
use Swag\PayPal\OrdersApi\Builder\AbstractOrderBuilder;
use Swag\PayPal\RestApi\Exception\PayPalApiException;
use Swag\PayPal\RestApi\V2\Resource\OrderResource;
use Swag\PayPal\Setting\Service\SettingsValidationServiceInterface;
use Swag\PayPal\SwagPayPal;
use Swag\PayPal\Test\Unit\_fixtures\TestOrderFactory;
use Swag\PayPal\Test\Unit\Util\Log\PayPalLogTrait;
use Swag\PayPal\Util\Log\Log;
use Swag\PayPal\Util\Log\LogCode;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(AbstractPaymentMethodHandler::class)]
class AbstractPaymentMethodHandlerTest extends TestCase
{
    use PayPalLogTrait;

    private const TRANSACTION_ID = '0199633a7f147221b5db96bf83dfc774';
    private const PAYPAL_ORDER_ID = 'paypalOrderId';
    private const RETURN_URL = 'https://example.com/payment/finalize-transaction';
    private const CONFIRMED_APPROVAL_URL = 'https://www.sandbox.paypal.com/checkoutnow?token=' . self::PAYPAL_ORDER_ID . '&confirmed=1';
    private const MOBILE_USER_AGENT = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_5 like Mac OS X) Mobile/15E148 Safari/604.1';

    private OrderResource&MockObject $orderResource;

    private OrderExecuteService&MockObject $orderExecuteService;

    private VaultTokenService&MockObject $vaultTokenService;

    private TransactionDataService&MockObject $transactionDataService;

    private PayPalPaymentHandler $handler;

    private OrderTransactionEntity $orderTransaction;

    private PayerActionRequiredException $payerActionRequired;

    private Order $paypalOrder;

    protected function setUp(): void
    {
        $order = new OrderEntity();
        $order->setId('order-id');
        $order->setOrderNumber('10000');
        $order->setSalesChannelId(TestDefaults::SALES_CHANNEL);
        $orderCustomer = new OrderCustomerEntity();
        $orderCustomer->setCustomerId('customerId');
        $order->setOrderCustomer($orderCustomer);

        $this->orderTransaction = new OrderTransactionEntity();
        $this->orderTransaction->setId(self::TRANSACTION_ID);
        $this->orderTransaction->setOrder($order);

        $this->paypalOrder = new Order();
        $this->paypalOrder->setId(self::PAYPAL_ORDER_ID);
        $this->paypalOrder->setPaymentSource(new PaymentSource());

        $this->orderResource = $this->createMock(OrderResource::class);
        $this->orderExecuteService = $this->createMock(OrderExecuteService::class);
        $this->vaultTokenService = $this->createMock(VaultTokenService::class);
        $this->transactionDataService = $this->createMock(TransactionDataService::class);

        $captureRejection = new PayPalApiException(
            'UNPROCESSABLE_ENTITY',
            'The payer must approve the changed order.',
            Response::HTTP_UNPROCESSABLE_ENTITY,
            PayerActionRequiredException::ISSUE_PAYER_ACTION_REQUIRED,
        );
        $this->payerActionRequired = PayerActionRequiredException::payerActionRequired(self::PAYPAL_ORDER_ID, previous: $captureRejection);

        $this->handler = $this->createHandler(PayPalPaymentHandler::class);
    }

    public function testPayOfATestOrderCreatesThePayPalOrderInTestMode(): void
    {
        $this->orderTransaction->setOrder(TestOrderFactory::createOrder()->assign(['id' => 'order-id', 'salesChannelId' => TestDefaults::SALES_CHANNEL]));
        $testModeScope = new TestModeScope();
        $handler = $this->createHandler(PayPalPaymentHandler::class, $testModeScope);

        $response = (new Order())->assign([
            'id' => self::PAYPAL_ORDER_ID,
            'links' => [['rel' => Link::RELATION_PAYER_ACTION, 'href' => 'https://www.sandbox.paypal.com/checkoutnow']],
        ]);
        $this->orderExecuteService
            ->expects($this->once())
            ->method('createOrder')
            ->willReturnCallback(static function () use ($testModeScope, $response): Order {
                static::assertTrue($testModeScope->isActive(), 'A test order must be paid in the sandbox');

                return $response;
            });
        $this->transactionDataService
            ->expects($this->once())
            ->method('setOrderId')
            ->willReturnCallback(static function () use ($testModeScope): void {
                // stamps swag_paypal_is_sandbox from the resolved environment
                static::assertTrue($testModeScope->isActive());
            });

        $redirect = $handler->pay(new Request(), new PaymentTransactionStruct(self::TRANSACTION_ID, self::RETURN_URL), Context::createDefaultContext(), null);

        static::assertNotNull($redirect);
    }

    public function testFinalizeDoesNotCaptureATestOrderLive(): void
    {
        $this->orderTransaction->setOrder(TestOrderFactory::createOrder()->assign(['id' => 'order-id', 'orderNumber' => '10000', 'salesChannelId' => TestDefaults::SALES_CHANNEL]));
        $this->orderTransaction->setCustomFields([
            SwagPayPal::ORDER_TRANSACTION_CUSTOM_FIELDS_PAYPAL_ORDER_ID => self::PAYPAL_ORDER_ID,
            SwagPayPal::ORDER_TRANSACTION_CUSTOM_FIELDS_PAYPAL_IS_SANDBOX => false,
        ]);
        $this->paypalOrder->assign(['purchase_units' => [['reference_id' => 'default']]]);
        $this->orderResource->method('get')->willReturn($this->paypalOrder);
        $this->orderExecuteService->expects($this->never())->method('captureOrAuthorizeOrder');

        $this->expectExceptionObject(PaymentException::asyncFinalizeInterrupted(self::TRANSACTION_ID, 'A test order is not charged live'));

        try {
            $this->handler->finalize(new Request(), new PaymentTransactionStruct(self::TRANSACTION_ID), Context::createDefaultContext());
        } finally {
            $this->assertPayPalLogged(LogCode::CHECKOUT_PAYMENT_FAILED, Level::Error, [Log::PAYPAL_ORDER_ID => self::PAYPAL_ORDER_ID]);
        }
    }

    public function testFinalizeKeepsATestOrderThatIsAlreadyChargedLive(): void
    {
        $this->orderTransaction->setOrder(TestOrderFactory::createOrder()->assign(['salesChannelId' => TestDefaults::SALES_CHANNEL]));
        $this->orderTransaction->setCustomFields([
            SwagPayPal::ORDER_TRANSACTION_CUSTOM_FIELDS_PAYPAL_ORDER_ID => self::PAYPAL_ORDER_ID,
            SwagPayPal::ORDER_TRANSACTION_CUSTOM_FIELDS_PAYPAL_IS_SANDBOX => false,
        ]);
        $this->paypalOrder->assign(['purchase_units' => [['payments' => ['captures' => [['id' => 'captureId']]]]]]);
        $this->orderResource->method('get')->willReturn($this->paypalOrder);
        $this->orderExecuteService->expects($this->once())->method('captureOrAuthorizeOrder')->willReturn($this->paypalOrder);

        $this->handler->finalize(new Request(), new PaymentTransactionStruct(self::TRANSACTION_ID), Context::createDefaultContext());
    }

    /**
     * @param class-string<AbstractPaymentMethodHandler> $handlerClass
     */
    #[DataProvider('savedTokenPaymentSourceProvider')]
    public function testPayWithSavedTokenSavesItToTheSubscriptions(string $handlerClass, PaymentSource $paymentSource): void
    {
        $context = Context::createDefaultContext();
        $transaction = new PaymentTransactionStruct(self::TRANSACTION_ID, self::RETURN_URL);

        // without a prepared order, the order is created with the `vault_id` and needs no approval
        $response = new Order();
        $response->setId(self::PAYPAL_ORDER_ID);
        $response->setPaymentSource($paymentSource);

        $vaultToken = new VaultTokenEntity();
        $vaultToken->setId('vaultTokenId');

        $this->vaultTokenService
            ->expects($this->once())
            ->method('getTokenForPayment')
            ->with($transaction, $this->orderTransaction, static::anything(), $context, false)
            ->willReturn($vaultToken);
        $this->orderExecuteService->expects($this->once())->method('createOrder')->willReturn($response);
        $this->transactionDataService
            ->expects($this->once())
            ->method('setVaultTokenId')
            ->with($this->orderTransaction, 'vaultTokenId', $context);
        $this->orderExecuteService->expects($this->once())->method('captureOrAuthorizeOrder')->willReturn($response);
        $this->vaultTokenService->expects($this->once())->method('saveToken');
        $this->vaultTokenService
            ->expects($this->once())
            ->method('saveUsedTokenToSubscriptions')
            ->with($transaction, $this->orderTransaction, $context);

        static::assertNull($this->createHandler($handlerClass)->pay(new Request(), $transaction, $context, null));
    }

    public static function savedTokenPaymentSourceProvider(): \Generator
    {
        // e.g. headless checkouts, or the storefront without Smart Payment Buttons
        $paymentSource = new PaymentSource();
        $paymentSource->setPaypal(new Paypal());
        yield 'PayPal' => [PayPalPaymentHandler::class, $paymentSource];

        $paymentSource = new PaymentSource();
        $paymentSource->setVenmo(new Venmo());
        yield 'Venmo' => [VenmoHandler::class, $paymentSource];
    }

    public function testPayPreservesPayerActionRequiredWhenConfirmationIsRejected(): void
    {
        $this->expectCaptureRequiringPayerAction();

        $confirmationException = new PayPalApiException(
            'UNPROCESSABLE_ENTITY',
            'The order cannot be confirmed.',
            Response::HTTP_UNPROCESSABLE_ENTITY,
            'ORDER_ALREADY_COMPLETED',
        );
        $this->orderResource->expects($this->once())->method('confirm')->willThrowException($confirmationException);

        try {
            $this->handler->pay(
                new Request([], [AbstractPaymentMethodHandler::PAYPAL_PAYMENT_ORDER_ID_INPUT_NAME => self::PAYPAL_ORDER_ID]),
                new PaymentTransactionStruct(self::TRANSACTION_ID, self::RETURN_URL),
                Context::createDefaultContext(),
                null,
            );
        } catch (PayerActionRequiredException $exception) {
            static::assertSame($this->payerActionRequired, $exception);
            static::assertSame('SWAG_PAYPAL__API_PAYER_ACTION_REQUIRED', $exception->getErrorCode());

            $record = $this->assertPayPalLogged(
                LogCode::CHECKOUT_PAYER_ACTION_RECOVERY_FAILED,
                Level::Error,
                [Log::ORDER_TRANSACTION_ID => self::TRANSACTION_ID, Log::PAYPAL_ORDER_ID => self::PAYPAL_ORDER_ID],
                'Could not send the buyer back to PayPal to approve the payment of order {orderNumber} again, the payment fails',
            );
            static::assertSame($confirmationException::class, $record->context[Log::EXCEPTION]['class']);

            return;
        }

        static::fail('Expected the original payer action exception.');
    }

    public function testPayPreservesPayerActionRequiredWhenConfirmationCannotReachPayPal(): void
    {
        $this->expectCaptureRequiringPayerAction();

        $confirmationException = new class('Connection timed out') extends \RuntimeException implements ClientExceptionInterface {};
        $this->orderResource->expects($this->once())->method('confirm')->willThrowException($confirmationException);

        try {
            $this->handler->pay(
                new Request([], [AbstractPaymentMethodHandler::PAYPAL_PAYMENT_ORDER_ID_INPUT_NAME => self::PAYPAL_ORDER_ID]),
                new PaymentTransactionStruct(self::TRANSACTION_ID, self::RETURN_URL),
                Context::createDefaultContext(),
                null,
            );
            static::fail('Expected the original payer action exception.');
        } catch (PayerActionRequiredException $exception) {
            static::assertSame($this->payerActionRequired, $exception);
        }

        $record = $this->assertPayPalLogged(
            LogCode::CHECKOUT_PAYER_ACTION_RECOVERY_FAILED,
            Level::Error,
            [Log::ORDER_TRANSACTION_ID => self::TRANSACTION_ID, Log::PAYPAL_ORDER_ID => self::PAYPAL_ORDER_ID],
            'Could not send the buyer back to PayPal to approve the payment of order {orderNumber} again, the payment fails',
        );
        static::assertSame($confirmationException::class, $record->context[Log::EXCEPTION]['class']);
    }

    public function testPayLogsBuyerCausedConfirmationFailureAsNotice(): void
    {
        $this->expectCaptureRequiringPayerAction();

        $confirmationException = new PayPalApiException(
            'UNPROCESSABLE_ENTITY',
            'The instrument was declined.',
            Response::HTTP_UNPROCESSABLE_ENTITY,
            ApiException::CODE_INSTRUMENT_DECLINED,
        );
        $this->orderResource->expects($this->once())->method('confirm')->willThrowException($confirmationException);

        try {
            $this->handler->pay(
                new Request([], [AbstractPaymentMethodHandler::PAYPAL_PAYMENT_ORDER_ID_INPUT_NAME => self::PAYPAL_ORDER_ID]),
                new PaymentTransactionStruct(self::TRANSACTION_ID, self::RETURN_URL),
                Context::createDefaultContext(),
                null,
            );
            static::fail('Expected the original payer action exception.');
        } catch (PayerActionRequiredException $exception) {
            static::assertSame($this->payerActionRequired, $exception);
        }

        $this->assertPayPalLogged(LogCode::CHECKOUT_PAYER_ACTION_RECOVERY_FAILED, Level::Notice);
    }

    public function testPayDoesNotHideUnexpectedConfirmationErrors(): void
    {
        $this->expectCaptureRequiringPayerAction();

        $confirmationException = new \LogicException('Unexpected confirmation response');
        $this->orderResource->expects($this->once())->method('confirm')->willThrowException($confirmationException);
        try {
            $this->handler->pay(
                new Request([], [AbstractPaymentMethodHandler::PAYPAL_PAYMENT_ORDER_ID_INPUT_NAME => self::PAYPAL_ORDER_ID]),
                new PaymentTransactionStruct(self::TRANSACTION_ID, self::RETURN_URL),
                Context::createDefaultContext(),
                null,
            );
            static::fail('Expected the unexpected confirmation exception.');
        } catch (\LogicException $exception) {
            static::assertSame($confirmationException, $exception);
        }

        $this->assertPayPalNotLogged(LogCode::CHECKOUT_PAYER_ACTION_RECOVERY_FAILED);
    }

    public function testPayerActionRecoveryLeavesTheVaultingToThePreparedOrder(): void
    {
        $confirmationRequest = null;
        $orderBuilder = static::createStub(AbstractOrderBuilder::class);
        $orderBuilder->method('getOrder')->willReturnCallback(
            static function (
                PaymentTransactionStruct $transaction,
                OrderTransactionEntity $orderTransaction,
                OrderEntity $order,
                Context $context,
                Request $request,
            ) use (&$confirmationRequest): Order {
                $confirmationRequest = $request;

                // what a subscription order still builds, even without the payer's request
                $vault = new Vault();
                $vault->setStoreInVault(Vault::STORE_IN_VAULT_ON_SUCCESS);
                $attributes = new Attributes();
                $attributes->setVault($vault);
                $paypal = new Paypal();
                $paypal->setAttributes($attributes);
                $paypal->setExperienceContext(new ExperienceContext());
                $paymentSource = new PaymentSource();
                $paymentSource->setPaypal($paypal);

                $paypalOrder = new Order();
                $paypalOrder->setPaymentSource($paymentSource);

                return $paypalOrder;
            }
        );

        $confirmed = new Order();
        $link = new Link();
        $link->setRel(Link::RELATION_PAYER_ACTION);
        $link->setHref(self::CONFIRMED_APPROVAL_URL);
        $confirmed->setLinks(new LinkCollection([$link]));

        $confirmedSource = null;
        $orderResource = static::createStub(OrderResource::class);
        $orderResource->method('confirm')->willReturnCallback(
            static function (string $orderId, PaymentSource $paymentSource) use (&$confirmedSource, $confirmed): Order {
                $confirmedSource = $paymentSource;

                return $confirmed;
            }
        );

        $handler = new class(...$this->createHandlerDependencies($orderResource, $orderBuilder)) extends PayPalPaymentHandler {
            public function recoverFromPayerActionOf(
                PayerActionRequiredException $exception,
                Request $request,
                string $preparedOrderId,
                PaymentTransactionStruct $transaction,
                OrderTransactionEntity $orderTransaction,
                OrderEntity $order,
                Context $context,
            ): RedirectResponse {
                return $this->recoverFromPayerAction($exception, $request, $preparedOrderId, $transaction, $orderTransaction, $order, $context);
            }
        };

        $payerRequest = new Request([], [
            'product' => 'spb',
            CreateOrderRoute::PAYPAL_BUYER_USER_AGENT => self::MOBILE_USER_AGENT,
            VaultTokenService::REQUEST_CREATE_VAULT => true,
        ]);

        $handler->recoverFromPayerActionOf(
            PayerActionRequiredException::payerActionRequired(self::PAYPAL_ORDER_ID),
            $payerRequest,
            self::PAYPAL_ORDER_ID,
            new PaymentTransactionStruct('orderTransactionId', self::RETURN_URL),
            (new OrderTransactionEntity())->assign(['id' => 'orderTransactionId']),
            $this->createOrderWithSalesChannel(),
            Context::createDefaultContext(),
        );

        static::assertInstanceOf(PaymentSource::class, $confirmedSource);
        $confirmedPaypal = $confirmedSource->getPaypal();
        static::assertNotNull($confirmedPaypal);
        // the prepared order already requested the vaulting the payer ticked; requested again on the
        // confirmation, PayPal captures the order but never vaults the payment method
        static::assertNull($confirmedPaypal->getAttributes());
        static::assertSame(ExperienceContext::USER_ACTION_CONTINUE, $confirmedPaypal->getExperienceContext()->getUserAction());

        static::assertInstanceOf(Request::class, $confirmationRequest);
        // everything that would make the return silent or non-interactive stays behind
        static::assertTrue($confirmationRequest->attributes->getBoolean(AbstractOrderBuilder::PRELIMINARY_ATTRIBUTE));
        static::assertFalse($confirmationRequest->request->getBoolean(VaultTokenService::REQUEST_CREATE_VAULT));
        static::assertSame('', $confirmationRequest->request->getString('product'));
        static::assertSame('', $confirmationRequest->request->getString(CreateOrderRoute::PAYPAL_BUYER_USER_AGENT));
    }

    public function testPayerActionRecoveryDoesNotInventVaultingThePayerDidNotAskFor(): void
    {
        $confirmationRequest = null;
        $orderBuilder = static::createStub(AbstractOrderBuilder::class);
        $orderBuilder->method('getOrder')->willReturnCallback(
            static function (
                PaymentTransactionStruct $transaction,
                OrderTransactionEntity $orderTransaction,
                OrderEntity $order,
                Context $context,
                Request $request,
            ) use (&$confirmationRequest): Order {
                $confirmationRequest = $request;

                $paypalOrder = new Order();
                $paypalOrder->setPaymentSource(new PaymentSource());

                return $paypalOrder;
            }
        );

        $confirmed = new Order();
        $link = new Link();
        $link->setRel(Link::RELATION_PAYER_ACTION);
        $link->setHref(self::CONFIRMED_APPROVAL_URL);
        $confirmed->setLinks(new LinkCollection([$link]));

        $orderResource = static::createStub(OrderResource::class);
        $orderResource->method('confirm')->willReturn($confirmed);

        $handler = new class(...$this->createHandlerDependencies($orderResource, $orderBuilder)) extends PayPalPaymentHandler {
            public function recoverFromPayerActionOf(
                PayerActionRequiredException $exception,
                Request $request,
                string $preparedOrderId,
                PaymentTransactionStruct $transaction,
                OrderTransactionEntity $orderTransaction,
                OrderEntity $order,
                Context $context,
            ): RedirectResponse {
                return $this->recoverFromPayerAction($exception, $request, $preparedOrderId, $transaction, $orderTransaction, $order, $context);
            }
        };

        $handler->recoverFromPayerActionOf(
            PayerActionRequiredException::payerActionRequired(self::PAYPAL_ORDER_ID),
            new Request([], ['product' => 'spb']),
            self::PAYPAL_ORDER_ID,
            new PaymentTransactionStruct('orderTransactionId', self::RETURN_URL),
            (new OrderTransactionEntity())->assign(['id' => 'orderTransactionId']),
            $this->createOrderWithSalesChannel(),
            Context::createDefaultContext(),
        );

        static::assertInstanceOf(Request::class, $confirmationRequest);
        static::assertFalse($confirmationRequest->request->getBoolean(VaultTokenService::REQUEST_CREATE_VAULT));
    }

    /**
     * A PayPal order the shop created itself was never approved, so there is no approval to renew.
     */
    public function testPayerActionRecoveryRequiresAPreparedOrder(): void
    {
        $orderResource = $this->createMock(OrderResource::class);
        $orderResource->expects($this->never())->method('confirm');

        $handler = new class(...$this->createHandlerDependencies($orderResource)) extends PayPalPaymentHandler {
            public function recoverFromPayerActionOf(
                PayerActionRequiredException $exception,
                Request $request,
                string $preparedOrderId,
                PaymentTransactionStruct $transaction,
                OrderTransactionEntity $orderTransaction,
                OrderEntity $order,
                Context $context,
            ): RedirectResponse {
                return $this->recoverFromPayerAction($exception, $request, $preparedOrderId, $transaction, $orderTransaction, $order, $context);
            }
        };

        $this->expectException(PayerActionRequiredException::class);

        $handler->recoverFromPayerActionOf(
            PayerActionRequiredException::payerActionRequired(self::PAYPAL_ORDER_ID),
            new Request(),
            '',
            new PaymentTransactionStruct('orderTransactionId', self::RETURN_URL),
            new OrderTransactionEntity(),
            new OrderEntity(),
            Context::createDefaultContext(),
        );
    }

    /**
     * Order::$links has no default and PayPal may omit it, which must not raise an uninitialized property error.
     */
    public function testResolveRedirectToleratesOrdersWithoutLinks(): void
    {
        $handler = new class(...$this->createHandlerDependencies()) extends PayPalPaymentHandler {
            public function resolveRedirectOf(?Order $order): ?string
            {
                return $this->resolveRedirect($order);
            }
        };

        static::assertNull($handler->resolveRedirectOf(null));
        static::assertNull($handler->resolveRedirectOf(new Order()));

        $approved = (new Order())->assign(['links' => [['rel' => Link::RELATION_APPROVE, 'href' => 'https://paypal.test/approve']]]);
        static::assertSame('https://paypal.test/approve', $handler->resolveRedirectOf($approved));

        $actionRequired = (new Order())->assign(['links' => [['rel' => Link::RELATION_PAYER_ACTION, 'href' => 'https://paypal.test/payer-action']]]);
        static::assertSame('https://paypal.test/payer-action', $handler->resolveRedirectOf($actionRequired));
    }

    /**
     * @template T of AbstractPaymentMethodHandler
     *
     * @param class-string<T> $handlerClass
     *
     * @return T
     */
    private function createHandler(string $handlerClass, ?TestModeScope $testModeScope = null): AbstractPaymentMethodHandler
    {
        $orderBuilder = static::createStub(AbstractOrderBuilder::class);
        $orderBuilder->method('getOrder')->willReturn($this->paypalOrder);

        return new $handlerClass(
            static::createStub(SettingsValidationServiceInterface::class),
            static::createStub(StateMachineRegistry::class),
            $this->orderExecuteService,
            static::createStub(OrderPatchService::class),
            $this->transactionDataService,
            $this->orderResource,
            $this->vaultTokenService,
            new StaticEntityRepository([new OrderTransactionCollection([$this->orderTransaction])]),
            $this->createPayPalLogger(),
            $testModeScope ?? new TestModeScope(),
            $orderBuilder,
        );
    }

    private function expectCaptureRequiringPayerAction(): void
    {
        $this->orderResource->expects($this->once())->method('get')->willReturn($this->paypalOrder);
        $this->orderExecuteService->expects($this->once())
            ->method('captureOrAuthorizeOrder')
            ->willThrowException($this->payerActionRequired);
    }

    private function createOrderWithSalesChannel(): OrderEntity
    {
        $order = new OrderEntity();
        $order->setSalesChannelId(TestDefaults::SALES_CHANNEL);

        return $order;
    }

    /**
     * @return array<int, mixed>
     */
    private function createHandlerDependencies(
        ?OrderResource $orderResource = null,
        ?AbstractOrderBuilder $orderBuilder = null,
    ): array {
        return [
            static::createStub(SettingsValidationServiceInterface::class),
            static::createStub(StateMachineRegistry::class),
            static::createStub(OrderExecuteService::class),
            static::createStub(OrderPatchService::class),
            static::createStub(TransactionDataService::class),
            $orderResource ?? static::createStub(OrderResource::class),
            static::createStub(VaultTokenService::class),
            new StaticEntityRepository([], new OrderTransactionDefinition()),
            new NullLogger(),
            new TestModeScope(),
            $orderBuilder ?? static::createStub(AbstractOrderBuilder::class),
        ];
    }
}
