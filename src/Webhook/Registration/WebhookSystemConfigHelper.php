<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Webhook\Registration;

use Psr\Log\LoggerInterface;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Swag\PayPal\Checkout\TestMode\TestModeScope;
use Swag\PayPal\Setting\Service\SettingsValidationServiceInterface;
use Swag\PayPal\Setting\Settings;
use Swag\PayPal\Util\Log\Log;
use Swag\PayPal\Util\Log\LogCode;
use Swag\PayPal\Webhook\SandboxWebhookService;
use Swag\PayPal\Webhook\WebhookServiceInterface;

#[Package('checkout')]
class WebhookSystemConfigHelper
{
    private const WEBHOOK_KEYS = [
        Settings::CLIENT_ID,
        Settings::CLIENT_SECRET,
        Settings::CLIENT_ID_SANDBOX,
        Settings::CLIENT_SECRET_SANDBOX,
        Settings::SANDBOX,
    ];

    private const SANDBOX_WEBHOOK_KEYS = [
        Settings::CLIENT_ID_SANDBOX,
        Settings::CLIENT_SECRET_SANDBOX,
    ];

    private LoggerInterface $logger;

    private WebhookServiceInterface $webhookService;

    private SystemConfigService $systemConfigService;

    private SettingsValidationServiceInterface $settingsValidationService;

    /**
     * @internal
     */
    public function __construct(
        LoggerInterface $logger,
        WebhookServiceInterface $webhookService,
        SystemConfigService $systemConfigService,
        SettingsValidationServiceInterface $settingsValidationService,
        private readonly SandboxWebhookService $sandboxWebhookService,
        private readonly TestModeScope $testModeScope,
    ) {
        $this->logger = $logger;
        $this->webhookService = $webhookService;
        $this->systemConfigService = $systemConfigService;
        $this->settingsValidationService = $settingsValidationService;
    }

    /**
     * @param array<string, array<string, mixed>> $newData
     *
     * @return \Throwable[]
     */
    public function checkWebhookBefore(array $newData): array
    {
        $errors = [];

        foreach ($newData as $salesChannelId => $newSettings) {
            if (!$salesChannelId || $salesChannelId === 'null') {
                $salesChannelId = null;
            }

            \array_push($errors, ...$this->checkSandboxWebhookBefore($salesChannelId, $newSettings));

            $oldDistinctSettings = $this->fetchSettings($salesChannelId);
            if ($oldDistinctSettings === []) {
                // Sales Channel previously had no own configuration
                continue;
            }

            $oldActualSettings = $this->fetchSettings($salesChannelId, true);
            if ($this->settingsValidationService->checkForMissingSetting($oldActualSettings) !== null) {
                // this sales channel has no valid setting
                continue;
            }

            $isLocalEnvironment = $newSettings[Settings::IS_LOCAL_ENVIRONMENT] ?? $this->systemConfigService->getBool(Settings::IS_LOCAL_ENVIRONMENT, $salesChannelId);
            if (!$isLocalEnvironment && !$this->configHasChangedSettings($newSettings, $oldActualSettings)) {
                // No writing of new credentials in this Sales Channel
                continue;
            }

            // since credentials will be changed: try to deregister with old credentials
            try {
                $this->webhookService->deregisterWebhook($salesChannelId);
            } catch (\Throwable $e) {
                $errors[] = $e;
                $webhookId = $this->systemConfigService->getString(Settings::WEBHOOK_ID, $salesChannelId);
                $this->logger->warning('Could not remove the PayPal webhook, it stays registered at PayPal', Log::context(
                    code: LogCode::WEBHOOK_DEREGISTRATION_FAILED,
                    salesChannelId: $salesChannelId,
                    webhookId: $webhookId,
                    exception: $e,
                ));
            }
        }

        return $errors;
    }

    /**
     * @param array<?string> $salesChannelIds
     *
     * @return \Throwable[]
     */
    public function checkWebhookAfter(array $salesChannelIds): array
    {
        $errors = [];

        foreach ($salesChannelIds as $salesChannelId) {
            if (!$salesChannelId || $salesChannelId === 'null') {
                $salesChannelId = null;
            }

            \array_push($errors, ...$this->checkSandboxWebhook($salesChannelId));

            if ($this->systemConfigService->get(Settings::IS_LOCAL_ENVIRONMENT, $salesChannelId)) {
                continue;
            }

            $newSettings = $this->fetchSettings($salesChannelId);
            if (\array_filter($newSettings) === []) {
                // has no own valid configuration
                continue;
            }

            $newSettings[Settings::SANDBOX] = $this->systemConfigService->get(Settings::SANDBOX, $salesChannelId);
            if ($this->settingsValidationService->checkForMissingSetting($newSettings) !== null) {
                // this sales channel has no valid setting
                continue;
            }

            try {
                $this->webhookService->registerWebhook($salesChannelId);
            } catch (\Throwable $e) {
                $errors[] = $e;
                $this->logger->error('Could not register the PayPal webhook, payment status changes only arrive through the status sync', Log::context(
                    code: LogCode::WEBHOOK_REGISTRATION_FAILED,
                    salesChannelId: $salesChannelId,
                    exception: $e,
                ));
            }
        }

        return $errors;
    }

    /**
     * @param array<string, mixed> $config
     */
    public function needsCheck(array $config): bool
    {
        return $this->filterSettings($config) !== [];
    }

    /**
     * Registers the sandbox webhook a sales channel needs for its test orders, or removes the one it no longer needs
     *
     * @return \Throwable[]
     */
    public function checkSandboxWebhook(?string $salesChannelId): array
    {
        if (!$this->needsSandboxWebhook($salesChannelId)) {
            return $this->hasOwnSandboxWebhook($salesChannelId) ? $this->deregisterSandboxWebhook($salesChannelId) : [];
        }

        try {
            $this->sandboxWebhookService->registerWebhook($salesChannelId);
        } catch (\Throwable $e) {
            $this->logger->error('Could not register the PayPal sandbox webhook, test orders only get their payment status through the status sync', Log::context(
                code: LogCode::WEBHOOK_REGISTRATION_FAILED,
                salesChannelId: $salesChannelId,
                sandbox: true,
                exception: $e,
            ));

            return [$e];
        }

        return [];
    }

    /**
     * Removes the sandbox webhook of the sales channel, an inherited one stays
     *
     * @return \Throwable[]
     */
    public function deregisterSandboxWebhook(?string $salesChannelId): array
    {
        try {
            $this->sandboxWebhookService->deregisterWebhook($salesChannelId);
        } catch (\Throwable $e) {
            $this->logger->warning('Could not remove the PayPal sandbox webhook, it stays registered at PayPal', Log::context(
                code: LogCode::WEBHOOK_DEREGISTRATION_FAILED,
                salesChannelId: $salesChannelId,
                webhookId: $this->systemConfigService->getString(Settings::WEBHOOK_ID_SANDBOX, $salesChannelId),
                sandbox: true,
                exception: $e,
            ));

            return [$e];
        }

        return [];
    }

    /**
     * The sandbox webhook belongs to the sandbox account: remove it with the credentials it was created with
     *
     * @param array<string, mixed> $newSettings
     *
     * @return \Throwable[]
     */
    private function checkSandboxWebhookBefore(?string $salesChannelId, array $newSettings): array
    {
        if (!$this->hasOwnSandboxWebhook($salesChannelId)) {
            return [];
        }

        $changed = false;
        foreach (self::SANDBOX_WEBHOOK_KEYS as $key) {
            if (!\array_key_exists($key, $newSettings)) {
                continue;
            }

            // the Administration sends null for inherited values
            $newValue = $newSettings[$key] ?? ($salesChannelId === null ? null : $this->systemConfigService->get($key));
            $changed = $changed || $newValue !== $this->systemConfigService->get($key, $salesChannelId);
        }

        return $changed ? $this->deregisterSandboxWebhook($salesChannelId) : [];
    }

    /**
     * Test orders of a live sales channel are paid with its sandbox account, whose events only reach a webhook of that account
     */
    private function needsSandboxWebhook(?string $salesChannelId): bool
    {
        if (!$this->testModeScope->supportsTestOrders()) {
            return false;
        }

        // a sales channel set to sandbox pays every order with the sandbox account, whose events reach its own webhook
        // once that is registered for the sandbox account; a local development environment registers no webhooks
        if ($this->systemConfigService->getBool(Settings::IS_LOCAL_ENVIRONMENT, $salesChannelId)
            || $this->systemConfigService->getBool(Settings::SANDBOX, $salesChannelId)) {
            return false;
        }

        $ownCredentials = $salesChannelId === null;
        foreach (self::SANDBOX_WEBHOOK_KEYS as $key) {
            $value = $this->systemConfigService->getString($key, $salesChannelId);
            if ($value === '') {
                return false;
            }

            $ownCredentials = $ownCredentials || $value !== $this->systemConfigService->getString($key);
        }

        // with the sandbox account of all sales channels, the events reach the webhook of all sales channels
        return $ownCredentials;
    }

    private function hasOwnSandboxWebhook(?string $salesChannelId): bool
    {
        $webhookId = $this->systemConfigService->getString(Settings::WEBHOOK_ID_SANDBOX, $salesChannelId);

        return $webhookId !== '' && ($salesChannelId === null || $webhookId !== $this->systemConfigService->getString(Settings::WEBHOOK_ID_SANDBOX));
    }

    private function fetchSettings(?string $salesChannelId, bool $inherit = false): array
    {
        $settings = [];
        foreach (self::WEBHOOK_KEYS as $key) {
            $value = $this->systemConfigService->get($key, $salesChannelId);

            if (!$inherit && $salesChannelId !== null && $value === $this->systemConfigService->get($key)) {
                continue;
            }

            $settings[$key] = $value;
        }

        return $settings;
    }

    private function configHasChangedSettings(array $newSettings, array $oldSettings): bool
    {
        $changedSettings = \array_diff_assoc($this->filterSettings($newSettings), $oldSettings);

        // the webhook belongs to the credentials of the configured environment, e.g. sandbox credentials for test orders of a live sales channel do not affect it
        $sandbox = (bool) ($newSettings[Settings::SANDBOX] ?? $oldSettings[Settings::SANDBOX] ?? false);
        $otherCredentials = $sandbox ? Settings::LIVE_CREDENTIAL_KEYS : Settings::SANDBOX_CREDENTIAL_KEYS;

        return \array_diff_key($changedSettings, \array_flip($otherCredentials)) !== [];
    }

    /**
     * @param array<string, mixed> $kvs
     */
    private function filterSettings(array $kvs): array
    {
        return \array_filter($kvs, static function (string $key) {
            return \in_array($key, self::WEBHOOK_KEYS, true);
        }, \ARRAY_FILTER_USE_KEY);
    }
}
