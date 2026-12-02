<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Checkout\Ucp;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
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

    private PaymentMethodUtil&MockObject $paymentMethodUtil;

    private RedirectPaymentHandler $handler;

    protected function setUp(): void
    {
        if (!\interface_exists(PaymentHandlerInterface::class)) {
            static::markTestSkipped('ucp-php-sdk/core is not installed');
        }

        $this->paymentMethodUtil = $this->createMock(PaymentMethodUtil::class);
        $this->handler = new RedirectPaymentHandler(self::HANDLER_ID, self::HANDLER_IDENTIFIER, $this->paymentMethodUtil);
    }

    public function testDescribe(): void
    {
        $descriptor = $this->handler->describe(new RequestContext('shop.example'));

        static::assertSame(self::HANDLER_ID, $this->handler->id());
        static::assertSame(self::HANDLER_ID, $descriptor->id);
        static::assertSame(self::HANDLER_ID, $descriptor->name);
        static::assertFalse($descriptor->config['tokenization']);
        static::assertEquals($descriptor, PaymentHandlerDescriptor::fromArray($descriptor->toArray()));
    }

    public function testPrepareInstrumentResolvesPaymentMethodOfSalesChannel(): void
    {
        $this->paymentMethodUtil
            ->expects($this->once())
            ->method('getActivePaymentMethodId')
            ->with(self::HANDLER_IDENTIFIER, self::SALES_CHANNEL_ID)
            ->willReturn(self::PAYMENT_METHOD_ID);

        $prepared = $this->handler->prepareInstrument(
            new PaymentInstrument(type: 'redirect', handlerId: self::HANDLER_ID),
            $this->createRequestContext(self::SALES_CHANNEL_ID),
        );

        static::assertSame(['paymentMethodId' => self::PAYMENT_METHOD_ID, 'token' => ''], $prepared);
    }

    public function testPrepareInstrumentWithoutActivePaymentMethod(): void
    {
        $this->paymentMethodUtil->method('getActivePaymentMethodId')->willReturn(null);

        $prepared = $this->handler->prepareInstrument(
            new PaymentInstrument(type: 'redirect', handlerId: self::HANDLER_ID),
            $this->createRequestContext(self::SALES_CHANNEL_ID),
        );

        static::assertSame(['paymentMethodId' => '', 'token' => ''], $prepared);
    }

    public function testPrepareInstrumentWithoutSalesChannel(): void
    {
        $this->paymentMethodUtil->expects($this->never())->method('getActivePaymentMethodId');

        $prepared = $this->handler->prepareInstrument(
            new PaymentInstrument(type: 'redirect', handlerId: self::HANDLER_ID),
            $this->createRequestContext(null),
        );

        static::assertSame(['paymentMethodId' => '', 'token' => ''], $prepared);
    }

    public function testDoesNotTokenize(): void
    {
        static::assertFalse($this->handler->supportsTokenization());
        static::assertNull($this->handler->tokenize(
            new PaymentInstrument(type: 'redirect', handlerId: self::HANDLER_ID),
            $this->createRequestContext(self::SALES_CHANNEL_ID),
        ));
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
