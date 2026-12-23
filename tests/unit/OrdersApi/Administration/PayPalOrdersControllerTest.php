<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Unit\OrdersApi\Administration;

use Monolog\Level;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionDefinition;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionEntity;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Checkout\Payment\PaymentException;
use Shopware\Core\Framework\Api\Context\AdminApiSource;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;
use Shopware\Core\Test\TestDefaults;
use Shopware\PayPalSDK\Struct\ConstantsV2;
use Shopware\PayPalSDK\Struct\V2\Order;
use Shopware\PayPalSDK\Struct\V2\Order\PurchaseUnit\Payments\Authorization;
use Shopware\PayPalSDK\Struct\V2\Order\PurchaseUnit\Payments\Capture;
use Shopware\PayPalSDK\Struct\V2\Order\PurchaseUnit\Payments\Refund;
use Swag\PayPal\Checkout\TestMode\TestModeScope;
use Swag\PayPal\OrdersApi\Administration\Exception\OrderNotFoundException;
use Swag\PayPal\OrdersApi\Administration\Exception\RequestParameterInvalidException;
use Swag\PayPal\OrdersApi\Administration\PayPalOrdersController;
use Swag\PayPal\OrdersApi\Administration\Service\CaptureRefundCreator;
use Swag\PayPal\RestApi\V2\Resource\AuthorizationResource;
use Swag\PayPal\RestApi\V2\Resource\CaptureResource;
use Swag\PayPal\RestApi\V2\Resource\OrderResource;
use Swag\PayPal\RestApi\V2\Resource\RefundResource;
use Swag\PayPal\SwagPayPal;
use Swag\PayPal\Test\Unit\_fixtures\RestApi\V2\CaptureAuthorization;
use Swag\PayPal\Test\Unit\_fixtures\RestApi\V2\GetAuthorization;
use Swag\PayPal\Test\Unit\_fixtures\RestApi\V2\GetCapture;
use Swag\PayPal\Test\Unit\_fixtures\RestApi\V2\GetOrderCapture;
use Swag\PayPal\Test\Unit\_fixtures\RestApi\V2\GetRefund;
use Swag\PayPal\Test\Unit\_fixtures\RestApi\V2\RefundCapture;
use Swag\PayPal\Test\Unit\_fixtures\TestOrderFactory;
use Swag\PayPal\Test\Unit\Util\Log\PayPalLogTrait;
use Swag\PayPal\Util\Log\Log;
use Swag\PayPal\Util\Log\LogCode;
use Swag\PayPal\Util\PaymentStatusUtilV2;
use Swag\PayPal\Util\PriceFormatter;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(PayPalOrdersController::class)]
class PayPalOrdersControllerTest extends TestCase
{
    use PayPalLogTrait;

    private const AMOUNT = 12.34;
    private const INVOICE_NUMBER = 'testInvoiceNumber';
    private const TOO_LONG_INVOICE_NUMBER = 'Lorem ipsum dolor sit amet, consetetur sadipscing elitr, sed diam nonumy eirmod tempor invidunt ut labore et dolore magna aliquy';
    private const NOTE_TO_PAYER = 'testNoteToPayer';
    private const TOO_LONG_NOTE_TO_PAYER = 'Lorem ipsum dolor sit amet, consetetur sadipscing elitr, sed diam nonumy eirmod tempor invidunt ut labore et dolore magna aliquyam erat, sed diam voluptua. At vero eos et accusam et justo duo dolores et ea rebum. Stet clita kasd gubergren, no sea takimata test';

    public function testOrderDetailsReturnTheFetchedPayPalOrder(): void
    {
        $response = $this->createController()->orderDetails(
            'orderTransactionId',
            GetOrderCapture::ID,
            Context::createDefaultContext()
        );

        $content = $response->getContent();
        static::assertNotFalse($content);
        $orderDetailArray = \json_decode($content, true);
        static::assertSame(GetOrderCapture::ID, $orderDetailArray['id']);
    }

    public function testOrdersDetailThrowsExceptionWithoutTransaction(): void
    {
        $this->expectException(PaymentException::class);
        $this->expectExceptionMessageMatches('/\A' . \preg_quote('The transaction with id orderTransactionId is invalid or could not be found.', '/') . '\z/');
        $this->createController(orderTransactions: new OrderTransactionCollection())->orderDetails(
            'orderTransactionId',
            'paypalOrderId',
            Context::createDefaultContext()
        );
    }

    public function testOrdersDetailThrowsExceptionWithoutOrder(): void
    {
        $this->expectException(OrderNotFoundException::class);
        $this->expectExceptionMessageMatches('/\A' . \preg_quote('Order "orderTransactionId" could not be found.', '/') . '\z/');
        $this->createController(orderTransactions: $this->createOrderTransactions(false))->orderDetails(
            'orderTransactionId',
            GetOrderCapture::ID,
            Context::createDefaultContext()
        );
    }

    public function testAuthorizationDetailsReturnTheFetchedAuthorization(): void
    {
        $response = $this->createController()->authorizationDetails(
            'orderTransactionId',
            'authorizationId',
            Context::createDefaultContext()
        );

        $content = $response->getContent();
        static::assertNotFalse($content);
        $authorizationDetailArray = \json_decode($content, true);
        static::assertSame(GetAuthorization::ID, $authorizationDetailArray['id']);
    }

    public function testCaptureDetailsReturnTheFetchedCapture(): void
    {
        $response = $this->createController()->captureDetails(
            'orderTransactionId',
            'captureId',
            Context::createDefaultContext()
        );

        $content = $response->getContent();
        static::assertNotFalse($content);
        $captureDetailArray = \json_decode($content, true);
        static::assertSame(GetCapture::ID, $captureDetailArray['id']);
    }

    public function testRefundDetailsReturnTheFetchedRefund(): void
    {
        $response = $this->createController()->refundDetails(
            'orderTransactionId',
            'refundId',
            Context::createDefaultContext()
        );

        $content = $response->getContent();
        static::assertNotFalse($content);
        $refundDetailArray = \json_decode($content, true);
        static::assertSame(GetRefund::ID, $refundDetailArray['id']);
    }

    public function testRefundCaptureSendsAmountInvoiceIdAndNoteToPayer(): void
    {
        $sentRefund = $this->executeRefund($this->createCaptureRefundRequest());

        static::assertSame((string) self::AMOUNT, $sentRefund->getAmount()?->getValue());
        static::assertSame(self::INVOICE_NUMBER, $sentRefund->getInvoiceId());
        static::assertSame(self::NOTE_TO_PAYER, $sentRefund->getNoteToPayer());
    }

    public function testRefundCaptureLogsRefund(): void
    {
        $controller = $this->createController();
        $controller->refundCapture(
            'orderTransactionId',
            'captureId',
            GetOrderCapture::ID,
            new Context(new AdminApiSource('user-id')),
            $this->createCaptureRefundRequest(),
        );

        $record = $this->assertPayPalLogged(
            LogCode::ADMIN_REFUND_CREATED,
            Level::Info,
            [
                Log::ORDER_TRANSACTION_ID => 'orderTransactionId',
                Log::PAYPAL_ORDER_ID => GetOrderCapture::ID,
                Log::CAPTURE_ID => 'captureId',
            ],
            'Refunded {amount} {currency} of capture {captureId} in the Administration',
        );
        static::assertArrayHasKey(Log::REFUND_ID, $record->context);
        static::assertArrayHasKey(Log::AMOUNT, $record->context);
        static::assertArrayHasKey(Log::CURRENCY, $record->context);
    }

    public function testRefundCaptureWithNoAmount(): void
    {
        $sentRefund = $this->executeRefund($this->createCaptureRefundRequest(0));

        static::assertNull($sentRefund->getAmount());
    }

    public function testRefundCaptureWithNoInvoiceId(): void
    {
        $sentRefund = $this->executeRefund($this->createCaptureRefundRequest(self::AMOUNT, ''));

        static::assertNull($sentRefund->getInvoiceId());
    }

    public function testRefundCaptureWithTooLongInvoiceId(): void
    {
        $request = $this->createCaptureRefundRequest(self::AMOUNT, self::TOO_LONG_INVOICE_NUMBER);
        $this->expectException(RequestParameterInvalidException::class);
        $this->expectExceptionMessageMatches('/\A' . \preg_quote('Parameter "invoiceNumber" is invalid.
Shopware\PayPalSDK\Struct\V2\Order\PurchaseUnit\Payments\Refund::$invoiceId must not be longer than 127 characters', '/') . '\z/');
        $this->executeRefund($request);
    }

    public function testRefundCaptureWithNoNoteToPayer(): void
    {
        $sentRefund = $this->executeRefund($this->createCaptureRefundRequest(self::AMOUNT, self::INVOICE_NUMBER, ''));

        static::assertNull($sentRefund->getNoteToPayer());
    }

    public function testRefundCaptureWithTooLongNoteToPayer(): void
    {
        $request = $this->createCaptureRefundRequest(self::AMOUNT, '', self::TOO_LONG_NOTE_TO_PAYER);
        $this->expectException(RequestParameterInvalidException::class);
        $this->expectExceptionMessageMatches('/\A' . \preg_quote('Parameter "noteToPayer" is invalid.
Shopware\PayPalSDK\Struct\V2\Order\PurchaseUnit\Payments\Refund::$invoiceId must not be longer than 255 characters', '/') . '\z/');
        $this->executeRefund($request);
    }

    public function testCaptureAuthorizationReturnsTheCaptureAndLogsIt(): void
    {
        $request = $this->createCaptureRefundRequest();
        $request->request->set(PayPalOrdersController::REQUEST_PARAMETER_IS_FINAL, 'false');

        $authorizationResource = $this->createMock(AuthorizationResource::class);
        $authorizationResource->expects($this->once())
            ->method('capture')
            ->with('authorizationId', static::callback(static fn (Capture $capture): bool => !$capture->isFinalCapture()))
            ->willReturn((new Capture())->assign(CaptureAuthorization::get()));

        $response = $this->createController(authorizationResource: $authorizationResource)->captureAuthorization(
            'orderTransactionId',
            'authorizationId',
            Context::createDefaultContext(),
            $request
        );

        $content = $response->getContent();
        static::assertNotFalse($content);
        $captureDetailArray = \json_decode($content, true);
        static::assertSame(CaptureAuthorization::ID, $captureDetailArray['id']);

        $this->assertPayPalLogged(LogCode::ADMIN_AUTHORIZATION_CAPTURED, Level::Info, [
            Log::AUTHORIZATION_ID => 'authorizationId',
            Log::CAPTURE_ID => CaptureAuthorization::ID,
        ]);
    }

    #[DataProvider('captureStatusProvider')]
    public function testCaptureAuthorizationAppliesOnlyACompletedCapture(string $status, bool $isApplied): void
    {
        $capture = (new Capture())->assign(CaptureAuthorization::get());
        $capture->setStatus($status);

        $authorizationResource = static::createStub(AuthorizationResource::class);
        $authorizationResource->method('capture')->willReturn($capture);

        $paymentStatusUtil = $this->createMock(PaymentStatusUtilV2::class);
        $paymentStatusUtil->expects($isApplied ? $this->once() : $this->never())->method('applyCaptureState');

        $response = $this->createController($paymentStatusUtil, authorizationResource: $authorizationResource)->captureAuthorization(
            'orderTransactionId',
            'authorizationId',
            Context::createDefaultContext(),
            $this->createCaptureRefundRequest()
        );

        static::assertSame($status, \json_decode((string) $response->getContent(), true)['status']);
        $this->assertPayPalLogged(
            $isApplied ? LogCode::ADMIN_AUTHORIZATION_CAPTURED : LogCode::ADMIN_AUTHORIZATION_CAPTURE_NOT_COMPLETED,
            $isApplied ? Level::Info : Level::Notice,
            [Log::CAPTURE_STATUS => $status],
        );
        $this->assertPayPalNotLogged($isApplied ? LogCode::ADMIN_AUTHORIZATION_CAPTURE_NOT_COMPLETED : LogCode::ADMIN_AUTHORIZATION_CAPTURED);
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function captureStatusProvider(): iterable
    {
        yield 'completed' => [ConstantsV2::ORDER_CAPTURE_COMPLETED, true];
        yield 'pending' => [ConstantsV2::ORDER_CAPTURE_PENDING, false];
        yield 'declined' => [ConstantsV2::ORDER_CAPTURE_DECLINED, false];
        yield 'failed' => [ConstantsV2::ORDER_CAPTURE_FAILED, false];
    }

    #[DataProvider('refundStatusProvider')]
    public function testRefundCaptureAppliesOnlyACompletedRefund(string $status, bool $isApplied): void
    {
        $refund = (new Refund())->assign(RefundCapture::get());
        $refund->setStatus($status);

        $captureResource = static::createStub(CaptureResource::class);
        $captureResource->method('refund')->willReturn($refund);

        $orderResource = $this->createMock(OrderResource::class);
        $orderResource->expects($isApplied ? $this->once() : $this->never())->method('get')->willReturn(new Order());

        $paymentStatusUtil = $this->createMock(PaymentStatusUtilV2::class);
        $paymentStatusUtil->expects($isApplied ? $this->once() : $this->never())->method('applyRefundState');

        $response = $this->createController($paymentStatusUtil, captureResource: $captureResource, orderResource: $orderResource)->refundCapture(
            'orderTransactionId',
            'captureId',
            GetOrderCapture::ID,
            Context::createDefaultContext(),
            $this->createCaptureRefundRequest()
        );

        static::assertSame($status, \json_decode((string) $response->getContent(), true)['status']);
        $this->assertPayPalLogged(
            $isApplied ? LogCode::ADMIN_REFUND_CREATED : LogCode::ADMIN_REFUND_NOT_COMPLETED,
            $isApplied ? Level::Info : Level::Notice,
            [Log::REFUND_STATUS => $status],
        );
        $this->assertPayPalNotLogged($isApplied ? LogCode::ADMIN_REFUND_NOT_COMPLETED : LogCode::ADMIN_REFUND_CREATED);
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function refundStatusProvider(): iterable
    {
        yield 'completed' => [ConstantsV2::ORDER_REFUND_COMPLETED, true];
        yield 'pending' => [ConstantsV2::ORDER_REFUND_PENDING, false];
        yield 'failed' => [ConstantsV2::ORDER_REFUND_FAILED, false];
        yield 'cancelled' => [ConstantsV2::ORDER_REFUND_CANCELLED, false];
    }

    public function testVoidAuthorizationRespondsWithNoContentAndLogsIt(): void
    {
        $authorizationResource = $this->createMock(AuthorizationResource::class);
        $authorizationResource->expects($this->once())->method('void')->with('authorizationId', TestDefaults::SALES_CHANNEL);

        $response = $this->createController(authorizationResource: $authorizationResource)->voidAuthorization(
            'orderTransactionId',
            'authorizationId',
            Context::createDefaultContext(),
            new Request()
        );

        static::assertSame(Response::HTTP_NO_CONTENT, $response->getStatusCode());
        $this->assertPayPalLogged(LogCode::ADMIN_AUTHORIZATION_VOIDED, Level::Info, [Log::AUTHORIZATION_ID => 'authorizationId']);
    }

    public function testRefundCaptureLogsRefundEvenIfThePaymentStatusUpdateFails(): void
    {
        $paymentStatusUtil = static::createStub(PaymentStatusUtilV2::class);
        $paymentStatusUtil->method('applyRefundState')->willThrowException(new \RuntimeException('state update failed'));

        $this->expectExceptionObject(new \RuntimeException('state update failed'));

        try {
            $this->createController($paymentStatusUtil)->refundCapture(
                'orderTransactionId',
                'captureId',
                GetOrderCapture::ID,
                Context::createDefaultContext(),
                $this->createCaptureRefundRequest(),
            );
        } finally {
            // PayPal refunded the money, so the log must not claim the refund failed
            static::assertCount(1, $this->getPayPalLogRecords(LogCode::ADMIN_REFUND_CREATED));
        }
    }

    /**
     * @param list<string> $expectedCalls
     */
    #[DataProvider('provideActions')]
    public function testActionUsesTheEnvironmentOfThePayment(string $action, array $expectedCalls, bool $isTest, bool $recordedSandbox, bool $expectSandbox): void
    {
        $order = TestOrderFactory::createOrder($isTest);
        $order->setId('orderId');
        $order->setSalesChannelId(TestDefaults::SALES_CHANNEL);
        $transaction = new OrderTransactionEntity();
        $transaction->setId('orderTransactionId');
        $transaction->setOrder($order);
        $transaction->setCustomFields([SwagPayPal::ORDER_TRANSACTION_CUSTOM_FIELDS_PAYPAL_IS_SANDBOX => $recordedSandbox]);

        $testModeScope = new TestModeScope();
        $calls = [];
        $payPalCall = static function (string $call, ?object $response = null) use ($testModeScope, &$calls, $expectSandbox): \Closure {
            return static function () use ($testModeScope, &$calls, $call, $response, $expectSandbox): ?object {
                static::assertSame($expectSandbox, $testModeScope->isActive(), $call);
                $calls[] = $call;

                return $response;
            };
        };

        $orderResource = static::createStub(OrderResource::class);
        $orderResource->method('get')->willReturnCallback($payPalCall('OrderResource::get', new Order()));
        $authorizationResource = static::createStub(AuthorizationResource::class);
        $authorizationResource->method('get')->willReturnCallback($payPalCall('AuthorizationResource::get', new Authorization()));
        $authorizationResource->method('capture')->willReturnCallback($payPalCall('AuthorizationResource::capture', (new Capture())->assign(CaptureAuthorization::get())));
        $authorizationResource->method('void')->willReturnCallback($payPalCall('AuthorizationResource::void'));
        $captureResource = static::createStub(CaptureResource::class);
        $captureResource->method('get')->willReturnCallback($payPalCall('CaptureResource::get', new Capture()));
        $captureResource->method('refund')->willReturnCallback($payPalCall('CaptureResource::refund', (new Refund())->assign(RefundCapture::get())));
        $refundResource = static::createStub(RefundResource::class);
        $refundResource->method('get')->willReturnCallback($payPalCall('RefundResource::get', new Refund()));

        $controller = new PayPalOrdersController(
            $orderResource,
            $authorizationResource,
            $captureResource,
            $refundResource,
            new StaticEntityRepository([new OrderTransactionCollection([$transaction])]),
            static::createStub(PaymentStatusUtilV2::class),
            new CaptureRefundCreator(new PriceFormatter()),
            $this->createPayPalLogger(),
            $testModeScope,
        );

        $context = Context::createDefaultContext();
        $response = match ($action) {
            'orderDetails' => $controller->orderDetails('orderTransactionId', 'paypalOrderId', $context),
            'authorizationDetails' => $controller->authorizationDetails('orderTransactionId', 'authorizationId', $context),
            'captureDetails' => $controller->captureDetails('orderTransactionId', 'captureId', $context),
            'refundDetails' => $controller->refundDetails('orderTransactionId', 'refundId', $context),
            'refundCapture' => $controller->refundCapture('orderTransactionId', 'captureId', 'paypalOrderId', $context, $this->createCaptureRefundRequest()),
            'captureAuthorization' => $controller->captureAuthorization('orderTransactionId', 'authorizationId', $context, $this->createCaptureRefundRequest()),
            'voidAuthorization' => $controller->voidAuthorization('orderTransactionId', 'authorizationId', $context, new Request()),
            default => static::fail('Unknown action ' . $action),
        };

        static::assertTrue($response->isSuccessful());
        static::assertSame($expectedCalls, $calls);
        static::assertFalse($testModeScope->isActive());

        if ($expectSandbox) {
            foreach ($this->getPayPalLogRecords() as $record) {
                static::assertTrue($record->context[Log::TEST_MODE] ?? null, $record->message);
            }
        }
    }

    /**
     * @return iterable<string, array{string, list<string>, bool, bool, bool}>
     */
    public static function provideActions(): iterable
    {
        foreach (self::actions() as $name => $action) {
            yield $name . ' of a test order' => [...$action, true, true, true];
            // charged live by an older plugin version
            yield $name . ' of a test order paid live' => [...$action, true, false, false];
            yield $name . ' of a live order' => [...$action, false, false, false];
        }
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    private static function actions(): iterable
    {
        yield 'order details' => ['orderDetails', ['OrderResource::get']];
        yield 'authorization details' => ['authorizationDetails', ['AuthorizationResource::get']];
        yield 'capture details' => ['captureDetails', ['CaptureResource::get']];
        yield 'refund details' => ['refundDetails', ['RefundResource::get']];
        yield 'refund' => ['refundCapture', ['CaptureResource::refund', 'OrderResource::get']];
        yield 'capture' => ['captureAuthorization', ['AuthorizationResource::capture']];
        yield 'void' => ['voidAuthorization', ['AuthorizationResource::void']];
    }

    private function createController(
        ?PaymentStatusUtilV2 $paymentStatusUtil = null,
        ?OrderTransactionCollection $orderTransactions = null,
        ?AuthorizationResource $authorizationResource = null,
        ?CaptureResource $captureResource = null,
        ?OrderResource $orderResource = null,
    ): PayPalOrdersController {
        if ($orderResource === null) {
            $orderResource = static::createStub(OrderResource::class);
            $orderResource->method('get')->willReturn((new Order())->assign(GetOrderCapture::get()));
        }

        if ($authorizationResource === null) {
            $authorizationResource = static::createStub(AuthorizationResource::class);
            $authorizationResource->method('get')->willReturn((new Authorization())->assign(GetAuthorization::get()));
            $authorizationResource->method('capture')->willReturn((new Capture())->assign(CaptureAuthorization::get()));
        }

        if ($captureResource === null) {
            $captureResource = static::createStub(CaptureResource::class);
            $captureResource->method('get')->willReturn((new Capture())->assign(GetCapture::get()));
            $captureResource->method('refund')->willReturn((new Refund())->assign(RefundCapture::get()));
        }

        $refundResource = static::createStub(RefundResource::class);
        $refundResource->method('get')->willReturn((new Refund())->assign(GetRefund::get()));

        return new PayPalOrdersController(
            $orderResource,
            $authorizationResource,
            $captureResource,
            $refundResource,
            new StaticEntityRepository([$orderTransactions ?? $this->createOrderTransactions()], new OrderTransactionDefinition()),
            $paymentStatusUtil ?? static::createStub(PaymentStatusUtilV2::class),
            new CaptureRefundCreator(new PriceFormatter()),
            $this->createPayPalLogger(),
            new TestModeScope(),
        );
    }

    private function createOrderTransactions(bool $withOrder = true): OrderTransactionCollection
    {
        $orderTransaction = new OrderTransactionEntity();
        $orderTransaction->setId('orderTransactionId');

        if ($withOrder) {
            $order = new OrderEntity();
            $order->setId('testOrderId');
            $order->setSalesChannelId(TestDefaults::SALES_CHANNEL);
            $orderTransaction->setOrder($order);
            $orderTransaction->setOrderId($order->getId());
        }

        return new OrderTransactionCollection([$orderTransaction]);
    }

    private function createCaptureRefundRequest(
        float $amount = self::AMOUNT,
        string $invoiceNumber = self::INVOICE_NUMBER,
        string $noteToPayer = self::NOTE_TO_PAYER,
    ): Request {
        return new Request([], [
            PayPalOrdersController::REQUEST_PARAMETER_AMOUNT => $amount,
            PayPalOrdersController::REQUEST_PARAMETER_CURRENCY => 'EUR',
            PayPalOrdersController::REQUEST_PARAMETER_INVOICE_NUMBER => $invoiceNumber,
            PayPalOrdersController::REQUEST_PARAMETER_NOTE_TO_PAYER => $noteToPayer,
        ]);
    }

    private function executeRefund(Request $request): Refund
    {
        $sentRefund = null;
        $captureResource = static::createStub(CaptureResource::class);
        $captureResource->method('refund')->willReturnCallback(static function (string $captureId, Refund $refund) use (&$sentRefund): Refund {
            $sentRefund = $refund;

            return (new Refund())->assign(RefundCapture::get());
        });

        $this->createController(captureResource: $captureResource)->refundCapture(
            'orderTransactionId',
            'captureId',
            GetOrderCapture::ID,
            Context::createDefaultContext(),
            $request
        );

        static::assertInstanceOf(Refund::class, $sentRefund);

        return $sentRefund;
    }
}
