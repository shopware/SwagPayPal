<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Checkout\SalesChannel;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Customer\CustomerEntity;
use Shopware\Core\Checkout\Order\OrderCollection;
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
use Swag\PayPal\Test\Checkout\TestMode\TestOrderFactory;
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

        $response = $this->createRoute($orderRepository)->getClientToken(new Request(['orderId' => $orderId]), $this->createContext(testSession: false));

        static::assertInstanceOf(TokenResponse::class, $response);
        static::assertTrue($this->testModeOfToken);
    }

    public function testTokenForAnOrderOfSomeoneElseFollowsTheSession(): void
    {
        // the criteria filters by the customer, so another customer's order is not found
        /** @var StaticEntityRepository<OrderCollection> $orderRepository */
        $orderRepository = new StaticEntityRepository([new OrderCollection()]);
        $route = $this->createRoute($orderRepository);

        $route->getClientToken(new Request(['orderId' => Uuid::randomHex()]), $this->createContext(testSession: false));

        static::assertFalse($this->testModeOfToken);
    }

    public function testInvalidOrderIdIsIgnored(): void
    {
        // no search: a malformed ID would fail in the database
        /** @var StaticEntityRepository<OrderCollection> $orderRepository */
        $orderRepository = new StaticEntityRepository([]);

        $this->createRoute($orderRepository)->getClientToken(new Request(['orderId' => 'abc']), $this->createContext(testSession: true));

        static::assertTrue($this->testModeOfToken);
    }

    public function testOrderIdOfAVisitorWithoutCustomerIsIgnored(): void
    {
        // no search: only an order of the logged-in customer decides
        /** @var StaticEntityRepository<OrderCollection> $orderRepository */
        $orderRepository = new StaticEntityRepository([]);
        $context = $this->createContext(testSession: true);
        $context->assign(['customer' => null]);

        $this->createRoute($orderRepository)->getClientToken(new Request(['orderId' => Uuid::randomHex()]), $context);

        static::assertTrue($this->testModeOfToken);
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
