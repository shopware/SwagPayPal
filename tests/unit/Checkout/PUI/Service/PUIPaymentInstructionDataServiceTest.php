<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Unit\Checkout\PUI\Service;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionEntity;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Test\Generator;
use Shopware\PayPalSDK\Struct\V2\Order\PaymentSource\PayUponInvoice;
use Swag\PayPal\Checkout\PUI\Exception\PaymentInstructionsNotReadyException;
use Swag\PayPal\Checkout\PUI\SalesChannel\AbstractPUIPaymentInstructionsRoute;
use Swag\PayPal\Checkout\PUI\SalesChannel\PUIPaymentInstructionsResponse;
use Swag\PayPal\Checkout\PUI\Service\PUIPaymentInstructionDataService;
use Swag\PayPal\Util\Lifecycle\Method\PaymentMethodDataRegistry;
use Swag\PayPal\Util\Lifecycle\Method\PUIMethodData;
use Symfony\Component\Routing\RouterInterface;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(PUIPaymentInstructionDataService::class)]
class PUIPaymentInstructionDataServiceTest extends TestCase
{
    private string $puiPaymentMethodId;

    protected function setUp(): void
    {
        $this->puiPaymentMethodId = Uuid::randomHex();
    }

    public function testReturnsNullForOtherPaymentMethod(): void
    {
        $route = $this->createMock(AbstractPUIPaymentInstructionsRoute::class);
        $route
            ->expects($this->never())
            ->method('getPaymentInstructions');

        $service = new PUIPaymentInstructionDataService($this->createRegistry(), $route, $this->createRouter());

        static::assertNull($service->buildFinishData($this->createTransaction(Uuid::randomHex()), Generator::generateSalesChannelContext()));
    }

    public function testBuildsUrlsAndInstructions(): void
    {
        $transaction = $this->createTransaction($this->puiPaymentMethodId);
        $context = Generator::generateSalesChannelContext();
        $instructions = new PayUponInvoice();

        $route = $this->createMock(AbstractPUIPaymentInstructionsRoute::class);
        $route
            ->expects($this->once())
            ->method('getPaymentInstructions')
            ->with($transaction->getId(), $context)
            ->willReturn(new PUIPaymentInstructionsResponse($instructions));

        $service = new PUIPaymentInstructionDataService($this->createRegistry(), $route, $this->createRouter());
        $data = $service->buildFinishData($transaction, $context);

        static::assertNotNull($data);
        static::assertSame('frontend.paypal.pui.payment_instructions?transactionId=' . $transaction->getId(), $data->getPollingUrl());
        static::assertSame('frontend.checkout.finish.page?orderId=' . $transaction->getOrderId(), $data->getFinishUrl());
        static::assertSame(
            'frontend.account.edit-order.page?orderId=' . $transaction->getOrderId() . '&error-code=CHECKOUT__PAYPAL_PAYMENT_DECLINED',
            $data->getErrorUrl()
        );
        static::assertSame($this->puiPaymentMethodId, $data->getVars()['paymentMethodId']);
        static::assertSame($instructions, $data->getPaymentInstructions());
    }

    public function testKeepsInstructionsEmptyWhenNotReady(): void
    {
        $transaction = $this->createTransaction($this->puiPaymentMethodId);

        $route = static::createStub(AbstractPUIPaymentInstructionsRoute::class);
        $route
            ->method('getPaymentInstructions')
            ->willThrowException(new PaymentInstructionsNotReadyException($transaction->getId()));

        $service = new PUIPaymentInstructionDataService($this->createRegistry(), $route, $this->createRouter());
        $data = $service->buildFinishData($transaction, Generator::generateSalesChannelContext());

        static::assertNotNull($data);
        static::assertNull($data->getPaymentInstructions());
        static::assertSame('frontend.paypal.pui.payment_instructions?transactionId=' . $transaction->getId(), $data->getPollingUrl());
    }

    private function createTransaction(string $paymentMethodId): OrderTransactionEntity
    {
        $transaction = new OrderTransactionEntity();
        $transaction->setId(Uuid::randomHex());
        $transaction->setOrderId(Uuid::randomHex());
        $transaction->setPaymentMethodId($paymentMethodId);

        return $transaction;
    }

    private function createRegistry(): PaymentMethodDataRegistry
    {
        $registry = static::createStub(PaymentMethodDataRegistry::class);
        $registry->method('getPaymentMethod')->willReturn(static::createStub(PUIMethodData::class));
        $registry->method('getEntityIdFromData')->willReturn($this->puiPaymentMethodId);

        return $registry;
    }

    private function createRouter(): RouterInterface
    {
        $router = static::createStub(RouterInterface::class);
        $router
            ->method('generate')
            ->willReturnCallback(static fn (string $name, array $parameters = []): string => $name . '?' . \http_build_query($parameters));

        return $router;
    }
}
