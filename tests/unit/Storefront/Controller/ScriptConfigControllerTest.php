<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Unit\Storefront\Controller;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Shopware\Core\Framework\Log\Package;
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

    /**
     * @param array<string, string> $sandboxAccount
     * @param array<string, string|bool> $expected
     */
    #[DataProvider('sessionProvider')]
    public function testScriptConfig(bool $isTestSession, array $sandboxAccount, array $expected): void
    {
        $context = Generator::generateSalesChannelContext();
        if ($isTestSession) {
            $context->addState(TestModeScope::CONTEXT_STATE);
        }

        $testModeScope = new TestModeScope();
        // keyed by the sales channel, as core 6.7.0.0's stub has no fallback to the default scope
        $systemConfigService = new StaticSystemConfigService([TestDefaults::SALES_CHANNEL => [...self::LIVE_ACCOUNT, ...$sandboxAccount]]);

        $response = (new ScriptConfigController(
            $testModeScope,
            new SettingsValidationService($systemConfigService, new NullLogger(), $testModeScope),
            new ScriptConfigService(new CredentialsUtil($systemConfigService, $testModeScope), static::createStub(RouterInterface::class), $testModeScope),
        ))->scriptConfig($context);

        static::assertSame($expected, \json_decode((string) $response->getContent(), true, flags: \JSON_THROW_ON_ERROR));
    }

    public static function sessionProvider(): \Generator
    {
        yield 'test session' => [true, self::SANDBOX_ACCOUNT, [
            'available' => true,
            'clientId' => 'sandbox-client-id',
            'environment' => 'sandbox',
            'merchantPayerId' => 'sandbox-merchant-id',
            'partnerAttributionId' => PartnerAttributionId::PAYPAL_PPCP,
        ]];
        yield 'test session without a sandbox account' => [true, [], ['available' => false]];
        yield 'other session' => [false, self::SANDBOX_ACCOUNT, [
            'available' => true,
            'clientId' => 'live-client-id',
            'environment' => 'production',
            'merchantPayerId' => 'live-merchant-id',
            'partnerAttributionId' => PartnerAttributionId::PAYPAL_PPCP,
        ]];
    }
}
