<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Webhook\Registration;

use Psr\Log\LoggerInterface;
use Shopware\Core\Framework\Api\Context\SystemSource;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\NotFilter;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\System\SystemConfig\SystemConfigCollection;
use Shopware\Core\System\SystemConfig\SystemConfigEntity;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Swag\PayPal\Checkout\TestMode\TestModeScope;
use Swag\PayPal\Setting\Service\SettingsValidationServiceInterface;
use Swag\PayPal\Setting\Settings;
use Swag\PayPal\Util\Log\Log;
use Swag\PayPal\Util\Log\LogCode;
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
     * @var EntityRepository<SystemConfigCollection>
     */
    private EntityRepository $systemConfigRepository;

    /**
     * @internal
     *
     * @param EntityRepository<SystemConfigCollection> $systemConfigRepository
     */
    public function __construct(
        LoggerInterface $logger,
        WebhookServiceInterface $webhookService,
        SystemConfigService $systemConfigService,
        SettingsValidationServiceInterface $settingsValidationService,
        EntityRepository $systemConfigRepository,
        private readonly WebhookServiceInterface $sandboxWebhookService,
        private readonly TestModeScope $testModeScope,
    ) {
        $this->logger = $logger;
        $this->webhookService = $webhookService;
        $this->systemConfigService = $systemConfigService;
        $this->settingsValidationService = $settingsValidationService;
        $this->systemConfigRepository = $systemConfigRepository;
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
            if (!$isLocalEnvironment && !$this->configHasChangedSettings($newSettings, $oldActualSettings, $salesChannelId)) {
                // No writing of new credentials in this Sales Channel
                continue;
            }

            // since credentials will be changed: try to deregister with old credentials
            $this->deregister($salesChannelId, $errors);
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
        $processesRoot = false;

        foreach ($salesChannelIds as $salesChannelId) {
            if (!$salesChannelId || $salesChannelId === 'null') {
                $salesChannelId = null;
                $processesRoot = true;
            }

            \array_push($errors, ...$this->checkSandboxWebhook($salesChannelId));

            if (\array_filter($this->fetchSettings($salesChannelId)) === []) {
                // has no own valid configuration
                continue;
            }

            $this->registerIfConfigured($salesChannelId, $errors);
        }

        if ($processesRoot) {
            $this->registerSalesChannelsWithOwnWebhookSettings($errors);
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
     * An inherited sandbox webhook stays
     *
     * @return \Throwable[]
     */
    public function deregisterSandboxWebhook(?string $salesChannelId): array
    {
        $sandboxSettings = [...$this->fetchSettings($salesChannelId, true), Settings::SANDBOX => true];
        if ($this->settingsValidationService->checkForMissingSetting($sandboxSettings) !== null) {
            // PayPal only removes it with the credentials of its sandbox account
            return [];
        }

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

        // a sandbox sales channel's own webhook gets its events once registered in the sandbox; a local environment registers none
        if ($this->systemConfigService->getBool(Settings::IS_LOCAL_ENVIRONMENT, $salesChannelId)
            || $this->systemConfigService->getBool(Settings::SANDBOX, $salesChannelId)) {
            return false;
        }

        // a local root registers no webhook to share
        $ownWebhook = $salesChannelId === null || $this->systemConfigService->getBool(Settings::IS_LOCAL_ENVIRONMENT);
        foreach (self::SANDBOX_WEBHOOK_KEYS as $key) {
            $value = $this->systemConfigService->getString($key, $salesChannelId);
            if ($value === '') {
                return false;
            }

            $ownWebhook = $ownWebhook || $value !== $this->systemConfigService->getString($key);
        }

        // with the sandbox account of all sales channels, the events reach the webhook of all sales channels
        return $ownWebhook;
    }

    private function hasOwnSandboxWebhook(?string $salesChannelId): bool
    {
        $webhookId = $this->systemConfigService->getString(Settings::WEBHOOK_ID_SANDBOX, $salesChannelId);

        return $webhookId !== '' && ($salesChannelId === null || $webhookId !== $this->systemConfigService->getString(Settings::WEBHOOK_ID_SANDBOX));
    }

    /**
     * Their webhook belongs to the root's credentials or URL source, but they have no own setting that triggers the check.
     *
     * @param \Throwable[] $errors
     */
    private function registerSalesChannelsWithOwnWebhookSettings(array &$errors): void
    {
        foreach ($this->findSalesChannelsWithOwnWebhookSettings(Settings::WEBHOOK_ID) as $salesChannelId) {
            $this->registerIfConfigured($salesChannelId, $errors);
        }

        foreach ($this->findSalesChannelsWithOwnWebhookSettings(Settings::WEBHOOK_ID_SANDBOX) as $salesChannelId) {
            \array_push($errors, ...$this->checkSandboxWebhook($salesChannelId));
        }
    }

    /**
     * @param \Throwable[] $errors
     */
    private function registerIfConfigured(?string $salesChannelId, array &$errors): void
    {
        if ($this->systemConfigService->get(Settings::IS_LOCAL_ENVIRONMENT, $salesChannelId)) {
            return;
        }

        if ($this->settingsValidationService->checkForMissingSetting($this->fetchSettings($salesChannelId, true)) !== null) {
            // this sales channel has no valid setting
            return;
        }

        $this->register($salesChannelId, $errors);
    }

    /**
     * @param \Throwable[] $errors
     */
    private function deregister(?string $salesChannelId, array &$errors): void
    {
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

    /**
     * @param \Throwable[] $errors
     */
    private function register(?string $salesChannelId, array &$errors): void
    {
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

    /**
     * @return list<string>
     */
    private function findSalesChannelsWithOwnWebhookSettings(string $webhookIdKey): array
    {
        $criteria = (new Criteria())->addFilter(
            new EqualsFilter('configurationKey', $webhookIdKey),
            new NotFilter(NotFilter::CONNECTION_AND, [new EqualsFilter('salesChannelId', null)]),
        );

        $configs = $this->systemConfigRepository->search($criteria, new Context(new SystemSource()))->getEntities();

        $rootWebhookId = $this->systemConfigService->getString($webhookIdKey);

        return \array_values($configs->fmap(static function (SystemConfigEntity $config) use ($rootWebhookId): ?string {
            $value = $config->getConfigurationValue();

            return \is_string($value) && $value !== '' && $value !== $rootWebhookId ? $config->getSalesChannelId() : null;
        }));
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

    private function configHasChangedSettings(array $newSettings, array $oldSettings, ?string $salesChannelId): bool
    {
        $newSettings = $this->filterSettings($newSettings);
        foreach ($newSettings as $key => $value) {
            if ($value === null && $salesChannelId !== null) {
                // inherited
                $newSettings[$key] = $this->systemConfigService->get($key);
            }
        }

        $changedSettings = \array_diff_assoc($newSettings, $oldSettings);

        // the webhook belongs to the configured environment's credentials, the other environment's don't affect it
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
