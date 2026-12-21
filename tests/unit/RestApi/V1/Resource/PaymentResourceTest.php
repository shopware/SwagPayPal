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
use Shopware\PayPalSDK\Struct\ConstantsV1;
use Shopware\PayPalSDK\Test\Gateway\TestGateways;
use Shopware\PayPalSDK\Test\Request\TestClient;
use Swag\PayPal\RestApi\RequestService;
use Swag\PayPal\RestApi\V1\Resource\PaymentResource;
use Swag\PayPal\Test\Unit\_fixtures\RestApi\V1\GetPaymentAuthorizeResponseFixture;
use Swag\PayPal\Test\Unit\_fixtures\RestApi\V1\GetPaymentCapturedOrderResponseFixture;
use Swag\PayPal\Test\Unit\_fixtures\RestApi\V1\GetPaymentOrderResponseFixture;
use Swag\PayPal\Test\Unit\_fixtures\RestApi\V1\GetPaymentSaleResponseFixture;
use Swag\PayPal\Test\Unit\_fixtures\RestApi\V1\GetPaymentSaleWithRefundResponseFixture;
use Swag\PayPal\Test\Unit\Mock\RestApi\ApiContextFactoryMock;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(PaymentResource::class)]
class PaymentResourceTest extends TestCase
{
    private const TEST_PAYMENT_ID = 'testPaymentId';

    public function testGetSaleReturnsTheCompletedSaleOfThePayment(): void
    {
        $payment = $this->createPaymentResource(GetPaymentSaleResponseFixture::get())->get(self::TEST_PAYMENT_ID, TestDefaults::SALES_CHANNEL);

        $transaction = $payment->getTransactions()->first();
        static::assertNotNull($payment->getLinks()->first());

        $sale = $transaction?->getRelatedResources()->first()?->getSale();
        static::assertNotNull($sale);
        static::assertSame(ConstantsV1::STATUS_COMPLETED, $sale->getState());
    }

    public function testGetSaleWithRefund(): void
    {
        $payment = $this->createPaymentResource(GetPaymentSaleWithRefundResponseFixture::get())->get(self::TEST_PAYMENT_ID, TestDefaults::SALES_CHANNEL);

        $transaction = $payment->getTransactions()->first();
        static::assertNotNull($payment->getLinks()->first());

        $sale = $transaction?->getRelatedResources()->first()?->getSale();
        static::assertNotNull($sale);
        static::assertSame(ConstantsV1::STATUS_PARTIALLY_REFUNDED, $sale->getState());

        $refund = $transaction?->getRelatedResources()->getAt(1)?->getRefund();
        static::assertNotNull($refund);
        static::assertSame(ConstantsV1::STATUS_COMPLETED, $refund->getState());
    }

    public function testGetOrderReturnsThePendingOrderOfThePayment(): void
    {
        $payment = $this->createPaymentResource(GetPaymentOrderResponseFixture::get())->get(self::TEST_PAYMENT_ID, TestDefaults::SALES_CHANNEL);

        $transaction = $payment->getTransactions()->first();
        static::assertNotNull($payment->getLinks()->first());
        $order = $transaction?->getRelatedResources()->first()?->getOrder();

        static::assertNotNull($order);
        static::assertSame(ConstantsV1::STATUS_PENDING, $order->getState());
    }

    public function testGetCapturedAuthorizeWithRefunds(): void
    {
        $payment = $this->createPaymentResource(GetPaymentAuthorizeResponseFixture::get())->get(self::TEST_PAYMENT_ID, TestDefaults::SALES_CHANNEL);

        $transaction = $payment->getTransactions()->first();
        static::assertNotNull($payment->getLinks()->first());
        $authorization = $transaction?->getRelatedResources()->first()?->getAuthorization();

        static::assertNotNull($authorization);
        static::assertSame(ConstantsV1::STATUS_CAPTURED, $authorization->getState());

        $capture = $transaction?->getRelatedResources()->getAt(1)?->getCapture();
        static::assertNotNull($capture);
        static::assertSame(ConstantsV1::STATUS_PARTIALLY_REFUNDED, $capture->getState());

        $refund = $transaction?->getRelatedResources()->getAt(2)?->getRefund();
        static::assertNotNull($refund);
        static::assertSame(ConstantsV1::STATUS_COMPLETED, $refund->getState());
    }

    public function testGetCapturedOrder(): void
    {
        $payment = $this->createPaymentResource(GetPaymentCapturedOrderResponseFixture::get())->get(self::TEST_PAYMENT_ID, TestDefaults::SALES_CHANNEL);

        $transaction = $payment->getTransactions()->first();
        static::assertNotNull($payment->getLinks()->first());

        $order = $transaction?->getRelatedResources()->first()?->getOrder();
        static::assertNotNull($order);
        static::assertSame(ConstantsV1::STATUS_COMPLETED, $order->getState());

        $capture = $transaction?->getRelatedResources()->getAt(1)?->getCapture();
        static::assertNotNull($capture);
        static::assertSame(ConstantsV1::STATUS_COMPLETED, $capture->getState());
    }

    /**
     * @param array<mixed> $response
     */
    private function createPaymentResource(array $response): PaymentResource
    {
        $contextFactory = new ApiContextFactoryMock();
        $gateways = new TestGateways(new TestClient([new Response(200, [], \json_encode($response, \JSON_THROW_ON_ERROR))]), new RequestService());
        $gateways->setCachedToken($contextFactory->getApiContext(TestDefaults::SALES_CHANNEL));

        return new PaymentResource($gateways->paymentV1Gateway(), $contextFactory);
    }
}
