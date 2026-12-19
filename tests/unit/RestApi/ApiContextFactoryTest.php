<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Unit\RestApi;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Test\TestDefaults;
use Shopware\PayPalSDK\Context\CredentialsOAuthContext;
use Swag\PayPal\RestApi\ApiContextFactory;
use Swag\PayPal\RestApi\PartnerAttributionId;
use Swag\PayPal\Setting\Exception\PayPalSettingsInvalidException;
use Swag\PayPal\Setting\Service\CredentialsUtil;
use Swag\PayPal\Setting\Service\SettingsValidationService;
use Swag\PayPal\Setting\Settings;
use Swag\PayPal\Test\Unit\Mock\Setting\Service\SystemConfigServiceMock;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(ApiContextFactory::class)]
class ApiContextFactoryTest extends TestCase
{
    public function testUsesLiveCredentials(): void
    {
        $context = $this->createFactory(SystemConfigServiceMock::createWithCredentials([Settings::MERCHANT_PAYER_ID => null]))
            ->getApiContext(TestDefaults::SALES_CHANNEL, PartnerAttributionId::SMART_PAYMENT_BUTTONS);

        static::assertFalse($context->isSandbox());
        static::assertSame(
            (new CredentialsOAuthContext('TestClientId', 'TestClientSecret'))->getHeaders(),
            $context->getOAuthContext()->getHeaders(),
        );
        static::assertSame(PartnerAttributionId::SMART_PAYMENT_BUTTONS, $context->getHeader('PayPal-Partner-Attribution-Id'));
    }

    public function testUsesSandboxCredentials(): void
    {
        $context = $this->createFactory(SystemConfigServiceMock::createWithoutCredentials([
            Settings::SANDBOX => true,
            Settings::CLIENT_ID_SANDBOX => 'SandboxClientId',
            Settings::CLIENT_SECRET_SANDBOX => 'SandboxClientSecret',
        ]))->getApiContext(TestDefaults::SALES_CHANNEL);

        static::assertTrue($context->isSandbox());
        static::assertSame(
            (new CredentialsOAuthContext('SandboxClientId', 'SandboxClientSecret'))->getHeaders(),
            $context->getOAuthContext()->getHeaders(),
        );
        static::assertSame(PartnerAttributionId::PAYPAL_CLASSIC, $context->getHeader('PayPal-Partner-Attribution-Id'));
    }

    public function testOnboardedMerchantsAlwaysUsePpcpAttribution(): void
    {
        $context = $this->createFactory(SystemConfigServiceMock::createWithCredentials())
            ->getApiContext(TestDefaults::SALES_CHANNEL, PartnerAttributionId::SMART_PAYMENT_BUTTONS);

        static::assertSame(PartnerAttributionId::PAYPAL_PPCP, $context->getHeader('PayPal-Partner-Attribution-Id'));
    }

    public function testThrowsWithoutCredentials(): void
    {
        $this->expectException(PayPalSettingsInvalidException::class);

        $this->createFactory(SystemConfigServiceMock::createWithoutCredentials())->getApiContext(TestDefaults::SALES_CHANNEL);
    }

    private function createFactory(SystemConfigServiceMock $systemConfigService): ApiContextFactory
    {
        return new ApiContextFactory(
            new SettingsValidationService($systemConfigService, new NullLogger()),
            $systemConfigService,
            new CredentialsUtil($systemConfigService),
        );
    }
}
