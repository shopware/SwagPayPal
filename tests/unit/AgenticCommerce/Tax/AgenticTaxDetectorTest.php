<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Unit\AgenticCommerce\Tax;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Cart\Price\Struct\CartPrice;
use Shopware\Core\Checkout\Cart\Tax\AbstractTaxDetector;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\System\Country\CountryEntity;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\Test\Generator;
use Swag\PayPal\AgenticCommerce\Routing\AgentRouteScope;
use Swag\PayPal\AgenticCommerce\Tax\AgenticTaxDetector;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(AgenticTaxDetector::class)]
class AgenticTaxDetectorTest extends TestCase
{
    private SalesChannelContext $context;

    protected function setUp(): void
    {
        $this->context = Generator::generateSalesChannelContext();
    }

    public function testGetDecorated(): void
    {
        $decorated = static::createStub(AbstractTaxDetector::class);

        static::assertSame($decorated, (new AgenticTaxDetector($decorated, new RequestStack()))->getDecorated());
    }

    public function testPassesThroughWithoutMainRequest(): void
    {
        $detector = $this->createDetector(null, useGross: true, netDelivery: false, decoratedState: CartPrice::TAX_STATE_GROSS);

        static::assertTrue($detector->useGross($this->context));
        static::assertSame(CartPrice::TAX_STATE_GROSS, $detector->getTaxState($this->context));
    }

    public function testPassesThroughWithoutAgentScope(): void
    {
        $detector = $this->createDetector(['store-api'], useGross: true, netDelivery: false, decoratedState: CartPrice::TAX_STATE_GROSS);

        static::assertTrue($detector->useGross($this->context));
        static::assertSame(CartPrice::TAX_STATE_GROSS, $detector->getTaxState($this->context));
    }

    public function testPassesThroughWithNonArrayScope(): void
    {
        $detector = $this->createDetector(AgentRouteScope::ID, useGross: true, netDelivery: false, decoratedState: CartPrice::TAX_STATE_GROSS);

        static::assertTrue($detector->useGross($this->context));
        static::assertSame(CartPrice::TAX_STATE_GROSS, $detector->getTaxState($this->context));
    }

    public function testAgentScopeForcesNet(): void
    {
        $detector = $this->createDetector([AgentRouteScope::ID], useGross: true, netDelivery: false, decoratedState: CartPrice::TAX_STATE_GROSS);

        static::assertFalse($detector->useGross($this->context));
        static::assertSame(CartPrice::TAX_STATE_NET, $detector->getTaxState($this->context));
    }

    public function testAgentScopeWithNetDeliveryIsTaxFree(): void
    {
        $detector = $this->createDetector([AgentRouteScope::ID], useGross: true, netDelivery: true, decoratedState: CartPrice::TAX_STATE_GROSS);

        static::assertSame(CartPrice::TAX_STATE_FREE, $detector->getTaxState($this->context));
    }

    public function testIsNetDeliveryDelegates(): void
    {
        static::assertTrue($this->createDetector([AgentRouteScope::ID], useGross: true, netDelivery: true, decoratedState: CartPrice::TAX_STATE_GROSS)->isNetDelivery($this->context));
        static::assertFalse($this->createDetector([AgentRouteScope::ID], useGross: true, netDelivery: false, decoratedState: CartPrice::TAX_STATE_GROSS)->isNetDelivery($this->context));
    }

    public function testIsCompanyTaxFreeDelegates(): void
    {
        $country = new CountryEntity();
        $decorated = $this->createMock(AbstractTaxDetector::class);
        $decorated
            ->expects($this->once())
            ->method('isCompanyTaxFree')
            ->with($this->context, $country)
            ->willReturn(true);

        $detector = new AgenticTaxDetector($decorated, $this->createRequestStack([AgentRouteScope::ID]));

        static::assertTrue($detector->isCompanyTaxFree($this->context, $country));
    }

    /**
     * @param string|list<string>|null $routeScope
     */
    private function createDetector(string|array|null $routeScope, bool $useGross, bool $netDelivery, string $decoratedState): AgenticTaxDetector
    {
        $decorated = static::createStub(AbstractTaxDetector::class);
        $decorated->method('useGross')->willReturn($useGross);
        $decorated->method('isNetDelivery')->willReturn($netDelivery);
        $decorated->method('getTaxState')->willReturn($decoratedState);

        return new AgenticTaxDetector($decorated, $this->createRequestStack($routeScope));
    }

    /**
     * @param string|list<string>|null $routeScope
     */
    private function createRequestStack(string|array|null $routeScope): RequestStack
    {
        $requestStack = new RequestStack();
        if ($routeScope !== null) {
            $requestStack->push(new Request(attributes: ['_routeScope' => $routeScope]));
        }

        return $requestStack;
    }
}
