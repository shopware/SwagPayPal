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
use Shopware\PayPalSDK\Struct\V2\Order\PurchaseUnit\Payments\Refund;
use Shopware\PayPalSDK\Test\Gateway\TestGateways;
use Shopware\PayPalSDK\Test\Request\TestClient;
use Swag\PayPal\RestApi\PartnerAttributionId;
use Swag\PayPal\RestApi\RequestService;
use Swag\PayPal\RestApi\V2\Resource\CaptureResource;
use Swag\PayPal\Test\Unit\_fixtures\RestApi\V2\GetCapture;
use Swag\PayPal\Test\Unit\_fixtures\RestApi\V2\RefundCapture;
use Swag\PayPal\Test\Unit\Mock\RestApi\ApiContextFactoryMock;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(CaptureResource::class)]
class CaptureResourceTest extends TestCase
{
    private TestClient $client;

    protected function setUp(): void
    {
        $this->client = new TestClient();
    }

    public function testGetReturnsTheCaptureWhichIsNotFinal(): void
    {
        $captureId = GetCapture::ID;
        $capture = $this->createResource(GetCapture::get())->get($captureId, TestDefaults::SALES_CHANNEL);

        static::assertSame($captureId, $capture->getId());
        static::assertFalse($capture->isFinalCapture());
    }

    public function testRefundReturnsTheTotalRefundedAmount(): void
    {
        $refund = new Refund();
        $refund = $this->createResource(RefundCapture::get())->refund(
            'captureId',
            $refund,
            TestDefaults::SALES_CHANNEL,
            PartnerAttributionId::PAYPAL_CLASSIC,
            false
        );

        static::assertSame(RefundCapture::TOTAL_REFUNDED_AMOUNT_VALUE, $refund->getSellerPayableBreakdown()->getTotalRefundedAmount()->getValue());
    }

    public function testRefundAsksForAMinimalResponseByDefault(): void
    {
        $this->createResource(RefundCapture::get())->refund('captureId', new Refund(), TestDefaults::SALES_CHANNEL, PartnerAttributionId::PAYPAL_CLASSIC);

        static::assertSame('', $this->client->getLast()?->getRequest()->getHeaderLine('Prefer'));
    }

    public function testRefundAsksForTheFullRefundOnRequest(): void
    {
        $this->createResource(RefundCapture::get())->refund('captureId', new Refund(), TestDefaults::SALES_CHANNEL, PartnerAttributionId::PAYPAL_CLASSIC, false);

        static::assertSame('return=representation', $this->client->getLast()?->getRequest()->getHeaderLine('Prefer'));
    }

    /**
     * @param array<mixed> $response
     */
    private function createResource(array $response): CaptureResource
    {
        $contextFactory = new ApiContextFactoryMock();
        $this->client->addResponse(new Response(200, [], \json_encode($response, \JSON_THROW_ON_ERROR)));
        $gateways = new TestGateways($this->client, new RequestService());
        $gateways->setCachedToken($contextFactory->getApiContext(TestDefaults::SALES_CHANNEL));

        return new CaptureResource($gateways->paymentGateway(), $contextFactory);
    }
}
