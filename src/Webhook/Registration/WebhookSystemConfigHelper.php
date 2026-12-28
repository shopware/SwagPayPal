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
     * @deprecated tag:v11.0.0 - reason:new-optional-parameter - Parameter $urlSourceChanged will be added
     *
     * @param array<?string> $salesChannelIds
     *
     * @return \Throwable[]
     */
    public function checkWebhookAfter(array $salesChannelIds /* , bool $urlSourceChanged = false */): array
    {
        $urlSourceChanged = \func_num_args() > 1 && \func_get_arg(1) === true;
        $errors = [];
        $processesRoot = false;

        foreach ($salesChannelIds as $salesChannelId) {
            if (!$salesChannelId || $salesChannelId === 'null') {
                $salesChannelId = null;
                $processesRoot = true;
            }

            if (\array_filter($this->fetchSettings($salesChannelId)) === []) {
                // has no own valid configuration
                continue;
            }

            $this->registerIfConfigured($salesChannelId, $urlSourceChanged, $errors);
        }

        if ($processesRoot) {
            $this->registerSalesChannelsWithOwnWebhookSettings($urlSourceChanged, $errors);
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
     * Their webhook belongs to the root's credentials or URL source, but they have no own setting that triggers the check.
     *
     * @param \Throwable[] $errors
     */
    private function registerSalesChannelsWithOwnWebhookSettings(bool $urlSourceChanged, array &$errors): void
    {
        foreach ($this->findSalesChannelsWithOwnWebhookSettings() as $salesChannelId) {
            $this->registerIfConfigured($salesChannelId, $urlSourceChanged, $errors);
        }
    }

    /**
     * @param \Throwable[] $errors
     */
    private function registerIfConfigured(?string $salesChannelId, bool $urlSourceChanged, array &$errors): void
    {
        if ($this->systemConfigService->get(Settings::IS_LOCAL_ENVIRONMENT, $salesChannelId)) {
            return;
        }

        if ($this->settingsValidationService->checkForMissingSetting($this->fetchSettings($salesChannelId, true)) !== null) {
            // this sales channel has no valid setting
            return;
        }

        $this->register($salesChannelId, $urlSourceChanged, $errors);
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
    private function register(?string $salesChannelId, bool $urlSourceChanged, array &$errors): void
    {
        try {
            // in a copy of the shop, an existing webhook belongs to the original
            if ($urlSourceChanged || $this->webhookService->getStatus($salesChannelId) === WebhookRegistrationStatus::Missing->value) {
                $this->webhookService->registerWebhook($salesChannelId);
            }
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
    private function findSalesChannelsWithOwnWebhookSettings(): array
    {
        $criteria = (new Criteria())->addFilter(
            new EqualsFilter('configurationKey', Settings::WEBHOOK_ID),
            new NotFilter(NotFilter::CONNECTION_AND, [new EqualsFilter('salesChannelId', null)]),
        );

        $configs = $this->systemConfigRepository->search($criteria, new Context(new SystemSource()))->getEntities();

        $rootWebhookId = $this->systemConfigService->getString(Settings::WEBHOOK_ID);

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

        return \array_diff_assoc($newSettings, $oldSettings) !== [];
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
