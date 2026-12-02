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
use Swag\PayPal\Checkout\Payment\PayPalPaymentHandler;
use Swag\PayPal\Checkout\Ucp\PaymentHandlerProfileContributor;
use Swag\PayPal\Checkout\Ucp\RedirectPaymentHandler;
use Swag\PayPal\Setting\Exception\PayPalSettingsInvalidException;
use Swag\PayPal\Setting\Service\SettingsValidationServiceInterface;
use Swag\PayPal\Util\PaymentMethodUtil;
use Ucp\Sdk\Contract\ProfileContributorInterface;
use Ucp\Sdk\Model\Profile\PaymentHandlerDescriptor;
use Ucp\Sdk\Model\Profile\PlatformProfile;
use Ucp\Sdk\Model\Profile\ProfileBuildInput;
use Ucp\Sdk\Model\RequestContext;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(PaymentHandlerProfileContributor::class)]
class PaymentHandlerProfileContributorTest extends TestCase
{
    private const WALLET_ID = 'com.shopware.paypal.wallet';
    private const IDEAL_ID = 'com.shopware.paypal.ideal';
    private const FOREIGN_ID = 'com.shopware.invoice';
    private const IDEAL_HANDLER_IDENTIFIER = 'Swag\PayPal\Checkout\Payment\Method\IdealAPMHandler';
    private const SALES_CHANNEL_ID = '98432def39fc4624b33213a56b8c944d';
    private const PAYMENT_METHOD_ID = '0f3b3f1f7a4b4d0d9a3c1c2b5e6f7a8b';

    private PaymentMethodUtil&MockObject $paymentMethodUtil;

    private SettingsValidationServiceInterface&MockObject $settingsValidationService;

    private PaymentHandlerProfileContributor $contributor;

    private PlatformProfile $profile;

    protected function setUp(): void
    {
        if (!\interface_exists(ProfileContributorInterface::class)) {
            static::markTestSkipped('ucp-php-sdk/core is not installed');
        }

        $this->paymentMethodUtil = $this->createMock(PaymentMethodUtil::class);
        $this->settingsValidationService = $this->createMock(SettingsValidationServiceInterface::class);

        $wallet = new RedirectPaymentHandler(self::WALLET_ID, PayPalPaymentHandler::class, $this->paymentMethodUtil);
        $ideal = new RedirectPaymentHandler(self::IDEAL_ID, self::IDEAL_HANDLER_IDENTIFIER, $this->paymentMethodUtil);

        $this->contributor = new PaymentHandlerProfileContributor([$wallet, $ideal], $this->settingsValidationService);

        $requestContext = new RequestContext('shop.example');
        $this->profile = new PlatformProfile(
            version: '2026-08-25',
            services: [],
            capabilities: [],
            paymentHandlers: [
                self::WALLET_ID => [$wallet->describe($requestContext)],
                self::IDEAL_ID => [$ideal->describe($requestContext)],
                self::FOREIGN_ID => [new PaymentHandlerDescriptor(self::FOREIGN_ID, self::FOREIGN_ID, '2026-08-25', 'https://shop.example/spec', 'https://shop.example/config.json', ['https://shop.example/instrument.json'])],
            ],
        );
    }

    public function testKeepsHandlersOfActivePaymentMethods(): void
    {
        $this->paymentMethodUtil->method('getActivePaymentMethodId')->willReturn(self::PAYMENT_METHOD_ID);

        $profile = $this->contributor->contribute($this->profile, $this->createInput(self::SALES_CHANNEL_ID));

        static::assertSame([self::WALLET_ID, self::IDEAL_ID, self::FOREIGN_ID], \array_keys($profile->paymentHandlers));
    }

    public function testDropsHandlersWithoutActivePaymentMethod(): void
    {
        $this->paymentMethodUtil->method('getActivePaymentMethodId')->willReturnMap([
            [PayPalPaymentHandler::class, self::SALES_CHANNEL_ID, self::PAYMENT_METHOD_ID],
            [self::IDEAL_HANDLER_IDENTIFIER, self::SALES_CHANNEL_ID, null],
        ]);

        $profile = $this->contributor->contribute($this->profile, $this->createInput(self::SALES_CHANNEL_ID));

        static::assertSame([self::WALLET_ID, self::FOREIGN_ID], \array_keys($profile->paymentHandlers));
        static::assertSame($this->profile->version, $profile->version);
    }

    public function testDropsAllHandlersWithInvalidSettings(): void
    {
        $this->paymentMethodUtil->method('getActivePaymentMethodId')->willReturn(self::PAYMENT_METHOD_ID);
        $this->settingsValidationService
            ->expects($this->once())
            ->method('validate')
            ->with(self::SALES_CHANNEL_ID)
            ->willThrowException(new PayPalSettingsInvalidException('clientId'));

        $profile = $this->contributor->contribute($this->profile, $this->createInput(self::SALES_CHANNEL_ID));

        static::assertSame([self::FOREIGN_ID], \array_keys($profile->paymentHandlers));
    }

    public function testDropsAllHandlersWithoutSalesChannel(): void
    {
        $this->paymentMethodUtil->expects($this->never())->method('getActivePaymentMethodId');

        $profile = $this->contributor->contribute($this->profile, $this->createInput(null));

        static::assertSame([self::FOREIGN_ID], \array_keys($profile->paymentHandlers));
    }

    private function createInput(?string $salesChannelId): ProfileBuildInput
    {
        return new ProfileBuildInput(
            version: '2026-08-25',
            baseUri: 'https://shop.example',
            tenantIdentifier: $salesChannelId,
        );
    }
}
