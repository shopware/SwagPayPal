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
use Swag\PayPal\RestApi\V1\Resource\AuthorizationResource;
use Swag\PayPal\Test\Unit\_fixtures\RestApi\V1\GetResourceAuthorizeResponseFixture;
use Swag\PayPal\Test\Unit\Mock\RestApi\ApiContextFactoryMock;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(AuthorizationResource::class)]
class AuthorizationResourceTest extends TestCase
{
    public function testGetReturnsTheAuthorizationWithItsId(): void
    {
        $authorizationResponse = $this->createAuthorizationResource(GetResourceAuthorizeResponseFixture::get())->get(
            'authorizationId',
            TestDefaults::SALES_CHANNEL
        );

        $authorization = \json_encode($authorizationResponse);
        static::assertNotFalse($authorization);

        $authorizationArray = \json_decode($authorization, true);

        static::assertSame(GetResourceAuthorizeResponseFixture::ID, $authorizationArray['id']);
    }

    /**
     * @param array<mixed> $response
     */
    private function createAuthorizationResource(array $response): AuthorizationResource
    {
        $contextFactory = new ApiContextFactoryMock();
        $gateways = new TestGateways(new TestClient([new Response(200, [], \json_encode($response, \JSON_THROW_ON_ERROR))]), new RequestService());
        $gateways->setCachedToken($contextFactory->getApiContext(TestDefaults::SALES_CHANNEL));

        return new AuthorizationResource($gateways->paymentV1Gateway(), $contextFactory);
    }
}
