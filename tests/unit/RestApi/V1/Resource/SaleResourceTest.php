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
use Swag\PayPal\RestApi\V1\Resource\SaleResource;
use Swag\PayPal\Test\Unit\_fixtures\RestApi\V1\GetResourceSaleResponseFixture;
use Swag\PayPal\Test\Unit\Mock\RestApi\ApiContextFactoryMock;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(SaleResource::class)]
class SaleResourceTest extends TestCase
{
    public function testGetReturnsTheSaleWithItsId(): void
    {
        $saleResponse = $this->createSaleResource(GetResourceSaleResponseFixture::get())->get(
            'saleId',
            TestDefaults::SALES_CHANNEL
        );

        $sale = \json_encode($saleResponse);
        static::assertNotFalse($sale);

        $saleArray = \json_decode($sale, true);

        static::assertSame(GetResourceSaleResponseFixture::ID, $saleArray['id']);
    }

    /**
     * @param array<mixed> $response
     */
    private function createSaleResource(array $response): SaleResource
    {
        $contextFactory = new ApiContextFactoryMock();
        $gateways = new TestGateways(new TestClient([new Response(200, [], \json_encode($response, \JSON_THROW_ON_ERROR))]), new RequestService());
        $gateways->setCachedToken($contextFactory->getApiContext(TestDefaults::SALES_CHANNEL));

        return new SaleResource($gateways->paymentV1Gateway(), $contextFactory);
    }
}
