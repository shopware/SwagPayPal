<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Unit\Storefront\Controller;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\Test\Generator;
use Shopware\Core\Test\Stub\SystemConfigService\StaticSystemConfigService;
use Shopware\Core\Test\TestDefaults;
use Swag\PayPal\Checkout\TestMode\TestModeScope;
use Swag\PayPal\RestApi\PartnerAttributionId;
use Swag\PayPal\Setting\Service\CredentialsUtil;
use Swag\PayPal\Setting\Service\SettingsValidationService;
use Swag\PayPal\Setting\Settings;
use Swag\PayPal\Storefront\Controller\ScriptConfigController;
use Swag\PayPal\Storefront\Data\Service\ScriptConfigService;
use Symfony\Component\Routing\RouterInterface;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(ScriptConfigController::class)]
class ScriptConfigControllerTest extends TestCase
{
    private const LIVE_ACCOUNT = [
        Settings::CLIENT_ID => 'live-client-id',
        Settings::CLIENT_SECRET => 'live-client-secret',
        Settings::MERCHANT_PAYER_ID => 'live-merchant-id',
        Settings::SANDBOX => false,
    ];

    private const SANDBOX_ACCOUNT = [
        Settings::CLIENT_ID_SANDBOX => 'sandbox-client-id',
        Settings::CLIENT_SECRET_SANDBOX => 'sandbox-client-secret',
        Settings::MERCHANT_PAYER_ID_SANDBOX => 'sandbox-merchant-id',
    ];

    public function testTestSessionGetsTheSandboxAccount(): void
    {
        $config = $this->getConfig([...self::LIVE_ACCOUNT, ...self::SANDBOX_ACCOUNT], testSession: true);

        static::assertSame([
            'available' => true,
            'clientId' => 'sandbox-client-id',
            'environment' => 'sandbox',
            'merchantPayerId' => 'sandbox-merchant-id',
            'partnerAttributionId' => PartnerAttributionId::PAYPAL_PPCP,
        ], $config);
    }

    public function testTestSessionWithoutSandboxAccountHasNoPayPal(): void
    {
        static::assertSame(['available' => false], $this->getConfig(self::LIVE_ACCOUNT, testSession: true));
    }

    public function testOtherSessionsGetTheConfiguredAccount(): void
    {
        $config = $this->getConfig([...self::LIVE_ACCOUNT, ...self::SANDBOX_ACCOUNT], testSession: false);

        static::assertSame('live-client-id', $config['clientId'] ?? null);
        static::assertSame('production', $config['environment'] ?? null);
    }

    /**
     * @param array<string, mixed> $settings
     *
     * @return array<string, mixed>
     */
    private function getConfig(array $settings, bool $testSession): array
    {
        $testModeScope = new TestModeScope();
        // keyed by the sales channel, as core 6.7.0.0's stub has no fallback to the default scope
        $systemConfigService = new StaticSystemConfigService([TestDefaults::SALES_CHANNEL => $settings]);

        $controller = new ScriptConfigController(
            $testModeScope,
            new SettingsValidationService($systemConfigService, new NullLogger(), $testModeScope),
            new ScriptConfigService(new CredentialsUtil($systemConfigService, $testModeScope), static::createStub(RouterInterface::class), $testModeScope),
        );

        $content = $controller->scriptConfig($this->createContext($testSession))->getContent();
        static::assertIsString($content);

        $config = \json_decode($content, true, flags: \JSON_THROW_ON_ERROR);
        static::assertIsArray($config);

        return $config;
    }

    private function createContext(bool $testSession): SalesChannelContext
    {
        $context = Generator::generateSalesChannelContext();
        if ($testSession) {
            $context->addState(TestModeScope::CONTEXT_STATE);
        }

        return $context;
    }
}
