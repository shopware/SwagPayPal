<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Unit\Checkout\TestMode;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionEntity;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Framework\Log\Package;
use Swag\PayPal\Checkout\TestMode\TestModeScope;
use Swag\PayPal\SwagPayPal;
use Swag\PayPal\Test\Unit\_fixtures\TestOrderFactory;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(TestModeScope::class)]
class TestModeScopeTest extends TestCase
{
    private TestModeScope $scope;

    protected function setUp(): void
    {
        $this->scope = new TestModeScope();
    }

    public function testIsTestOrder(): void
    {
        static::assertTrue(TestModeScope::isTestOrder(TestOrderFactory::createOrder()));
        static::assertFalse(TestModeScope::isTestOrder(TestOrderFactory::createOrder(false)));
        // as on core versions before test orders
        static::assertFalse(TestModeScope::isTestOrder(new OrderEntity()));
    }

    public function testIsInactiveOutsideAScope(): void
    {
        static::assertFalse($this->scope->isActive());
    }

    public function testRunReturnsTheResultAndRestores(): void
    {
        $result = $this->scope->run(true, fn () => $this->scope->isActive());

        static::assertTrue($result);
        static::assertFalse($this->scope->isActive());
    }

    public function testInnermostScopeDecides(): void
    {
        $states = $this->scope->run(true, fn () => [
            $this->scope->isActive(),
            $this->scope->run(false, fn () => $this->scope->isActive()),
            $this->scope->isActive(),
        ]);

        static::assertSame([true, false, true], $states);
    }

    public function testScopeEndsWhenTheCallbackThrows(): void
    {
        try {
            $this->scope->run(true, static fn () => throw new \RuntimeException('failed'));
        } catch (\RuntimeException) {
        }

        static::assertFalse($this->scope->isActive());
    }

    public function testReset(): void
    {
        $this->scope->run(true, function (): void {
            $this->scope->reset();
            static::assertFalse($this->scope->isActive());
        });

        static::assertFalse($this->scope->isActive());
    }

    public function testRunForOrder(): void
    {
        static::assertTrue($this->scope->runForOrder(TestOrderFactory::createOrder(), fn () => $this->scope->isActive()));
        static::assertFalse($this->scope->runForOrder(TestOrderFactory::createOrder(false), fn () => $this->scope->isActive()));
    }

    public function testRunForTransaction(): void
    {
        $transaction = new OrderTransactionEntity();
        static::assertFalse($this->scope->runForTransaction($transaction, $this->scope->isActive(...)));

        $transaction->setOrder(TestOrderFactory::createOrder());
        static::assertTrue($this->scope->runForTransaction($transaction, $this->scope->isActive(...)));

        $transaction->setCustomFields([SwagPayPal::ORDER_TRANSACTION_CUSTOM_FIELDS_PAYPAL_IS_SANDBOX => true]);
        static::assertTrue($this->scope->runForTransaction($transaction, $this->scope->isActive(...)));

        // charged live by an older plugin version
        $transaction->setCustomFields([SwagPayPal::ORDER_TRANSACTION_CUSTOM_FIELDS_PAYPAL_IS_SANDBOX => false]);
        static::assertFalse($this->scope->runForTransaction($transaction, $this->scope->isActive(...)));

        $transaction->setOrder(TestOrderFactory::createOrder(false));
        $transaction->setCustomFields([SwagPayPal::ORDER_TRANSACTION_CUSTOM_FIELDS_PAYPAL_IS_SANDBOX => true]);
        static::assertFalse($this->scope->runForTransaction($transaction, $this->scope->isActive(...)));
    }
}
