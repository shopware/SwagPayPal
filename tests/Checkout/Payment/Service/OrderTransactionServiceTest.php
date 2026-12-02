<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Checkout\Payment\Service;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Swag\PayPal\Checkout\CheckoutException;
use Swag\PayPal\Checkout\Payment\Service\OrderTransactionService;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(OrderTransactionService::class)]
class OrderTransactionServiceTest extends TestCase
{
    public function testNewOrderIdIsReserved(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects(static::once())->method('insert');

        (new OrderTransactionService($connection))->reserve('paypal-order-id', Uuid::randomHex());
    }

    public function testSameTransactionCanReserveIdempotently(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects(static::once())->method('insert')->willThrowException($this->createMock(UniqueConstraintViolationException::class));
        $connection->expects(static::once())->method('fetchOne')->willReturn(false);

        (new OrderTransactionService($connection))->reserve('paypal-order-id', Uuid::randomHex());
    }

    public function testDifferentTransactionCannotReserveExistingOrderId(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects(static::once())->method('insert')->willThrowException($this->createMock(UniqueConstraintViolationException::class));
        $connection->expects(static::once())->method('fetchOne')->willReturn(1);

        $this->expectExceptionObject(CheckoutException::paypalOrderAlreadyUsed());
        (new OrderTransactionService($connection))->reserve('paypal-order-id', Uuid::randomHex());
    }

    #[DataProvider('isReservedProvider')]
    public function testIsReserved(int|false $storedReservation, bool $expected): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects(static::once())->method('fetchOne')->willReturn($storedReservation);

        static::assertSame($expected, (new OrderTransactionService($connection))->isReserved('paypal-order-id'));
    }

    public static function isReservedProvider(): \Generator
    {
        yield 'paypal order id with a stored transaction is reserved' => [1, true];
        yield 'paypal order id without a stored transaction is not reserved' => [false, false];
    }
}
