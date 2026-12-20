<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Unit\PaymentsApi\Administration;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Order\OrderCollection;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\ShopwareHttpException;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;
use Shopware\PayPalSDK\Struct\V1\Capture;
use Shopware\PayPalSDK\Struct\V1\Payment;
use Shopware\PayPalSDK\Struct\V1\Payment\Transaction\RelatedResource;
use Shopware\PayPalSDK\Struct\V1\Payment\Transaction\RelatedResource\Authorization;
use Shopware\PayPalSDK\Struct\V1\Payment\Transaction\RelatedResource\Order;
use Shopware\PayPalSDK\Struct\V1\Payment\Transaction\RelatedResource\Sale;
use Swag\PayPal\PaymentsApi\Administration\Exception\RequiredParameterInvalidException;
use Swag\PayPal\PaymentsApi\Administration\PayPalPaymentController;
use Swag\PayPal\RestApi\V1\Resource\AuthorizationResource;
use Swag\PayPal\RestApi\V1\Resource\CaptureResource;
use Swag\PayPal\RestApi\V1\Resource\OrdersResource;
use Swag\PayPal\RestApi\V1\Resource\PaymentResource;
use Swag\PayPal\RestApi\V1\Resource\SaleResource;
use Swag\PayPal\Test\Unit\_fixtures\RestApi\V1\CaptureAuthorizationResponseFixture;
use Swag\PayPal\Test\Unit\_fixtures\RestApi\V1\GetPaymentSaleResponseFixture;
use Swag\PayPal\Test\Unit\_fixtures\RestApi\V1\GetResourceAuthorizeResponseFixture;
use Swag\PayPal\Test\Unit\_fixtures\RestApi\V1\GetResourceOrderResponseFixture;
use Swag\PayPal\Test\Unit\_fixtures\RestApi\V1\GetResourceSaleResponseFixture;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(PayPalPaymentController::class)]
class PayPalPaymentControllerTest extends TestCase
{
    private const KEY_TO_TEST = 'keyToTest';
    private const VALUE_TO_TEST = 'valueToTest';

    private PayPalPaymentController $controller;

    /**
     * @var StaticEntityRepository<OrderCollection>
     */
    private StaticEntityRepository $orderRepository;

    protected function setUp(): void
    {
        $this->orderRepository = new StaticEntityRepository([]);

        $paymentResource = static::createStub(PaymentResource::class);
        $paymentResource->method('get')->willReturn((new Payment())->assign(GetPaymentSaleResponseFixture::get()));
        $saleResource = static::createStub(SaleResource::class);
        $saleResource->method('get')->willReturn((new Sale())->assign(GetResourceSaleResponseFixture::get()));
        $authorizationResource = static::createStub(AuthorizationResource::class);
        $authorizationResource->method('get')->willReturn((new Authorization())->assign(GetResourceAuthorizeResponseFixture::get()));
        $ordersResource = static::createStub(OrdersResource::class);
        $ordersResource->method('get')->willReturn((new Order())->assign(GetResourceOrderResponseFixture::get()));
        $captureResource = static::createStub(CaptureResource::class);
        $captureResource->method('get')->willReturn((new Capture())->assign(CaptureAuthorizationResponseFixture::get()));

        $this->controller = new PayPalPaymentController(
            $paymentResource,
            $saleResource,
            $authorizationResource,
            $ordersResource,
            $captureResource,
            $this->orderRepository,
        );
    }

    public function testGetPaymentDetails(): void
    {
        $context = Context::createDefaultContext();
        $order = new OrderEntity();
        $order->setId('testOrderId');
        $order->setSalesChannelId(Uuid::randomHex());
        $this->orderRepository->addSearch(new OrderCollection([$order]));
        $responseContent = $this->controller->paymentDetails('testOrderId', 'testPaymentId', $context)->getContent();
        static::assertNotFalse($responseContent);

        $paymentDetails = \json_decode($responseContent, true);

        static::assertSame(
            GetPaymentSaleResponseFixture::TRANSACTION_AMOUNT_DETAILS_SUBTOTAL,
            $paymentDetails['transactions'][0]['amount']['details']['subtotal']
        );
    }

    public function testGetPaymentDetailsWithInvalidOrder(): void
    {
        $context = Context::createDefaultContext();
        $this->orderRepository->addSearch(new OrderCollection());

        $this->expectException(ShopwareHttpException::class);
        $this->expectExceptionMessageMatches('/Could not find order with id \"testOrderId\"/');
        $this->controller->paymentDetails('testOrderId', 'testPaymentId', $context)->getContent();
    }

    public static function dataProviderTestResourceDetails(): array
    {
        return [
            [
                RelatedResource::AUTHORIZE,
                [
                    self::KEY_TO_TEST => 'id',
                    self::VALUE_TO_TEST => GetResourceAuthorizeResponseFixture::ID,
                ],
            ],
            [
                RelatedResource::CAPTURE,
                [
                    self::KEY_TO_TEST => 'is_final_capture',
                    self::VALUE_TO_TEST => true,
                ],
            ],
            [
                RelatedResource::ORDER,
                [
                    self::KEY_TO_TEST => 'id',
                    self::VALUE_TO_TEST => GetResourceOrderResponseFixture::ID,
                ],
            ],
            [
                RelatedResource::SALE,
                [
                    self::KEY_TO_TEST => 'id',
                    self::VALUE_TO_TEST => GetResourceSaleResponseFixture::ID,
                ],
            ],
        ];
    }

    #[DataProvider('dataProviderTestResourceDetails')]
    public function testResourceDetailsReturnTheRequestedResourceOfEachType(string $resourceType, array $assertions): void
    {
        $context = Context::createDefaultContext();
        $order = new OrderEntity();
        $order->setId('testOrderId');
        $order->setSalesChannelId(Uuid::randomHex());
        $this->orderRepository->addSearch(new OrderCollection([$order]));
        $responseContent = $this->controller->resourceDetails($context, $resourceType, 'testResourceId', 'testOrderId')->getContent();
        static::assertNotFalse($responseContent);

        $resource = \json_decode($responseContent, true);

        static::assertSame($assertions[self::VALUE_TO_TEST], $resource[$assertions[self::KEY_TO_TEST]]);
    }

    public function testResourceDetailsWithInvalidResourceType(): void
    {
        $context = Context::createDefaultContext();
        $order = new OrderEntity();
        $order->setId('testOrderId');
        $order->setSalesChannelId(Uuid::randomHex());
        $this->orderRepository->addSearch(new OrderCollection([$order]));
        $this->expectException(RequiredParameterInvalidException::class);
        $this->expectExceptionMessageMatches('/\A' . \preg_quote('Required parameter "resourceType" is missing or invalid', '/') . '\z/');
        $this->controller->resourceDetails($context, 'unknown', 'testResourceId', 'testOrderId')->getContent();
    }
}
