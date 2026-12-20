<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Unit\Checkout\PUI\Service;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Test\Generator;
use Swag\PayPal\Checkout\PUI\Service\PUIFraudNetDataService;
use Swag\PayPal\Setting\Service\CredentialsUtilInterface;
use Swag\PayPal\Util\Lifecycle\Method\PaymentMethodDataRegistry;
use Swag\PayPal\Util\Lifecycle\Method\PUIMethodData;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(PUIFraudNetDataService::class)]
class PUIFraudNetDataServiceTest extends TestCase
{
    public function testBuildCheckoutData(): void
    {
        $paymentMethodId = Uuid::randomHex();
        $registry = static::createStub(PaymentMethodDataRegistry::class);
        $registry->method('getPaymentMethod')->willReturn(static::createStub(PUIMethodData::class));
        $registry->method('getEntityIdFromData')->willReturn($paymentMethodId);

        $context = Generator::generateSalesChannelContext();
        $credentialsUtil = $this->createMock(CredentialsUtilInterface::class);
        $credentialsUtil
            ->expects($this->once())
            ->method('isSandbox')
            ->with($context->getSalesChannelId())
            ->willReturn(true);

        $data = (new PUIFraudNetDataService($registry, $credentialsUtil))->buildCheckoutData($context);

        static::assertSame('shopware6_checkout-page', $data->getWebsiteIdentifier());
        static::assertTrue(Uuid::isValid($data->getSessionIdentifier()));
        static::assertTrue($data->isSandbox());
        static::assertSame($paymentMethodId, $data->getPaymentMethodId());
    }

    public function testSessionIdentifierIsUniquePerCall(): void
    {
        $registry = static::createStub(PaymentMethodDataRegistry::class);
        $registry->method('getPaymentMethod')->willReturn(static::createStub(PUIMethodData::class));
        $registry->method('getEntityIdFromData')->willReturn(Uuid::randomHex());
        $service = new PUIFraudNetDataService($registry, static::createStub(CredentialsUtilInterface::class));
        $context = Generator::generateSalesChannelContext();

        static::assertNotSame(
            $service->buildCheckoutData($context)->getSessionIdentifier(),
            $service->buildCheckoutData($context)->getSessionIdentifier()
        );
    }

    public function testCheckoutDataIsNotSandboxForLiveCredentials(): void
    {
        $registry = static::createStub(PaymentMethodDataRegistry::class);
        $registry->method('getPaymentMethod')->willReturn(static::createStub(PUIMethodData::class));
        $registry->method('getEntityIdFromData')->willReturn(Uuid::randomHex());
        $credentialsUtil = static::createStub(CredentialsUtilInterface::class);
        $credentialsUtil->method('isSandbox')->willReturn(false);

        $data = (new PUIFraudNetDataService($registry, $credentialsUtil))->buildCheckoutData(Generator::generateSalesChannelContext());

        static::assertFalse($data->isSandbox());
    }
}
