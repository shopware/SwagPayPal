<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Unit\Checkout\Ucp;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Swag\PayPal\Checkout\Ucp\RedirectPaymentHandler;
use Swag\PayPal\Util\PaymentMethodUtil;
use Ucp\Sdk\Contract\PaymentHandlerInterface;
use Ucp\Sdk\Model\Checkout\PaymentInstrument;
use Ucp\Sdk\Model\Config\RuntimeConfiguration;
use Ucp\Sdk\Model\Profile\PaymentHandlerDescriptor;
use Ucp\Sdk\Model\RequestContext;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(RedirectPaymentHandler::class)]
class RedirectPaymentHandlerTest extends TestCase
{
    private const HANDLER_ID = 'com.shopware.paypal.ideal';
    private const HANDLER_IDENTIFIER = 'Swag\PayPal\Checkout\Payment\Method\IdealAPMHandler';
    private const SALES_CHANNEL_ID = '98432def39fc4624b33213a56b8c944d';
    private const PAYMENT_METHOD_ID = '0f3b3f1f7a4b4d0d9a3c1c2b5e6f7a8b';

    protected function setUp(): void
    {
        if (!\interface_exists(PaymentHandlerInterface::class)) {
            static::markTestSkipped('ucp-php-sdk/core is not installed');
        }
    }

    public function testDescribesItselfAsRedirectHandlerWithoutTokenization(): void
    {
        $handler = $this->createHandler(static::createStub(PaymentMethodUtil::class));

        $descriptor = $handler->describe(new RequestContext('shop.example'));

        static::assertSame(self::HANDLER_ID, $handler->id());
        static::assertSame(self::HANDLER_ID, $descriptor->id);
        static::assertSame(self::HANDLER_ID, $descriptor->name);
        static::assertFalse($descriptor->config['tokenization']);
        static::assertEquals($descriptor, PaymentHandlerDescriptor::fromArray($descriptor->toArray()));
    }

    public function testPrepareInstrumentReturnsActivePaymentMethodOfSalesChannel(): void
    {
        $paymentMethodUtil = $this->createMock(PaymentMethodUtil::class);
        $paymentMethodUtil
            ->expects($this->once())
            ->method('getActivePaymentMethodId')
            ->with(self::HANDLER_IDENTIFIER, self::SALES_CHANNEL_ID)
            ->willReturn(self::PAYMENT_METHOD_ID);

        $prepared = $this->createHandler($paymentMethodUtil)->prepareInstrument(
            $this->createInstrument(),
            $this->createRequestContext(self::SALES_CHANNEL_ID),
        );

        static::assertSame(['paymentMethodId' => self::PAYMENT_METHOD_ID, 'token' => ''], $prepared);
    }

    public function testPrepareInstrumentReturnsNoPaymentMethodWhenItIsInactive(): void
    {
        $paymentMethodUtil = static::createStub(PaymentMethodUtil::class);
        $paymentMethodUtil->method('getActivePaymentMethodId')->willReturn(null);

        $prepared = $this->createHandler($paymentMethodUtil)->prepareInstrument(
            $this->createInstrument(),
            $this->createRequestContext(self::SALES_CHANNEL_ID),
        );

        static::assertSame(['paymentMethodId' => '', 'token' => ''], $prepared);
    }

    public function testPrepareInstrumentReturnsNoPaymentMethodWithoutSalesChannel(): void
    {
        $paymentMethodUtil = $this->createMock(PaymentMethodUtil::class);
        $paymentMethodUtil->expects($this->never())->method('getActivePaymentMethodId');

        $prepared = $this->createHandler($paymentMethodUtil)->prepareInstrument(
            $this->createInstrument(),
            $this->createRequestContext(null),
        );

        static::assertSame(['paymentMethodId' => '', 'token' => ''], $prepared);
    }

    public function testDoesNotTokenize(): void
    {
        $handler = $this->createHandler(static::createStub(PaymentMethodUtil::class));

        static::assertFalse($handler->supportsTokenization());
        static::assertNull($handler->tokenize($this->createInstrument(), $this->createRequestContext(self::SALES_CHANNEL_ID)));
    }

    private function createHandler(PaymentMethodUtil $paymentMethodUtil): RedirectPaymentHandler
    {
        return new RedirectPaymentHandler(self::HANDLER_ID, self::HANDLER_IDENTIFIER, $paymentMethodUtil);
    }

    private function createInstrument(): PaymentInstrument
    {
        return new PaymentInstrument(type: 'redirect', handlerId: self::HANDLER_ID);
    }

    private function createRequestContext(?string $salesChannelId): RequestContext
    {
        return new RequestContext(
            host: 'shop.example',
            runtimeConfiguration: new RuntimeConfiguration(
                version: '2026-08-25',
                baseUri: 'https://shop.example',
                tenantIdentifier: $salesChannelId,
            ),
        );
    }
}
