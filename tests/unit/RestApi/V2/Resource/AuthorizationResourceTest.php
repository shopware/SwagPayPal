<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Unit\RestApi\V2\Resource;

use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Test\TestDefaults;
use Shopware\PayPalSDK\Struct\V2\Order\PurchaseUnit\Payments\Capture;
use Shopware\PayPalSDK\Test\Gateway\TestGateways;
use Shopware\PayPalSDK\Test\Request\TestClient;
use Swag\PayPal\RestApi\PartnerAttributionId;
use Swag\PayPal\RestApi\RequestService;
use Swag\PayPal\RestApi\V2\Resource\AuthorizationResource;
use Swag\PayPal\Test\Unit\_fixtures\RestApi\V2\CaptureAuthorization;
use Swag\PayPal\Test\Unit\_fixtures\RestApi\V2\GetAuthorization;
use Swag\PayPal\Test\Unit\Mock\RestApi\ApiContextFactoryMock;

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
        $this->client = new TestClient();
    }

    public function testGetReturnsTheAuthorizationWithItsId(): void
    {
        $authorizationId = GetAuthorization::ID;
        $authorization = $this->createResource(GetAuthorization::get())->get($authorizationId, TestDefaults::SALES_CHANNEL);

        static::assertSame($authorizationId, $authorization->getId());
    }

    public function testCaptureReturnsTheCaptureWhichIsNotFinal(): void
    {
        $capture = new Capture();
        $captureResponse = $this->createResource(CaptureAuthorization::get())->capture(
            'authorizationId',
            $capture,
            TestDefaults::SALES_CHANNEL,
            PartnerAttributionId::PAYPAL_CLASSIC,
            false
        );
        static::assertSame(CaptureAuthorization::ID, $captureResponse->getId());
        static::assertFalse($captureResponse->isFinalCapture());
    }

    public function testCaptureAsksForAMinimalResponseByDefault(): void
    {
        $this->createResource(CaptureAuthorization::get())->capture('authorizationId', new Capture(), TestDefaults::SALES_CHANNEL, PartnerAttributionId::PAYPAL_CLASSIC);

        static::assertSame('', $this->client->getLast()?->getRequest()->getHeaderLine('Prefer'));
    }

    public function testCaptureAsksForTheFullCaptureOnRequest(): void
    {
        $this->createResource(CaptureAuthorization::get())->capture('authorizationId', new Capture(), TestDefaults::SALES_CHANNEL, PartnerAttributionId::PAYPAL_CLASSIC, false);

        static::assertSame('return=representation', $this->client->getLast()?->getRequest()->getHeaderLine('Prefer'));
    }

    public function testVoidPostsToTheVoidEndpointOfTheAuthorization(): void
    {
        $this->createResource([])->void('authorizationId', TestDefaults::SALES_CHANNEL, PartnerAttributionId::PAYPAL_CLASSIC);

        $request = $this->client->getLast()?->getRequest();
        static::assertNotNull($request);
        static::assertSame('POST', $request->getMethod());
        static::assertStringEndsWith('/authorizations/authorizationId/void', $request->getUri()->getPath());
    }

    /**
     * @param array<mixed> $response
     */
    private function createResource(array $response): AuthorizationResource
    {
        $this->client->addResponse(new Response(200, [], \json_encode($response, \JSON_THROW_ON_ERROR)));
        $contextFactory = new ApiContextFactoryMock();
        $gateways = new TestGateways($this->client, new RequestService());
        $gateways->setCachedToken($contextFactory->getApiContext(TestDefaults::SALES_CHANNEL));

        return new AuthorizationResource($gateways->paymentGateway(), $contextFactory);
    }
}
