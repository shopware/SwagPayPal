<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Unit\Checkout\Payment\Service;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Swag\PayPal\Checkout\CheckoutException;
use Swag\PayPal\Checkout\Payment\Service\OrderTransactionService;
use Symfony\Component\Clock\NativeClock;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(OrderTransactionService::class)]
class OrderTransactionServiceTest extends TestCase
{
    private Connection&MockObject $connection;

    private OrderTransactionService $service;

    protected function setUp(): void
    {
        $this->connection = $this->createMock(Connection::class);
        $this->service = new OrderTransactionService($this->connection, new NativeClock());
    }

    public function testReservesNewPaypalOrderIdWithOneQuery(): void
    {
        $this->connection
            ->expects($this->once())
            ->method('insert');
        $this->connection->expects($this->never())->method('fetchOne');

        $this->service->reserve('paypal-order-id', Uuid::randomHex());
    }

    public function testAllowsSamePaypalOrderIdForSameTransaction(): void
    {
        $this->connection
            ->expects($this->once())
            ->method('insert')
            ->willThrowException(static::createStub(UniqueConstraintViolationException::class));
        $this->connection
            ->expects($this->once())
            ->method('fetchOne')
            ->willReturn(false);

        $this->service->reserve('paypal-order-id', Uuid::randomHex());
    }

    public function testRejectsPaypalOrderIdForDifferentTransaction(): void
    {
        $this->connection
            ->expects($this->once())
            ->method('insert')
            ->willThrowException(static::createStub(UniqueConstraintViolationException::class));
        $this->connection
            ->expects($this->once())
            ->method('fetchOne')
            ->willReturn(1);

        $this->expectExceptionObject(CheckoutException::paypalOrderAlreadyUsed());

        $this->service->reserve('paypal-order-id', Uuid::randomHex());
    }

    #[DataProvider('isReservedProvider')]
    public function testIsReserved(int|false $storedReservation, bool $expected): void
    {
        $this->connection
            ->method('fetchOne')
            ->willReturn($storedReservation);

        static::assertSame($expected, $this->service->isReserved('paypal-order-id'));
    }

    public static function isReservedProvider(): \Generator
    {
        yield 'paypal order id with a stored transaction is reserved' => [1, true];
        yield 'paypal order id without a stored transaction is not reserved' => [false, false];
    }
}
