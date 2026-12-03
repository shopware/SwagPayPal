<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Setting\Service;

use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Test\TestDefaults;
use Swag\PayPal\Checkout\TestMode\TestModeScope;
use Swag\PayPal\Setting\Exception\PayPalSettingsInvalidException;
use Swag\PayPal\Setting\Service\SandboxCredentialsCheck;
use Swag\PayPal\Setting\Service\SettingsValidationService;
use Swag\PayPal\Setting\Settings;
use Swag\PayPal\Test\Mock\Setting\Service\SystemConfigServiceMock;

/**
 * @internal
 */
#[Package('checkout')]
class SettingsValidatorServiceTest extends TestCase
{
    public function testValidateWithValidLiveSettings(): void
    {
        $systemSettings = SystemConfigServiceMock::createWithoutCredentials();
        $systemSettings->set(Settings::CLIENT_ID, 'SomeClientId');
        $systemSettings->set(Settings::CLIENT_SECRET, 'SomeClientSecret');

        // If the settings are invalid, an exception gets thrown.
        // That means able to assert after this statement, everything is fine.
        $validationService = new SettingsValidationService($systemSettings, new NullLogger(), new TestModeScope(), new SandboxCredentialsCheck($systemSettings));
        $validationService->validate();
        $validationService->validate(TestDefaults::SALES_CHANNEL);
        static::expectNotToPerformAssertions();
    }

    public function testValidateWithValidLiveDistinctSettings(): void
    {
        $systemSettings = SystemConfigServiceMock::createWithoutCredentials();
        $systemSettings->set(Settings::CLIENT_ID, 'SomeClientId', TestDefaults::SALES_CHANNEL);
        $systemSettings->set(Settings::CLIENT_SECRET, 'SomeClientSecret', TestDefaults::SALES_CHANNEL);

        $validationService = new SettingsValidationService($systemSettings, new NullLogger(), new TestModeScope(), new SandboxCredentialsCheck($systemSettings));
        $validationService->validate(TestDefaults::SALES_CHANNEL);
        $this->expectException(PayPalSettingsInvalidException::class);
        $validationService->validate();
    }

    public function testValidateWithValidSandboxSettings(): void
    {
        $systemSettings = SystemConfigServiceMock::createWithoutCredentials();
        $systemSettings->set(Settings::CLIENT_ID_SANDBOX, 'SomeClientId');
        $systemSettings->set(Settings::CLIENT_SECRET_SANDBOX, 'SomeClientSecret');
        $systemSettings->set(Settings::SANDBOX, true);

        // If the settings are invalid, an exception gets thrown.
        // That means able to assert after this statement, everything is fine.
        $validationService = new SettingsValidationService($systemSettings, new NullLogger(), new TestModeScope(), new SandboxCredentialsCheck($systemSettings));
        $validationService->validate();
        $validationService->validate(TestDefaults::SALES_CHANNEL);
        static::expectNotToPerformAssertions();
    }

    public function testValidateWithValidSandboxSettingsButSandboxDisabled(): void
    {
        $systemSettings = SystemConfigServiceMock::createWithoutCredentials();
        $systemSettings->set(Settings::CLIENT_ID_SANDBOX, 'SomeClientId');
        $systemSettings->set(Settings::CLIENT_SECRET_SANDBOX, 'SomeClientSecret');
        $systemSettings->set(Settings::SANDBOX, false);

        $validationService = new SettingsValidationService($systemSettings, new NullLogger(), new TestModeScope(), new SandboxCredentialsCheck($systemSettings));
        $this->expectException(PayPalSettingsInvalidException::class);
        $validationService->validate();
    }

    public function testValidateWithValidLiveSettingsButSandboxEnabled(): void
    {
        $systemSettings = SystemConfigServiceMock::createWithoutCredentials();
        $systemSettings->set(Settings::CLIENT_ID, 'SomeClientId');
        $systemSettings->set(Settings::CLIENT_SECRET, 'SomeClientSecret');
        $systemSettings->set(Settings::SANDBOX, true);

        $validationService = new SettingsValidationService($systemSettings, new NullLogger(), new TestModeScope(), new SandboxCredentialsCheck($systemSettings));
        $this->expectException(PayPalSettingsInvalidException::class);
        $validationService->validate();
    }

    public function testValidateWithoutClientSecretThrowsException(): void
    {
        $systemSettings = SystemConfigServiceMock::createWithoutCredentials();
        $systemSettings->set(Settings::CLIENT_ID, 'SomeClientId');

        $validationService = new SettingsValidationService($systemSettings, new NullLogger(), new TestModeScope(), new SandboxCredentialsCheck($systemSettings));
        $this->expectException(PayPalSettingsInvalidException::class);
        $validationService->validate();
    }

    public function testValidateWithoutClientIdThrowsException(): void
    {
        $systemSettings = SystemConfigServiceMock::createWithoutCredentials();

        $validationService = new SettingsValidationService($systemSettings, new NullLogger(), new TestModeScope(), new SandboxCredentialsCheck($systemSettings));
        $this->expectException(PayPalSettingsInvalidException::class);
        $validationService->validate();
    }

    public function testValidateWithoutClientSecretSandboxThrowsException(): void
    {
        $systemSettings = SystemConfigServiceMock::createWithoutCredentials();
        $systemSettings->set(Settings::CLIENT_ID_SANDBOX, 'SomeClientId');
        $systemSettings->set(Settings::SANDBOX, true);

        $validationService = new SettingsValidationService($systemSettings, new NullLogger(), new TestModeScope(), new SandboxCredentialsCheck($systemSettings));
        $this->expectException(PayPalSettingsInvalidException::class);
        $validationService->validate();
    }

    public function testValidateWithoutClientIdSandboxThrowsException(): void
    {
        $systemSettings = SystemConfigServiceMock::createWithoutCredentials();
        $systemSettings->set(Settings::SANDBOX, true);

        $validationService = new SettingsValidationService($systemSettings, new NullLogger(), new TestModeScope(), new SandboxCredentialsCheck($systemSettings));
        $this->expectException(PayPalSettingsInvalidException::class);
        $validationService->validate();
    }

    public function testTestModeNeedsSandboxCredentialsOfALiveSalesChannel(): void
    {
        $systemSettings = SystemConfigServiceMock::createWithoutCredentials();
        $systemSettings->set(Settings::CLIENT_ID, 'SomeClientId');
        $systemSettings->set(Settings::CLIENT_SECRET, 'SomeClientSecret');
        $scope = new TestModeScope();

        $validationService = new SettingsValidationService($systemSettings, new NullLogger(), $scope, new SandboxCredentialsCheck($systemSettings));
        $validationService->validate();

        $this->expectExceptionObject(new PayPalSettingsInvalidException(Settings::CLIENT_ID_SANDBOX));
        $scope->run(true, static fn () => $validationService->validate());
    }

    public function testTestModeWithCompleteSandboxCredentials(): void
    {
        $systemSettings = SystemConfigServiceMock::createWithoutCredentials();
        // like a sales channel set to sandbox, test orders need no merchant ID
        $systemSettings->set(Settings::CLIENT_ID_SANDBOX, 'SomeClientId', TestDefaults::SALES_CHANNEL);
        $systemSettings->set(Settings::CLIENT_SECRET_SANDBOX, 'SomeClientSecret', TestDefaults::SALES_CHANNEL);
        $scope = new TestModeScope();

        $validationService = new SettingsValidationService($systemSettings, new NullLogger(), $scope, new SandboxCredentialsCheck($systemSettings));
        $scope->run(true, static fn () => $validationService->validate(TestDefaults::SALES_CHANNEL));

        $this->expectExceptionObject(new PayPalSettingsInvalidException(Settings::CLIENT_ID_SANDBOX));
        $scope->run(true, static fn () => $validationService->validate());
    }

    public function testTestModeAsksTheSandboxCredentialsCheck(): void
    {
        $systemSettings = SystemConfigServiceMock::createWithoutCredentials();
        $scope = new TestModeScope();
        $sandboxCredentialsCheck = $this->createMock(SandboxCredentialsCheck::class);
        $sandboxCredentialsCheck->expects($this->once())->method('getMissingSetting')->with(TestDefaults::SALES_CHANNEL)->willReturn(null);

        $validationService = new SettingsValidationService($systemSettings, new NullLogger(), $scope, $sandboxCredentialsCheck);
        $scope->run(true, static fn () => $validationService->validate(TestDefaults::SALES_CHANNEL));
    }
}
