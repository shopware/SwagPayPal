<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Webhook;

use Psr\Log\LoggerInterface;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Util\Random;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Shopware\PayPalSDK\Struct\V1\Webhook;
use Shopware\PayPalSDK\Struct\V1\Webhook\Event;
use Swag\PayPal\RestApi\V1\Resource\WebhookResource;
use Swag\PayPal\Setting\Settings;
use Swag\PayPal\Util\Log\Log;
use Swag\PayPal\Util\Log\LogCode;
use Swag\PayPal\Webhook\Exception\WebhookAlreadyExistsException;
use Swag\PayPal\Webhook\Exception\WebhookIdInvalidException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Routing\RouterInterface;

#[Package('checkout')]
class WebhookService implements WebhookServiceInterface
{
    public const WEBHOOK_CREATED = 'created';
    public const WEBHOOK_UPDATED = 'updated';
    public const WEBHOOK_DELETED = 'deleted';
    public const NO_WEBHOOK_ACTION_REQUIRED = 'nothing';

    public const PAYPAL_WEBHOOK_TOKEN_NAME = 'sw-token';
    public const PAYPAL_WEBHOOK_TOKEN_LENGTH = 32;

    public const STATUS_WEBHOOK_MISSING = 'missing';
    public const STATUS_WEBHOOK_INVALID = 'invalid';
    public const STATUS_WEBHOOK_VALID = 'valid';
    public const STATUS_WEBHOOK_DISABLED = 'disabled';

    private WebhookResource $webhookResource;

    private RouterInterface $router;

    private WebhookRegistry $webhookRegistry;

    private SystemConfigService $systemConfigService;

    /**
     * @internal
     */
    public function __construct(
        WebhookResource $webhookResource,
        WebhookRegistry $webhookRegistry,
        SystemConfigService $systemConfigService,
        RouterInterface $router,
        private readonly LoggerInterface $logger,
    ) {
        $this->webhookResource = $webhookResource;
        $this->webhookRegistry = $webhookRegistry;
        $this->router = $router;
        $this->systemConfigService = $systemConfigService;
    }

    public function getStatus(?string $salesChannelId): string
    {
        if ($this->systemConfigService->getBool(Settings::IS_LOCAL_ENVIRONMENT, $salesChannelId)) {
            return self::STATUS_WEBHOOK_DISABLED;
        }

        $webhookId = $this->systemConfigService->getString($this->getWebhookIdKey(), $salesChannelId);
        if ($webhookId === '') {
            return self::STATUS_WEBHOOK_MISSING;
        }

        try {
            $registeredWebhookUrl = $this->webhookResource->getWebhookUrl($webhookId, $salesChannelId);
        } catch (WebhookIdInvalidException) {
            return self::STATUS_WEBHOOK_MISSING;
        }

        $webhookExecuteToken = $this->systemConfigService->getString($this->getExecuteTokenKey(), $salesChannelId);
        $webhookUrl = $this->createWebhookUrl($webhookExecuteToken);

        return $registeredWebhookUrl === $webhookUrl ? self::STATUS_WEBHOOK_VALID : self::STATUS_WEBHOOK_INVALID;
    }

    public function registerWebhook(?string $salesChannelId): string
    {
        $webhookExecuteToken = $this->systemConfigService->getString($this->getExecuteTokenKey(), $salesChannelId);

        if ($salesChannelId !== null && $webhookExecuteToken === $this->systemConfigService->getString($this->getExecuteTokenKey())) {
            // inherited
            $webhookExecuteToken = '';
        }

        if ($webhookExecuteToken === '') {
            $webhookExecuteToken = Random::getAlphanumericString(self::PAYPAL_WEBHOOK_TOKEN_LENGTH);
        }

        $webhookUrl = $this->createWebhookUrl($webhookExecuteToken);
        $webhookId = $this->systemConfigService->getString($this->getWebhookIdKey(), $salesChannelId);

        if ($salesChannelId !== null && $webhookId === $this->systemConfigService->getString($this->getWebhookIdKey())) {
            return $this->createWebhook($salesChannelId, $webhookUrl, $webhookExecuteToken);
        }

        if ($webhookId === '') {
            return $this->createWebhook($salesChannelId, $webhookUrl, $webhookExecuteToken);
        }

        try {
            $registeredWebhookUrl = $this->webhookResource->getWebhookUrl($webhookId, $salesChannelId);
            if ($registeredWebhookUrl === $webhookUrl) {
                return self::NO_WEBHOOK_ACTION_REQUIRED;
            }
        } catch (WebhookIdInvalidException) {
            // do nothing, so the following code will be executed
        }

        try {
            $this->webhookResource->updateWebhook($webhookUrl, $webhookId, $salesChannelId);

            $this->logger->info('Updated the URL of PayPal webhook {webhookId}', Log::context(
                code: LogCode::WEBHOOK_UPDATED,
                salesChannelId: $salesChannelId,
                webhookId: $webhookId,
            ));

            return self::WEBHOOK_UPDATED;
        } catch (WebhookIdInvalidException) {
            return $this->createWebhook($salesChannelId, $webhookUrl, $webhookExecuteToken);
        }
    }

    public function executeWebhook(Event $webhook, Context $context): void
    {
        $webhookHandler = $this->webhookRegistry->getWebhookHandler($webhook->getEventType());
        $webhookHandler->invoke($webhook, $context);
    }

    public function deregisterWebhook(?string $salesChannelId): string
    {
        $webhookId = $this->systemConfigService->getString($this->getWebhookIdKey(), $salesChannelId);

        if ($webhookId === '') {
            return WebhookService::NO_WEBHOOK_ACTION_REQUIRED;
        }

        if ($salesChannelId !== null && $webhookId === $this->systemConfigService->getString($this->getWebhookIdKey())) {
            // inherited
            return WebhookService::NO_WEBHOOK_ACTION_REQUIRED;
        }

        try {
            $this->webhookResource->deleteWebhook($webhookId, $salesChannelId);
            $deleted = true;

            $this->logger->info('Removed PayPal webhook {webhookId}', Log::context(
                code: LogCode::WEBHOOK_DEREGISTERED,
                salesChannelId: $salesChannelId,
                webhookId: $webhookId,
            ));
        } catch (WebhookIdInvalidException) {
            $deleted = false;
        }

        $this->systemConfigService->delete($this->getExecuteTokenKey(), $salesChannelId);
        $this->systemConfigService->delete($this->getWebhookIdKey(), $salesChannelId);

        return $deleted ? WebhookService::WEBHOOK_DELETED : WebhookService::NO_WEBHOOK_ACTION_REQUIRED;
    }

    /**
     * The setting that holds the ID of the webhook at PayPal
     */
    protected function getWebhookIdKey(): string
    {
        return Settings::WEBHOOK_ID;
    }

    /**
     * The setting that holds the token in the webhook's URL, which authenticates its events
     */
    protected function getExecuteTokenKey(): string
    {
        return Settings::WEBHOOK_EXECUTE_TOKEN;
    }

    private function createWebhook(
        ?string $salesChannelId,
        string $webhookUrl,
        string $webhookExecuteToken,
    ): string {
        $requestData = [
            'url' => $webhookUrl,
            'event_types' => [['name' => WebhookEventTypes::ALL_EVENTS]],
        ];

        $createWebhooks = new Webhook();
        $createWebhooks->assign($requestData);

        try {
            $webhookId = $this->webhookResource->createWebhook(
                $webhookUrl,
                $createWebhooks,
                $salesChannelId
            );

            $this->systemConfigService->set($this->getExecuteTokenKey(), $webhookExecuteToken, $salesChannelId);
            $this->systemConfigService->set($this->getWebhookIdKey(), $webhookId, $salesChannelId);

            $this->logger->info('Registered PayPal webhook {webhookId}', Log::context(
                code: LogCode::WEBHOOK_REGISTERED,
                salesChannelId: $salesChannelId,
                webhookId: $webhookId,
            ));

            return self::WEBHOOK_CREATED;
        } catch (WebhookAlreadyExistsException) {
            $webhooks = $this->webhookResource->getAllWebhooks($salesChannelId);

            foreach ($webhooks as $webhook) {
                if ($webhook->getUrl() === $webhookUrl) {
                    $this->systemConfigService->set($this->getWebhookIdKey(), $webhook->getId(), $salesChannelId);

                    break;
                }
            }

            return self::NO_WEBHOOK_ACTION_REQUIRED;
        }
    }

    private function createWebhookUrl(string $executeToken): string
    {
        $this->router->getContext()->setScheme('https');

        return $this->router->generate(
            'api.action.paypal.webhook.execute',
            [self::PAYPAL_WEBHOOK_TOKEN_NAME => $executeToken],
            UrlGeneratorInterface::ABSOLUTE_URL
        );
    }
}
