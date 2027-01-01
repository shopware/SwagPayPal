<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Unit\Checkout\Method;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionDefinition;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionEntity;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Checkout\Payment\Cart\PaymentHandler\PaymentHandlerType;
use Shopware\Core\Checkout\Payment\Cart\PaymentTransactionStruct;
use Shopware\Core\Checkout\Payment\PaymentException;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\StateMachine\StateMachineRegistry;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;
use Shopware\PayPalSDK\Struct\V2\Order;
use Swag\PayPal\Checkout\Card\ApplePayValidator;
use Swag\PayPal\Checkout\CheckoutException;
use Swag\PayPal\Checkout\Payment\Method\AbstractPaymentMethodHandler;
use Swag\PayPal\Checkout\Payment\Method\ApplePayHandler;
use Swag\PayPal\Checkout\Payment\Service\OrderExecuteService;
use Swag\PayPal\Checkout\Payment\Service\OrderPatchService;
use Swag\PayPal\Checkout\Payment\Service\TransactionDataService;
use Swag\PayPal\Checkout\Payment\Service\VaultTokenService;
use Swag\PayPal\Checkout\TestMode\TestModeScope;
use Swag\PayPal\OrdersApi\Builder\AbstractOrderBuilder;
use Swag\PayPal\RestApi\V2\Resource\OrderResource;
use Swag\PayPal\Setting\Service\SettingsValidationServiceInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(ApplePayHandler::class)]
class ApplePayHandlerTest extends TestCase
{
    private const PAYPAL_ORDER_ID = 'paypalOrderId';

    private Stub&OrderResource $orderResource;

    private Stub&ApplePayValidator $cardValidator;

    private MockObject&OrderExecuteService $orderExecuteService;

    /**
     * @var StaticEntityRepository<OrderTransactionCollection>
     */
    private StaticEntityRepository $orderTransactionRepo;

    private ApplePayHandler $applePayHandler;

    protected function setUp(): void
    {
        $this->orderResource = static::createStub(OrderResource::class);
        $this->orderResource->method('get')->willReturn((new Order())->assign(['id' => self::PAYPAL_ORDER_ID]));
        $this->cardValidator = static::createStub(ApplePayValidator::class);
        $this->orderExecuteService = $this->createMock(OrderExecuteService::class);

        /** @var StaticEntityRepository<OrderTransactionCollection> $orderTransactionRepo */
        $orderTransactionRepo = new StaticEntityRepository([], new OrderTransactionDefinition());
        $this->orderTransactionRepo = $orderTransactionRepo;

        $this->applePayHandler = new ApplePayHandler(
            static::createStub(SettingsValidationServiceInterface::class),
            static::createStub(StateMachineRegistry::class),
            $this->orderExecuteService,
            static::createStub(OrderPatchService::class),
            static::createStub(TransactionDataService::class),
            $this->orderResource,
            static::createStub(VaultTokenService::class),
            $this->orderTransactionRepo,
            new NullLogger(),
            new TestModeScope(),
            static::createStub(AbstractOrderBuilder::class),
            $this->cardValidator,
        );
    }

    public function testPayWithFailedCardValidationThrowsAndDoesNotExecuteTheOrder(): void
    {
        $this->cardValidator->method('validate')->willReturn(false);
        $this->orderExecuteService->expects($this->never())->method('captureOrAuthorizeOrder');
        $transaction = $this->prepareOrderTransaction();

        static::expectException(PaymentException::class);
        static::expectExceptionMessageMatches('/\A' . \preg_quote('Credit card validation failed, 3D secure was not validated.', '/') . '\z/');

        $this->applePayHandler->pay($this->createPreparedRequest(), $transaction, Context::createDefaultContext(), null);
    }

    public function testPayWithValidCardValidationExecutesTheOrder(): void
    {
        $this->cardValidator->method('validate')->willReturn(true);
        $transaction = $this->prepareOrderTransaction();
        $this->orderExecuteService->expects($this->once())
            ->method('captureOrAuthorizeOrder')
            ->with($transaction->getOrderTransactionId())
            ->willReturn((new Order())->assign(['id' => self::PAYPAL_ORDER_ID]));

        $response = $this->applePayHandler->pay($this->createPreparedRequest(), $transaction, Context::createDefaultContext(), null);

        static::assertNull($response);
    }

    public function testPayWithoutPreparedOrderIsRejected(): void
    {
        $this->orderExecuteService->expects($this->never())->method('captureOrAuthorizeOrder');
        $this->orderExecuteService->expects($this->never())->method('createOrder');
        $transaction = $this->prepareOrderTransaction();

        $this->expectExceptionObject(CheckoutException::preparedOrderRequired(ApplePayHandler::class));

        $this->applePayHandler->pay(new Request(), $transaction, Context::createDefaultContext(), null);
    }

    public function testIsNotAvailableForRecurringPayments(): void
    {
        static::assertFalse($this->applePayHandler->supports(PaymentHandlerType::RECURRING, Uuid::randomHex(), Context::createDefaultContext()));
    }

    private function createPreparedRequest(): Request
    {
        return new Request([], [AbstractPaymentMethodHandler::PAYPAL_PAYMENT_ORDER_ID_INPUT_NAME => self::PAYPAL_ORDER_ID]);
    }

    private function prepareOrderTransaction(): PaymentTransactionStruct
    {
        $orderTransaction = new OrderTransactionEntity();
        $orderTransaction->setId(Uuid::randomHex());
        $order = new OrderEntity();
        $order->setId(Uuid::randomHex());
        $order->setSalesChannelId(Uuid::randomHex());
        $orderTransaction->setOrder($order);
        $this->orderTransactionRepo->addSearch([$orderTransaction]);

        return new PaymentTransactionStruct($orderTransaction->getId());
    }
}
