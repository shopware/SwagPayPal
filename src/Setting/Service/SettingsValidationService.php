<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Setting\Service;

use Psr\Log\LoggerInterface;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Swag\PayPal\Checkout\TestMode\TestModeScope;
use Swag\PayPal\Setting\Exception\PayPalSettingsInvalidException;
use Swag\PayPal\Setting\Settings;
use Swag\PayPal\Util\Log\Log;

#[Package('checkout')]
class SettingsValidationService implements SettingsValidationServiceInterface
{
    private SystemConfigService $systemConfigService;

    private LoggerInterface $logger;

    /**
     * @internal
     */
    public function __construct(
        SystemConfigService $systemConfigService,
        LoggerInterface $logger,
        private readonly TestModeScope $testModeScope,
    ) {
        $this->systemConfigService = $systemConfigService;
        $this->logger = $logger;
    }

    /**
     * Test orders and test sessions need complete sandbox credentials, whatever the sandbox setting says
     *
     * @throws PayPalSettingsInvalidException
     */
    public function validate(?string $salesChannelId = null): void
    {
        $testMode = $this->testModeScope->isActive();

        $settings = $this->fetchSettings($salesChannelId);
        // they are paid in the sandbox, so they need what a sales channel set to sandbox needs
        $settings[Settings::SANDBOX] = $settings[Settings::SANDBOX] || $testMode;

        $missingSetting = $this->checkForMissingSetting($settings);

        if ($missingSetting === null) {
            return;
        }

        $exception = new PayPalSettingsInvalidException($missingSetting);

        $this->logger->debug('PayPal settings are incomplete: {missingSetting} is missing', Log::context(
            salesChannelId: $salesChannelId,
            missingSetting: $missingSetting,
            testMode: $testMode,
            exception: $exception,
        ));

        throw $exception;
    }

    public function checkForMissingSetting(array $settings): ?string
    {
        $clientIdKey = $settings[Settings::SANDBOX] ? Settings::CLIENT_ID_SANDBOX : Settings::CLIENT_ID;
        if (($settings[$clientIdKey] ?? '') === '') {
            return $clientIdKey;
        }

        $clientSecretKey = $settings[Settings::SANDBOX] ? Settings::CLIENT_SECRET_SANDBOX : Settings::CLIENT_SECRET;
        if (($settings[$clientSecretKey] ?? '') === '') {
            return $clientSecretKey;
        }

        return null;
    }

    private function fetchSettings(?string $salesChannelId): array
    {
        return [
            Settings::CLIENT_ID => $this->systemConfigService->getString(Settings::CLIENT_ID, $salesChannelId),
            Settings::CLIENT_SECRET => $this->systemConfigService->getString(Settings::CLIENT_SECRET, $salesChannelId),
            Settings::CLIENT_ID_SANDBOX => $this->systemConfigService->getString(Settings::CLIENT_ID_SANDBOX, $salesChannelId),
            Settings::CLIENT_SECRET_SANDBOX => $this->systemConfigService->getString(Settings::CLIENT_SECRET_SANDBOX, $salesChannelId),
            Settings::SANDBOX => $this->systemConfigService->getBool(Settings::SANDBOX, $salesChannelId),
        ];
    }
}
