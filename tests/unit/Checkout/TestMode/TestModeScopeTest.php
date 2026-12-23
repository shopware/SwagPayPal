<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Unit\Checkout\TestMode;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionEntity;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\PlatformRequest;
use Shopware\Core\Test\Generator;
use Swag\PayPal\Checkout\TestMode\TestModeScope;
use Swag\PayPal\SwagPayPal;
use Swag\PayPal\Test\Unit\_fixtures\TestOrderFactory;
use Symfony\Component\HttpFoundation\Request;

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

    public function testIsTestContext(): void
    {
        $context = Generator::generateSalesChannelContext();
        static::assertFalse($this->scope->isTestContext($context));

        $context->addState(TestModeScope::CONTEXT_STATE);
        static::assertTrue($this->scope->isTestContext($context));
    }

    public function testIsTestOrder(): void
    {
        static::assertTrue(TestModeScope::isTestOrder(TestOrderFactory::createOrder()));
        static::assertFalse(TestModeScope::isTestOrder(TestOrderFactory::createOrder(false)));
        // as on core versions before test orders
        static::assertFalse(TestModeScope::isTestOrder(new OrderEntity()));
    }

    public function testSupportsTestOrders(): void
    {
        static::assertSame((new OrderEntity())->has('isTest'), $this->scope->supportsTestOrders());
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

    public function testIsDecidedInsideAScope(): void
    {
        static::assertFalse($this->scope->isDecided());
        // "not a test" is a decision too
        static::assertTrue($this->scope->run(false, $this->scope->isDecided(...)));
        static::assertTrue($this->scope->run(true, $this->scope->isDecided(...)));
        static::assertFalse($this->scope->isDecided());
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

    public function testRunForContext(): void
    {
        $context = Generator::generateSalesChannelContext();
        static::assertFalse($this->scope->runForContext($context, fn () => $this->scope->isActive()));

        $context->addState(TestModeScope::CONTEXT_STATE);
        static::assertTrue($this->scope->runForContext($context, fn () => $this->scope->isActive()));
    }

    public function testRunForContextKeepsAnOuterScope(): void
    {
        $context = Generator::generateSalesChannelContext();
        $context->addState(TestModeScope::CONTEXT_STATE);

        static::assertFalse($this->scope->runForOrder(
            TestOrderFactory::createOrder(false),
            fn () => $this->scope->runForContext($context, fn () => $this->scope->isActive()),
        ));
        static::assertTrue($this->scope->runForOrder(
            TestOrderFactory::createOrder(),
            fn () => $this->scope->runForContext(Generator::generateSalesChannelContext(), fn () => $this->scope->isActive()),
        ));
    }

    public function testRunForOrderIgnoresTheSession(): void
    {
        $context = Generator::generateSalesChannelContext();
        $context->addState(TestModeScope::CONTEXT_STATE);

        $active = $this->scope->runForContext($context, fn () => $this->scope->runForOrder(
            TestOrderFactory::createOrder(false),
            fn () => $this->scope->isActive(),
        ));

        static::assertFalse($active);
    }

    public function testRunForOrderOrContext(): void
    {
        $testSession = Generator::generateSalesChannelContext();
        $testSession->addState(TestModeScope::CONTEXT_STATE);

        // an existing order decides, else the session
        static::assertFalse($this->scope->runForOrderOrContext(TestOrderFactory::createOrder(false), $testSession, $this->scope->isActive(...)));
        static::assertTrue($this->scope->runForOrderOrContext(null, $testSession, $this->scope->isActive(...)));
        static::assertTrue($this->scope->runForOrderOrContext(TestOrderFactory::createOrder(), Generator::generateSalesChannelContext(), $this->scope->isActive(...)));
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

    public function testRunForPageInATestSession(): void
    {
        $context = Generator::generateSalesChannelContext();
        static::assertFalse($this->scope->runForPage($context, new Request(), fn () => $this->scope->isActive()));

        $context->addState(TestModeScope::CONTEXT_STATE);

        static::assertTrue($this->scope->runForPage($context, new Request(), fn () => $this->scope->isActive()));
        static::assertTrue($this->scope->runForPage($context, null, fn () => $this->scope->isActive()));
    }

    #[DataProvider('cacheableAttributeProvider')]
    public function testRunForCacheablePageUsesTheConfiguredEnvironment(mixed $httpCache, bool $cacheable): void
    {
        $context = Generator::generateSalesChannelContext();
        $context->addState(TestModeScope::CONTEXT_STATE);
        $request = new Request(attributes: [PlatformRequest::ATTRIBUTE_HTTP_CACHE => $httpCache]);

        static::assertSame(!$cacheable, $this->scope->runForPage($context, $request, fn () => $this->scope->isActive()));
    }

    public static function cacheableAttributeProvider(): \Generator
    {
        yield 'enabled' => [true, true];
        yield 'settings' => [['maxAge' => 60], true];
        yield 'default settings' => [[], true];
        yield 'from XML' => ['true', true];
        yield 'disabled' => [false, false];
        yield 'disabled from XML' => ['false', false];
    }

    public function testCacheablePageDecidesNothing(): void
    {
        $context = Generator::generateSalesChannelContext();
        // elsewhere, a normal visitor is a decision too: not a test
        static::assertTrue($this->scope->runForPage($context, new Request(), $this->scope->isDecided(...)));

        $context->addState(TestModeScope::CONTEXT_STATE);
        $cacheable = new Request(attributes: [PlatformRequest::ATTRIBUTE_HTTP_CACHE => true]);
        static::assertFalse($this->scope->runForPage($context, $cacheable, $this->scope->isDecided(...)));
    }

    public function testRunForAppScriptPageUsesTheConfiguredEnvironment(): void
    {
        $context = Generator::generateSalesChannelContext();
        $context->addState(TestModeScope::CONTEXT_STATE);
        $request = new Request(attributes: ['_route' => 'frontend.script_endpoint']);

        static::assertFalse($this->scope->runForPage($context, $request, fn () => $this->scope->isActive()));
    }
}
