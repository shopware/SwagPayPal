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
use Shopware\PayPalSDK\Struct\V2\Order\PurchaseUnit\Payments\Refund;
use Swag\PayPal\RestApi\PartnerAttributionId;
use Swag\PayPal\RestApi\V2\Resource\CaptureResource;
use Swag\PayPal\Test\Mock\PayPal\Client\_fixtures\V2\GetCapture;
use Swag\PayPal\Test\Mock\PayPal\Client\_fixtures\V2\RefundCapture;
use Swag\PayPal\Test\Mock\PayPalSDK\ApiContextFactoryMock;
use Swag\PayPal\Test\Mock\PayPalSDK\GatewayTestBehaviour;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(CaptureResource::class)]
class CaptureResourceTest extends TestCase
{
    use GatewayTestBehaviour;

    public function testGet(): void
    {
        $captureId = GetCapture::ID;
        $capture = $this->createResource()->get($captureId, TestDefaults::SALES_CHANNEL);

        static::assertSame($captureId, $capture->getId());
        static::assertFalse($capture->isFinalCapture());
    }

    public function testRefund(): void
    {
        $refund = new Refund();
        $refund = $this->createResource()->refund(
            'captureId',
            $refund,
            TestDefaults::SALES_CHANNEL,
            PartnerAttributionId::PAYPAL_CLASSIC,
            false
        );

        static::assertSame(RefundCapture::TOTAL_REFUNDED_AMOUNT_VALUE, $refund->getSellerPayableBreakdown()->getTotalRefundedAmount()->getValue());
    }

    private function createResource(): CaptureResource
    {
        return new CaptureResource(self::paymentGateway(), new ApiContextFactoryMock());
    }
}
