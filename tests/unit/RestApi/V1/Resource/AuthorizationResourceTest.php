<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Unit\RestApi\V1\Resource;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Test\TestDefaults;
use Swag\PayPal\RestApi\V1\Resource\AuthorizationResource;
use Swag\PayPal\Test\Mock\PayPal\Client\_fixtures\V1\GetResourceAuthorizeResponseFixture;
use Swag\PayPal\Test\Mock\PayPalSDK\ApiContextFactoryMock;
use Swag\PayPal\Test\Mock\PayPalSDK\GatewayTestBehaviour;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(AuthorizationResource::class)]
class AuthorizationResourceTest extends TestCase
{
    use GatewayTestBehaviour;

    public function testGet(): void
    {
        $authorizationResponse = $this->createAuthorizationResource()->get(
            'authorizationId',
            TestDefaults::SALES_CHANNEL
        );

        $authorization = \json_encode($authorizationResponse);
        static::assertNotFalse($authorization);

        $authorizationArray = \json_decode($authorization, true);

        static::assertSame(GetResourceAuthorizeResponseFixture::ID, $authorizationArray['id']);
    }

    private function createAuthorizationResource(): AuthorizationResource
    {
        return new AuthorizationResource(self::paymentV1Gateway(), new ApiContextFactoryMock());
    }
}
