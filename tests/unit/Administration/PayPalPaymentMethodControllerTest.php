<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Unit\Administration;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Routing\RoutingException;
use Shopware\Core\System\SalesChannel\SalesChannelCollection;
use Shopware\Core\System\SalesChannel\SalesChannelDefinition;
use Shopware\Core\System\SalesChannel\SalesChannelEntity;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;
use Swag\PayPal\Administration\PayPalPaymentMethodController;
use Swag\PayPal\Checkout\Payment\PayPalPaymentHandler;
use Swag\PayPal\Test\Integration\Util\PaymentMethodUtilTest;
use Swag\PayPal\Util\Lifecycle\Method\PaymentMethodDataRegistry;
use Swag\PayPal\Util\PaymentMethodUtil;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(PayPalPaymentMethodController::class)]
class PayPalPaymentMethodControllerTest extends TestCase
{
    private const PAYPAL_PAYMENT_METHOD_ID = '0afca95b4937428a884830cd516fb826';

    /**
     * @var StaticEntityRepository<SalesChannelCollection>
     */
    private StaticEntityRepository $salesChannelRepo;

    private MockObject&Connection $connection;

    private PayPalPaymentMethodController $payPalPaymentMethodController;

    protected function setUp(): void
    {
        $salesChannel = new SalesChannelEntity();
        $salesChannel->setId(PaymentMethodUtilTest::SALESCHANNEL_WITHOUT_PAYPAL_PAYMENT_METHOD);
        $salesChannel->setName('SwagPayPal Test SalesChannel');

        $this->payPalPaymentMethodController = new PayPalPaymentMethodController(
            new PaymentMethodUtil(
                $this->connection = $this->createMock(Connection::class),
                $this->salesChannelRepo = new StaticEntityRepository([new SalesChannelCollection([$salesChannel])], new SalesChannelDefinition()),
                static::createStub(PaymentMethodDataRegistry::class),
            ),
        );
    }

    public function testSetPayPalPaymentMethodAsSalesChannelDefault(): void
    {
        $this->connection->expects($this->once())
            ->method('fetchAllKeyValue')
            ->willReturn([PayPalPaymentHandler::class => self::PAYPAL_PAYMENT_METHOD_ID]);

        $context = Context::createDefaultContext();

        $response = $this->payPalPaymentMethodController->setPayPalPaymentMethodAsSalesChannelDefault(new Request(), $context);
        static::assertSame(Response::HTTP_NO_CONTENT, $response->getStatusCode());

        static::assertCount(1, $this->salesChannelRepo->updates);
        $updates = $this->salesChannelRepo->updates[0];
        static::assertCount(1, $updates);
        $updateData = $updates[0];
        static::assertArrayHasKey('id', $updateData);
        static::assertSame(PaymentMethodUtilTest::SALESCHANNEL_WITHOUT_PAYPAL_PAYMENT_METHOD, $updateData['id']);
        static::assertArrayHasKey('paymentMethodId', $updateData);
        static::assertSame(self::PAYPAL_PAYMENT_METHOD_ID, $updateData['paymentMethodId']);
    }

    public function testSetPayPalPaymentMethodInvalidParameter(): void
    {
        $request = new Request([], ['salesChannelId' => true]);
        $context = Context::createDefaultContext();

        $this->expectException(RoutingException::class);
        $this->expectExceptionMessageMatches('/\A' . \preg_quote('The parameter "salesChannelId" is invalid.', '/') . '\z/');
        $this->payPalPaymentMethodController->setPayPalPaymentMethodAsSalesChannelDefault($request, $context);
    }
}
