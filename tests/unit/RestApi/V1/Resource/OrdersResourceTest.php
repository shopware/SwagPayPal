<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Unit\RestApi\V1\Resource;

use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Test\TestDefaults;
use Shopware\PayPalSDK\Test\Gateway\TestGateways;
use Shopware\PayPalSDK\Test\Request\TestClient;
use Swag\PayPal\RestApi\RequestService;
use Swag\PayPal\RestApi\V1\Resource\OrdersResource;
use Swag\PayPal\Test\Unit\_fixtures\RestApi\V1\GetResourceOrderResponseFixture;
use Swag\PayPal\Test\Unit\Mock\RestApi\ApiContextFactoryMock;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(OrdersResource::class)]
class OrdersResourceTest extends TestCase
{
    public function testGetReturnsTheOrderWithItsId(): void
    {
        $ordersResponse = $this->createOrdersResource(GetResourceOrderResponseFixture::get())->get(
            'ordersId',
            TestDefaults::SALES_CHANNEL
        );

        $orders = \json_encode($ordersResponse);
        static::assertNotFalse($orders);

        $ordersArray = \json_decode($orders, true);

        static::assertSame(GetResourceOrderResponseFixture::ID, $ordersArray['id']);
    }

    /**
     * @param array<mixed> $response
     */
    private function createOrdersResource(array $response): OrdersResource
    {
        $contextFactory = new ApiContextFactoryMock();
        $gateways = new TestGateways(new TestClient([new Response(200, [], \json_encode($response, \JSON_THROW_ON_ERROR))]), new RequestService());
        $gateways->setCachedToken($contextFactory->getApiContext(TestDefaults::SALES_CHANNEL));

        return new OrdersResource($gateways->paymentV1Gateway(), $contextFactory);
    }
}
