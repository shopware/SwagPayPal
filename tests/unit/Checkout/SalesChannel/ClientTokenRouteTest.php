<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Unit\Checkout\SalesChannel;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Customer\CustomerEntity;
use Shopware\Core\Checkout\Order\OrderCollection;
use Shopware\Core\Checkout\Order\OrderException;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\Test\Generator;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;
use Shopware\PayPalSDK\Struct\V1\Token;
use Swag\PayPal\Checkout\SalesChannel\ClientTokenRoute;
use Swag\PayPal\Checkout\TestMode\CustomerOrderLoader;
use Swag\PayPal\Checkout\TestMode\TestModeScope;
use Swag\PayPal\Checkout\TokenResponse;
use Swag\PayPal\RestApi\V1\Resource\TokenResource;
use Swag\PayPal\Test\Unit\_fixtures\TestOrderFactory;
use Symfony\Component\HttpFoundation\Request;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(ClientTokenRoute::class)]
#[CoversClass(CustomerOrderLoader::class)]
class ClientTokenRouteTest extends TestCase
{
    private TestModeScope $testModeScope;

    private ?bool $testModeOfToken = null;

    protected function setUp(): void
    {
        $this->testModeScope = new TestModeScope();
    }

    public function testTokenOfATestSession(): void
    {
        /** @var StaticEntityRepository<OrderCollection> $orderRepository */
        $orderRepository = new StaticEntityRepository([]);

        $this->createRoute($orderRepository)->getClientToken(new Request(), $this->createContext(testSession: true));

        static::assertTrue($this->testModeOfToken);
    }

    public function testTokenForATestOrderOfTheCustomerFollowsTheOrder(): void
    {
        $orderId = Uuid::randomHex();
        $order = TestOrderFactory::createOrder();
        $order->setId($orderId);

        /** @var StaticEntityRepository<OrderCollection> $orderRepository */
        $orderRepository = new StaticEntityRepository([static function (Criteria $criteria) use ($order): OrderCollection {
            // only an order of the logged-in customer decides
            static::assertEquals([new EqualsFilter('orderCustomer.customerId', 'customer-id')], $criteria->getFilters());

            return new OrderCollection([$order]);
        }]);

        $response = $this->createRoute($orderRepository)->getClientToken(new Request(request: ['orderId' => $orderId]), $this->createContext(testSession: false));

        static::assertInstanceOf(TokenResponse::class, $response);
        static::assertTrue($this->testModeOfToken);
    }

    /**
     * A live token for a test order would be the wrong answer to a wrong ID
     *
     * @param list<OrderCollection> $searches
     */
    #[DataProvider('provideWrongOrders')]
    public function testNoTokenForAWrongOrder(string $orderId, array $searches, bool $loggedIn): void
    {
        /** @var StaticEntityRepository<OrderCollection> $orderRepository */
        $orderRepository = new StaticEntityRepository($searches);
        $tokenResource = $this->createMock(TokenResource::class);
        $tokenResource->expects($this->never())->method('getClientToken');
        $route = new ClientTokenRoute($tokenResource, $this->testModeScope, new CustomerOrderLoader($orderRepository));

        $context = $this->createContext(testSession: false);
        if (!$loggedIn) {
            $context->assign(['customer' => null]);
        }

        $this->expectExceptionObject(OrderException::orderNotFound($orderId));

        $route->getClientToken(new Request(request: ['orderId' => $orderId]), $context);
    }

    /**
     * @return iterable<string, array{string, list<OrderCollection>, bool}>
     */
    public static function provideWrongOrders(): iterable
    {
        // the criteria filters by the customer, so another customer's order is not found either
        yield 'unknown or of another customer' => [Uuid::randomHex(), [new OrderCollection()], true];
        yield 'malformed, not searched' => ['abc', [], true];
        yield 'without a customer, not searched' => [Uuid::randomHex(), [], false];
    }

    /**
     * @param StaticEntityRepository<OrderCollection> $orderRepository
     */
    private function createRoute(StaticEntityRepository $orderRepository): ClientTokenRoute
    {
        $tokenResource = $this->createMock(TokenResource::class);
        $tokenResource
            ->expects($this->once())
            ->method('getClientToken')
            ->willReturnCallback(function (): Token {
                $this->testModeOfToken = $this->testModeScope->isActive();

                return (new Token())->assign(['accessToken' => 'client-token', 'expiresIn' => 3600]);
            });

        return new ClientTokenRoute($tokenResource, $this->testModeScope, new CustomerOrderLoader($orderRepository));
    }

    private function createContext(bool $testSession): SalesChannelContext
    {
        $customer = new CustomerEntity();
        $customer->setId('customer-id');

        $context = Generator::generateSalesChannelContext(customer: $customer);
        if ($testSession) {
            $context->addState(TestModeScope::CONTEXT_STATE);
        }

        return $context;
    }
}
