<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Unit\Setting\Service;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Test\TestDefaults;
use Swag\PayPal\Checkout\TestMode\TestModeScope;
use Swag\PayPal\Setting\Service\CredentialsUtil;
use Swag\PayPal\Setting\Settings;
use Swag\PayPal\Test\Unit\Mock\Setting\Service\SystemConfigServiceMock;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(CredentialsUtil::class)]
class CredentialsUtilTest extends TestCase
{
    private SystemConfigServiceMock $systemConfig;

    private TestModeScope $testModeScope;

    private CredentialsUtil $credentialsUtil;

    protected function setUp(): void
    {
        $this->systemConfig = SystemConfigServiceMock::createWithoutCredentials();
        $this->systemConfig->set(Settings::CLIENT_ID, 'liveClientId');
        $this->systemConfig->set(Settings::MERCHANT_PAYER_ID, 'liveMerchantId');
        $this->systemConfig->set(Settings::CLIENT_ID_SANDBOX, 'sandboxClientId');
        $this->systemConfig->set(Settings::MERCHANT_PAYER_ID_SANDBOX, 'sandboxMerchantId');

        $this->testModeScope = new TestModeScope();
        $this->credentialsUtil = new CredentialsUtil($this->systemConfig, $this->testModeScope);
    }

    public function testLiveSetting(): void
    {
        static::assertFalse($this->credentialsUtil->isSandbox(TestDefaults::SALES_CHANNEL));
        static::assertSame('liveClientId', $this->credentialsUtil->getClientId(TestDefaults::SALES_CHANNEL));
        static::assertSame('liveMerchantId', $this->credentialsUtil->getMerchantPayerId(TestDefaults::SALES_CHANNEL));
    }

    public function testTestModeUsesTheSandboxOfALiveSalesChannel(): void
    {
        [$sandbox, $clientId, $merchantId] = $this->testModeScope->run(true, fn () => [
            $this->credentialsUtil->isSandbox(TestDefaults::SALES_CHANNEL),
            $this->credentialsUtil->getClientId(TestDefaults::SALES_CHANNEL),
            $this->credentialsUtil->getMerchantPayerId(TestDefaults::SALES_CHANNEL),
        ]);

        static::assertTrue($sandbox);
        static::assertSame('sandboxClientId', $clientId);
        static::assertSame('sandboxMerchantId', $merchantId);
    }

    public function testNoTestModeKeepsTheSandboxSetting(): void
    {
        $this->systemConfig->set(Settings::SANDBOX, true);

        static::assertTrue($this->testModeScope->run(false, fn () => $this->credentialsUtil->isSandbox(TestDefaults::SALES_CHANNEL)));
    }

    public function testWithoutScopeServiceTheSettingDecides(): void
    {
        $credentialsUtil = new CredentialsUtil($this->systemConfig, new TestModeScope());

        static::assertFalse($credentialsUtil->isSandbox(TestDefaults::SALES_CHANNEL));
        static::assertFalse($this->testModeScope->run(true, static fn () => $credentialsUtil->isSandbox(TestDefaults::SALES_CHANNEL)));
    }
}
