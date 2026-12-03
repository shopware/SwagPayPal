<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\RestApi;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Test\TestDefaults;
use Shopware\PayPalSDK\Context\CredentialsOAuthContext;
use Swag\PayPal\Checkout\TestMode\TestModeException;
use Swag\PayPal\Checkout\TestMode\TestModeScope;
use Swag\PayPal\RestApi\ApiContextFactory;
use Swag\PayPal\Setting\Exception\PayPalSettingsInvalidException;
use Swag\PayPal\Setting\Service\CredentialsUtil;
use Swag\PayPal\Setting\Service\CredentialsUtilInterface;
use Swag\PayPal\Setting\Service\SandboxCredentialsCheck;
use Swag\PayPal\Setting\Service\SettingsValidationService;
use Swag\PayPal\Setting\Settings;
use Swag\PayPal\Test\Mock\Setting\Service\SystemConfigServiceMock;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(ApiContextFactory::class)]
class ApiContextFactoryTest extends TestCase
{
    private SystemConfigServiceMock $systemConfig;

    private TestModeScope $testModeScope;

    protected function setUp(): void
    {
        $this->systemConfig = SystemConfigServiceMock::createWithoutCredentials();
        $this->systemConfig->set(Settings::CLIENT_ID, 'liveClientId');
        $this->systemConfig->set(Settings::CLIENT_SECRET, 'liveClientSecret');
        $this->systemConfig->set(Settings::MERCHANT_PAYER_ID, 'liveMerchantId');
        $this->systemConfig->set(Settings::CLIENT_ID_SANDBOX, 'sandboxClientId');
        $this->systemConfig->set(Settings::CLIENT_SECRET_SANDBOX, 'sandboxClientSecret');
        $this->systemConfig->set(Settings::MERCHANT_PAYER_ID_SANDBOX, 'sandboxMerchantId');

        $this->testModeScope = new TestModeScope();
    }

    public function testLiveSalesChannel(): void
    {
        $apiContext = $this->createFactory()->getApiContext(TestDefaults::SALES_CHANNEL);

        static::assertFalse($apiContext->isSandbox());
        $oauthContext = $apiContext->getOAuthContext();
        static::assertInstanceOf(CredentialsOAuthContext::class, $oauthContext);
        static::assertSame('liveClientId', $oauthContext->getClientId());
    }

    public function testTestModeUsesTheSandboxCredentials(): void
    {
        $factory = $this->createFactory();
        $apiContext = $this->testModeScope->run(true, static fn () => $factory->getApiContext(TestDefaults::SALES_CHANNEL));

        static::assertTrue($apiContext->isSandbox());
        $oauthContext = $apiContext->getOAuthContext();
        static::assertInstanceOf(CredentialsOAuthContext::class, $oauthContext);
        static::assertSame('sandboxClientId', $oauthContext->getClientId());
    }

    public function testTestModeWithoutSandboxCredentialsFails(): void
    {
        $this->systemConfig->set(Settings::CLIENT_SECRET_SANDBOX, '');
        $factory = $this->createFactory();

        $this->expectException(PayPalSettingsInvalidException::class);
        $this->testModeScope->run(true, static fn () => $factory->getApiContext(TestDefaults::SALES_CHANNEL));
    }

    public function testTestModeRefusesALiveContextOfAReplacedCredentialsUtil(): void
    {
        $credentialsUtil = $this->createMock(CredentialsUtilInterface::class);
        $credentialsUtil->method('isSandbox')->willReturn(false);
        $factory = $this->createFactory($credentialsUtil);

        $this->expectExceptionObject(TestModeException::liveEnvironmentRefused(TestDefaults::SALES_CHANNEL));
        $this->testModeScope->run(true, static fn () => $factory->getApiContext(TestDefaults::SALES_CHANNEL));
    }

    private function createFactory(?CredentialsUtilInterface $credentialsUtil = null): ApiContextFactory
    {
        return new ApiContextFactory(
            new SettingsValidationService($this->systemConfig, new NullLogger(), $this->testModeScope, new SandboxCredentialsCheck($this->systemConfig)),
            $this->systemConfig,
            $credentialsUtil ?? new CredentialsUtil($this->systemConfig, $this->testModeScope),
            $this->testModeScope,
        );
    }
}
