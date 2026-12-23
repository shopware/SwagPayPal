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

    protected function setUp(): void
    {
        if (!\interface_exists(ProfileContributorInterface::class)) {
            static::markTestSkipped('ucp-php-sdk/core is not installed');
        }
    }

    public function testKeepsHandlersOfActivePaymentMethods(): void
    {
        $paymentMethodUtil = static::createStub(PaymentMethodUtil::class);
        $paymentMethodUtil->method('getActivePaymentMethodId')->willReturn(self::PAYMENT_METHOD_ID);

        $profile = $this->createContributor($paymentMethodUtil, static::createStub(SettingsValidationServiceInterface::class))
            ->contribute($this->createProfile(), $this->createInput(self::SALES_CHANNEL_ID));

        static::assertSame([self::WALLET_ID, self::IDEAL_ID, self::FOREIGN_ID], \array_keys($profile->paymentHandlers));
    }

    public function testDropsHandlersWithoutActivePaymentMethod(): void
    {
        $paymentMethodUtil = static::createStub(PaymentMethodUtil::class);
        $paymentMethodUtil->method('getActivePaymentMethodId')->willReturnMap([
            [PayPalPaymentHandler::class, self::SALES_CHANNEL_ID, self::PAYMENT_METHOD_ID],
            [self::IDEAL_HANDLER_IDENTIFIER, self::SALES_CHANNEL_ID, null],
        ]);
        $originalProfile = $this->createProfile();

        $profile = $this->createContributor($paymentMethodUtil, static::createStub(SettingsValidationServiceInterface::class))
            ->contribute($originalProfile, $this->createInput(self::SALES_CHANNEL_ID));

        static::assertSame([self::WALLET_ID, self::FOREIGN_ID], \array_keys($profile->paymentHandlers));
        static::assertSame($originalProfile->version, $profile->version);
    }

    public function testDropsAllOwnHandlersWithInvalidSettings(): void
    {
        $paymentMethodUtil = static::createStub(PaymentMethodUtil::class);
        $paymentMethodUtil->method('getActivePaymentMethodId')->willReturn(self::PAYMENT_METHOD_ID);
        $settingsValidationService = $this->createMock(SettingsValidationServiceInterface::class);
        $settingsValidationService
            ->expects($this->once())
            ->method('validate')
            ->with(self::SALES_CHANNEL_ID)
            ->willThrowException(new PayPalSettingsInvalidException('clientId'));

        $profile = $this->createContributor($paymentMethodUtil, $settingsValidationService)
            ->contribute($this->createProfile(), $this->createInput(self::SALES_CHANNEL_ID));

        static::assertSame([self::FOREIGN_ID], \array_keys($profile->paymentHandlers));
    }

    public function testDropsAllOwnHandlersWithoutSalesChannel(): void
    {
        $paymentMethodUtil = $this->createMock(PaymentMethodUtil::class);
        $paymentMethodUtil->expects($this->never())->method('getActivePaymentMethodId');

        $profile = $this->createContributor($paymentMethodUtil, static::createStub(SettingsValidationServiceInterface::class))
            ->contribute($this->createProfile(), $this->createInput(null));

        static::assertSame([self::FOREIGN_ID], \array_keys($profile->paymentHandlers));
    }

    private function createContributor(
        PaymentMethodUtil $paymentMethodUtil,
        SettingsValidationServiceInterface $settingsValidationService,
    ): PaymentHandlerProfileContributor {
        return new PaymentHandlerProfileContributor(
            [
                new RedirectPaymentHandler(self::WALLET_ID, PayPalPaymentHandler::class, $paymentMethodUtil),
                new RedirectPaymentHandler(self::IDEAL_ID, self::IDEAL_HANDLER_IDENTIFIER, $paymentMethodUtil),
            ],
            $settingsValidationService,
        );
    }

    private function createProfile(): PlatformProfile
    {
        $requestContext = new RequestContext('shop.example');
        $paymentMethodUtil = static::createStub(PaymentMethodUtil::class);

        return new PlatformProfile(
            version: '2026-08-25',
            services: [],
            capabilities: [],
            paymentHandlers: [
                self::WALLET_ID => [(new RedirectPaymentHandler(self::WALLET_ID, PayPalPaymentHandler::class, $paymentMethodUtil))->describe($requestContext)],
                self::IDEAL_ID => [(new RedirectPaymentHandler(self::IDEAL_ID, self::IDEAL_HANDLER_IDENTIFIER, $paymentMethodUtil))->describe($requestContext)],
                self::FOREIGN_ID => [new PaymentHandlerDescriptor(self::FOREIGN_ID, self::FOREIGN_ID, '2026-08-25', 'https://shop.example/spec', 'https://shop.example/config.json', ['https://shop.example/instrument.json'])],
            ],
        );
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
