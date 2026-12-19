<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Unit\Checkout\Payment\ScheduledTask;

use Monolog\Level;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\MessageQueue\ScheduledTask\ScheduledTaskCollection;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;
use Shopware\PayPalSDK\Struct\ConstantsV2;
use Shopware\PayPalSDK\Struct\V2\Order;
use Swag\PayPal\Checkout\Payment\ScheduledTask\PendingCartOrderTaskHandler;
use Swag\PayPal\Checkout\Payment\Service\CartOrderCompletionService;
use Swag\PayPal\Checkout\Payment\Service\OrderTransactionService;
use Swag\PayPal\Checkout\Payment\Service\PendingCartOrderService;
use Swag\PayPal\RestApi\Exception\PayPalApiException;
use Swag\PayPal\RestApi\V2\Resource\OrderResource;
use Swag\PayPal\Test\Unit\Checkout\Payment\_fixtures\PendingCartOrderFixture;
use Swag\PayPal\Test\Unit\Util\Log\PayPalLogTrait;
use Swag\PayPal\Util\Log\Log;
use Swag\PayPal\Util\Log\LogCode;
use Symfony\Component\Clock\MockClock;

/**
 * @internal
 *
 * @phpstan-import-type PendingCartOrder from PendingCartOrderService
 */
#[Package('checkout')]
#[CoversClass(PendingCartOrderTaskHandler::class)]
class PendingCartOrderTaskHandlerTest extends TestCase
{
    use PayPalLogTrait;

    private PendingCartOrderService&MockObject $pendingCartOrderService;

    private OrderTransactionService&MockObject $orderTransactionService;

    private OrderResource&MockObject $orderResource;

    private CartOrderCompletionService&MockObject $completionService;

    private MockClock $clock;

    private bool $isEnabled = true;

    private PendingCartOrderTaskHandler $handler;

    protected function setUp(): void
    {
        $this->pendingCartOrderService = $this->createMock(PendingCartOrderService::class);
        $this->pendingCartOrderService
            ->method('isEnabled')
            ->willReturnCallback(fn (string $salesChannelId): bool => $this->isEnabled && $salesChannelId === PendingCartOrderFixture::SALES_CHANNEL_ID);
        $this->orderTransactionService = $this->createMock(OrderTransactionService::class);
        $this->orderResource = $this->createMock(OrderResource::class);
        $this->completionService = $this->createMock(CartOrderCompletionService::class);
        $this->clock = new MockClock(PendingCartOrderFixture::CREATED_AT);

        /** @var StaticEntityRepository<ScheduledTaskCollection> $scheduledTaskRepository */
        $scheduledTaskRepository = new StaticEntityRepository([]);

        $this->handler = new PendingCartOrderTaskHandler(
            $scheduledTaskRepository,
            $this->createPayPalLogger(),
            $this->pendingCartOrderService,
            $this->orderTransactionService,
            $this->orderResource,
            $this->completionService,
            $this->clock,
        );
    }

    public function testForgetsPayPalOrderTheBrowserFinished(): void
    {
        $this->pendingCartOrderService->method('getDue')->willReturn([PendingCartOrderFixture::get()]);
        $this->orderTransactionService
            ->expects($this->once())
            ->method('isReserved')
            ->with(PendingCartOrderFixture::PAYPAL_ORDER_ID)
            ->willReturn(true);

        $this->orderResource->expects($this->never())->method('get');
        $this->expectForgotten();

        $this->handler->run();
    }

    #[DataProvider('unknownPayPalOrderProvider')]
    public function testForgetsPayPalOrderPayPalNoLongerKnows(PayPalApiException $exception): void
    {
        $this->pendingCartOrderService->method('getDue')->willReturn([PendingCartOrderFixture::get()]);
        $this->orderResource->method('get')->willThrowException($exception);

        $this->expectForgotten();

        $this->handler->run();

        $this->assertPayPalNotLogged(LogCode::CART_ORDER_CHECK_FAILED);
    }

    public static function unknownPayPalOrderProvider(): \Generator
    {
        yield 'not found' => [new PayPalApiException('RESOURCE_NOT_FOUND', 'not found', 404)];
        yield 'invalid resource id' => [new PayPalApiException('UNPROCESSABLE_ENTITY', 'invalid', 422, PayPalApiException::ISSUE_INVALID_RESOURCE_ID)];
    }

    #[DataProvider('closedStatusProvider')]
    public function testForgetsClosedPayPalOrder(string $status): void
    {
        $this->pendingCartOrderService->method('getDue')->willReturn([PendingCartOrderFixture::get(approvedAt: PendingCartOrderFixture::CREATED_AT)]);
        $this->orderResource->method('get')->willReturn($this->createPayPalOrder($status));

        $this->expectForgotten();

        $this->handler->run();

        $this->assertPayPalLogged(LogCode::CART_ORDER_MISSING, Level::Warning, [Log::PAYPAL_ORDER_ID => PendingCartOrderFixture::PAYPAL_ORDER_ID]);
    }

    public static function closedStatusProvider(): \Generator
    {
        yield 'completed' => [ConstantsV2::ORDER_COMPLETED];
        yield 'voided' => [ConstantsV2::ORDER_VOIDED];
    }

    public function testWarnsOfPaidPayPalOrderItNeverSawApproved(): void
    {
        $this->pendingCartOrderService->method('getDue')->willReturn([PendingCartOrderFixture::get()]);
        $this->orderResource->method('get')->willReturn($this->createPayPalOrder(ConstantsV2::ORDER_COMPLETED));

        $this->expectForgotten();

        $this->handler->run();

        $this->assertPayPalLogged(LogCode::CART_ORDER_MISSING, Level::Warning);
    }

    public function testDoesNotWarnIfTheBrowserFinishedDuringTheCheck(): void
    {
        $this->pendingCartOrderService->method('getDue')->willReturn([PendingCartOrderFixture::get(approvedAt: PendingCartOrderFixture::CREATED_AT)]);
        $this->orderResource->method('get')->willReturn($this->createPayPalOrder(ConstantsV2::ORDER_COMPLETED));
        $this->pendingCartOrderService->method('take')->willReturn(false);

        $this->handler->run();

        static::assertSame([], $this->getPayPalLogRecords());
    }

    public function testCompletesNothingIfTurnedOff(): void
    {
        $this->isEnabled = false;
        $this->pendingCartOrderService->method('getDue')->willReturn([PendingCartOrderFixture::get(approvedAt: PendingCartOrderFixture::CREATED_AT)]);

        $this->orderResource->expects($this->never())->method('get');
        $this->expectForgotten();

        $this->handler->run();
    }

    public function testReportsInterruptedClaims(): void
    {
        $this->pendingCartOrderService
            ->expects($this->once())
            ->method('handleInterruptedClaims')
            ->with(21600)
            ->willReturn([[
                'paypalOrderId' => PendingCartOrderFixture::PAYPAL_ORDER_ID,
                'salesChannelId' => PendingCartOrderFixture::SALES_CHANNEL_ID,
                'customerId' => PendingCartOrderFixture::CUSTOMER_ID,
            ]]);

        $this->completionService->expects($this->never())->method('complete');

        $this->handler->run();

        $this->assertPayPalLogged(LogCode::CART_ORDER_COMPLETION_INTERRUPTED, Level::Error, [Log::PAYPAL_ORDER_ID => PendingCartOrderFixture::PAYPAL_ORDER_ID]);
    }

    public function testLeavesNewlyApprovedPayPalOrderToTheBrowser(): void
    {
        $this->pendingCartOrderService->method('getDue')->willReturn([PendingCartOrderFixture::get()]);
        $this->orderResource->method('get')->willReturn($this->createPayPalOrder(ConstantsV2::ORDER_APPROVED));

        $this->pendingCartOrderService
            ->expects($this->once())
            ->method('markApproved')
            ->with(PendingCartOrderFixture::PAYPAL_ORDER_ID, 300);
        $this->pendingCartOrderService->expects($this->never())->method('take');
        $this->completionService->expects($this->never())->method('complete');

        $this->handler->run();
    }

    public function testCompletesPayPalOrderApprovedSinceTheGracePeriod(): void
    {
        $pendingOrder = PendingCartOrderFixture::get(approvedAt: PendingCartOrderFixture::CREATED_AT);
        $paypalOrder = $this->createPayPalOrder(ConstantsV2::ORDER_APPROVED);

        $this->pendingCartOrderService->method('getDue')->willReturn([$pendingOrder]);
        $this->orderResource
            ->expects($this->once())
            ->method('get')
            ->with(PendingCartOrderFixture::PAYPAL_ORDER_ID, PendingCartOrderFixture::SALES_CHANNEL_ID)
            ->willReturn($paypalOrder);

        $this->completionService
            ->expects($this->once())
            ->method('complete')
            ->with($pendingOrder, $paypalOrder);

        $this->handler->run();
    }

    /**
     * @param array{paypalOrderId: string, isInProgress: int} $newerOrder
     */
    #[DataProvider('newerPaymentProvider')]
    public function testLeavesTheCartToANewerPayment(array $newerOrder, ?string $newerStatus): void
    {
        $pendingOrder = PendingCartOrderFixture::get(approvedAt: PendingCartOrderFixture::CREATED_AT);
        $this->prepareNewerOrder($pendingOrder, $newerOrder, $newerStatus);

        $this->pendingCartOrderService
            ->expects($this->once())
            ->method('postpone')
            ->with(PendingCartOrderFixture::PAYPAL_ORDER_ID, 300);
        $this->completionService->expects($this->never())->method('complete');

        $this->handler->run();

        static::assertSame([], $this->getPayPalLogRecords());
    }

    public static function newerPaymentProvider(): \Generator
    {
        yield 'known as approved or young' => [['paypalOrderId' => 'NEWERPAYPALORDER', 'isInProgress' => 1], null];
        yield 'approved since its last check' => [['paypalOrderId' => 'NEWERPAYPALORDER', 'isInProgress' => 0], ConstantsV2::ORDER_APPROVED];
        yield 'paid since its last check' => [['paypalOrderId' => 'NEWERPAYPALORDER', 'isInProgress' => 0], ConstantsV2::ORDER_COMPLETED];
    }

    #[DataProvider('abandonedStatusProvider')]
    public function testAbandonedNewerPayPalOrderDoesNotBlockTheApprovedOne(?string $newerStatus): void
    {
        $pendingOrder = PendingCartOrderFixture::get(approvedAt: PendingCartOrderFixture::CREATED_AT);
        $this->prepareNewerOrder($pendingOrder, ['paypalOrderId' => 'NEWERPAYPALORDER', 'isInProgress' => 0], $newerStatus);

        $this->pendingCartOrderService->expects($this->never())->method('postpone');
        $this->completionService->expects($this->once())->method('complete');

        $this->handler->run();
    }

    public static function abandonedStatusProvider(): \Generator
    {
        yield 'never approved' => [ConstantsV2::ORDER_CREATED];
        yield 'voided' => [ConstantsV2::ORDER_VOIDED];
        yield 'unknown to PayPal' => [null];
    }

    #[DataProvider('unapprovedProvider')]
    public function testChecksUnapprovedPayPalOrderAgain(int $age, int $expectedDelay): void
    {
        $this->clock->sleep($age);
        $this->pendingCartOrderService->method('getDue')->willReturn([PendingCartOrderFixture::get()]);
        $this->orderResource->method('get')->willReturn($this->createPayPalOrder(ConstantsV2::ORDER_CREATED));

        $this->pendingCartOrderService
            ->expects($this->once())
            ->method('postpone')
            ->with(PendingCartOrderFixture::PAYPAL_ORDER_ID, $expectedDelay);
        $this->pendingCartOrderService->expects($this->never())->method('take');

        $this->handler->run();
    }

    public static function unapprovedProvider(): \Generator
    {
        yield 'new' => [120, 300];
        yield 'older ones less often' => [3600, 1200];
        yield 'just before the maximum age' => [21599, 7199];
    }

    public function testForgetsUnapprovedPayPalOrderAfterSixHours(): void
    {
        $this->clock->sleep(21600);
        $this->pendingCartOrderService->method('getDue')->willReturn([PendingCartOrderFixture::get()]);
        $this->orderResource->method('get')->willReturn($this->createPayPalOrder(ConstantsV2::ORDER_CREATED));

        $this->expectForgotten();

        $this->handler->run();

        $this->assertPayPalNotLogged(LogCode::CART_ORDER_MISSING);
    }

    public function testFailedCheckIsRetriedAndDoesNotStopTheOthers(): void
    {
        $approvedOrder = PendingCartOrderFixture::get('SECONDPAYPALORDER', PendingCartOrderFixture::CREATED_AT);
        $paypalOrder = $this->createPayPalOrder(ConstantsV2::ORDER_APPROVED);

        $this->pendingCartOrderService->method('getDue')->willReturn([PendingCartOrderFixture::get(), $approvedOrder]);
        $this->orderResource->method('get')->willReturnCallback(
            static fn (string $paypalOrderId): Order => $paypalOrderId === PendingCartOrderFixture::PAYPAL_ORDER_ID
                ? throw new PayPalApiException('INTERNAL_SERVER_ERROR', 'down', 500)
                : $paypalOrder
        );

        $this->pendingCartOrderService->expects($this->never())->method('take');
        $this->pendingCartOrderService
            ->expects($this->once())
            ->method('postpone')
            ->with(PendingCartOrderFixture::PAYPAL_ORDER_ID, 300);
        $this->completionService
            ->expects($this->once())
            ->method('complete')
            ->with($approvedOrder, $paypalOrder);

        $this->handler->run();

        $this->assertPayPalLogged(LogCode::CART_ORDER_CHECK_FAILED, Level::Warning, [Log::PAYPAL_ORDER_ID => PendingCartOrderFixture::PAYPAL_ORDER_ID]);
    }

    public function testFailingCheckEndsAfterSixHours(): void
    {
        $this->clock->sleep(21600);
        $this->pendingCartOrderService->method('getDue')->willReturn([PendingCartOrderFixture::get()]);
        $this->orderResource->method('get')->willThrowException(new PayPalApiException('INTERNAL_SERVER_ERROR', 'down', 500));

        $this->expectForgotten();

        $this->handler->run();
    }

    private function expectForgotten(): void
    {
        $this->pendingCartOrderService
            ->expects($this->once())
            ->method('take')
            ->with(PendingCartOrderFixture::PAYPAL_ORDER_ID)
            ->willReturn(true);
        $this->pendingCartOrderService->expects($this->never())->method('postpone');
        $this->pendingCartOrderService->expects($this->never())->method('markApproved');
        $this->completionService->expects($this->never())->method('complete');
    }

    /**
     * @param PendingCartOrder $pendingOrder
     * @param array{paypalOrderId: string, isInProgress: int} $newerOrder
     */
    private function prepareNewerOrder(array $pendingOrder, array $newerOrder, ?string $newerStatus): void
    {
        $this->pendingCartOrderService->method('getDue')->willReturn([$pendingOrder]);
        $this->pendingCartOrderService->expects($this->once())->method('getNewer')->with($pendingOrder, 300)->willReturn([$newerOrder]);
        $this->orderResource->method('get')->willReturnCallback(fn (string $paypalOrderId): Order => match (true) {
            $paypalOrderId === PendingCartOrderFixture::PAYPAL_ORDER_ID => $this->createPayPalOrder(ConstantsV2::ORDER_APPROVED),
            $newerStatus !== null => $this->createPayPalOrder($newerStatus),
            default => throw new PayPalApiException('RESOURCE_NOT_FOUND', 'not found', 404),
        });
    }

    private function createPayPalOrder(string $status): Order
    {
        return (new Order())->assign(['id' => PendingCartOrderFixture::PAYPAL_ORDER_ID, 'status' => $status]);
    }
}
