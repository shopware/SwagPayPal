<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Webhook\Registration;

use Shopware\Core\Framework\Log\Package;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Swag\PayPal\RestApi\V1\Resource\WebhookResource;
use Swag\PayPal\Setting\Settings;
use Swag\PayPal\Webhook\Exception\WebhookAppUrlMissingException;
use Swag\PayPal\Webhook\Exception\WebhookIdInvalidException;

/**
 * @internal
 */
#[Package('checkout')]
class WebhookRegistrationChecker
{
    public function __construct(
        private readonly WebhookResource $webhookResource,
        private readonly SystemConfigService $systemConfigService,
        private readonly WebhookUrlBuilder $urlBuilder,
    ) {
    }

    /**
     * PayPal's errors, e.g. invalid credentials, aren't caught.
     *
     * @param string $webhookIdKey the settings of the webhook to check, the sandbox webhook of a live sales channel has its own
     */
    public function check(
        ?string $salesChannelId,
        string $webhookIdKey = Settings::WEBHOOK_ID,
        string $executeTokenKey = Settings::WEBHOOK_EXECUTE_TOKEN,
    ): WebhookRegistration
    {
        if ($this->systemConfigService->getBool(Settings::IS_LOCAL_ENVIRONMENT, $salesChannelId)) {
            return new WebhookRegistration(WebhookRegistrationStatus::Disabled);
        }

        $webhookId = $this->systemConfigService->getString($webhookIdKey, $salesChannelId);
        if ($webhookId === '') {
            return new WebhookRegistration(WebhookRegistrationStatus::Missing);
        }

        try {
            $registeredUrl = $this->webhookResource->getWebhookUrl($webhookId, $salesChannelId);
        } catch (WebhookIdInvalidException) {
            return new WebhookRegistration(WebhookRegistrationStatus::Missing);
        }

        $expectedUrl = $this->buildExpectedUrl($salesChannelId, $executeTokenKey);
        if ($registeredUrl === $expectedUrl) {
            return new WebhookRegistration(WebhookRegistrationStatus::Valid, $registeredUrl);
        }

        return new WebhookRegistration(
            WebhookRegistrationStatus::Invalid,
            $registeredUrl,
            $expectedUrl !== null && WebhookUrlBuilder::maskToken($registeredUrl) === WebhookUrlBuilder::maskToken($expectedUrl),
        );
    }

    private function buildExpectedUrl(?string $salesChannelId, string $executeTokenKey): ?string
    {
        $token = $this->systemConfigService->getString($executeTokenKey, $salesChannelId);
        if ($token === '') {
            return null;
        }

        try {
            return $this->urlBuilder->build($token);
        } catch (WebhookAppUrlMissingException) {
            return null;
        }
    }
}
