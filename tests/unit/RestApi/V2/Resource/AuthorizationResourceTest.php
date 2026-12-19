<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Unit\RestApi\V2\Resource;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Test\TestDefaults;
use Shopware\PayPalSDK\Struct\V2\Order\PurchaseUnit\Payments\Capture;
use Shopware\PayPalSDK\Test\Request\TestClient;
use Swag\PayPal\RestApi\PartnerAttributionId;
use Swag\PayPal\RestApi\V2\Resource\AuthorizationResource;
use Swag\PayPal\Test\Mock\PayPal\Client\_fixtures\V2\CaptureAuthorization;
use Swag\PayPal\Test\Mock\PayPal\Client\_fixtures\V2\GetAuthorization;
use Swag\PayPal\Test\Mock\PayPalSDK\ApiContextFactoryMock;
use Swag\PayPal\Test\Mock\PayPalSDK\MockRequestHandler;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(AuthorizationResource::class)]
class AuthorizationResourceTest extends TestCase
{
    private TestClient $client;

    protected function setUp(): void
    {
        $this->client = MockRequestHandler::createClient();
    }

    public function testGet(): void
    {
        $authorizationId = GetAuthorization::ID;
        $authorization = $this->createResource()->get($authorizationId, TestDefaults::SALES_CHANNEL);

        static::assertSame($authorizationId, $authorization->getId());
    }

    public function testCapture(): void
    {
        $capture = new Capture();
        $captureResponse = $this->createResource()->capture(
            'authorizationId',
            $capture,
            TestDefaults::SALES_CHANNEL,
            PartnerAttributionId::PAYPAL_CLASSIC,
            false
        );
        static::assertSame(CaptureAuthorization::ID, $captureResponse->getId());
        static::assertFalse($captureResponse->isFinalCapture());
    }

    public function testVoid(): void
    {
        $this->createResource()->void('authorizationId', TestDefaults::SALES_CHANNEL, PartnerAttributionId::PAYPAL_CLASSIC);

        $request = $this->client->getLast()?->getRequest();
        static::assertNotNull($request);
        static::assertSame('POST', $request->getMethod());
        static::assertStringEndsWith('/authorizations/authorizationId/void', $request->getUri()->getPath());
    }

    private function createResource(): AuthorizationResource
    {
        return new AuthorizationResource(MockRequestHandler::createGateways($this->client)->paymentGateway(), new ApiContextFactoryMock());
    }
}
