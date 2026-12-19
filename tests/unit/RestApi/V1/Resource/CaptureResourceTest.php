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
use Swag\PayPal\RestApi\V1\Resource\CaptureResource;
use Swag\PayPal\Test\Unit\_fixtures\RestApi\V1\CaptureAuthorizationResponseFixture;
use Swag\PayPal\Test\Unit\Mock\RestApi\ApiContextFactoryMock;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(CaptureResource::class)]
class CaptureResourceTest extends TestCase
{
    public function testGetReturnsTheCaptureWithItsFinalCaptureFlag(): void
    {
        $captureResponse = $this->createCaptureResource(CaptureAuthorizationResponseFixture::get())->get(
            'captureId',
            TestDefaults::SALES_CHANNEL
        );

        $capture = \json_encode($captureResponse);
        static::assertNotFalse($capture);

        $captureArray = \json_decode($capture, true);

        static::assertTrue($captureArray['is_final_capture']);
    }

    /**
     * @param array<mixed> $response
     */
    private function createCaptureResource(array $response): CaptureResource
    {
        $contextFactory = new ApiContextFactoryMock();
        $gateways = new TestGateways(new TestClient([new Response(200, [], \json_encode($response, \JSON_THROW_ON_ERROR))]), new RequestService());
        $gateways->setCachedToken($contextFactory->getApiContext(TestDefaults::SALES_CHANNEL));

        return new CaptureResource($gateways->paymentV1Gateway(), $contextFactory);
    }
}
