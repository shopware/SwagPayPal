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
use Swag\PayPal\Setting\Service\CredentialsUtilInterface;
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
        private readonly CredentialsUtilInterface $credentialsUtil,
    ) {
    }

    /**
     * PayPal's errors, e.g. invalid credentials, aren't caught.
     */
    public function check(?string $salesChannelId): WebhookRegistration
    {
        if ($this->systemConfigService->getBool(Settings::IS_LOCAL_ENVIRONMENT, $salesChannelId)) {
            return new WebhookRegistration(WebhookRegistrationStatus::Disabled);
        }

        $webhookId = $this->systemConfigService->getString(Settings::WEBHOOK_ID, $salesChannelId);
        if ($webhookId === '' || $this->isInheritedFromAnotherApp($webhookId, $salesChannelId)) {
            return new WebhookRegistration(WebhookRegistrationStatus::Missing);
        }

        try {
            $registeredUrl = $this->webhookResource->getWebhookUrl($webhookId, $salesChannelId);
        } catch (WebhookIdInvalidException) {
            return new WebhookRegistration(WebhookRegistrationStatus::Missing);
        }

        $expectedUrl = $this->buildExpectedUrl($salesChannelId);
        if ($registeredUrl === $expectedUrl) {
            return new WebhookRegistration(WebhookRegistrationStatus::Valid, $registeredUrl);
        }

        return new WebhookRegistration(
            WebhookRegistrationStatus::Invalid,
            $registeredUrl,
            $expectedUrl !== null && WebhookUrlBuilder::maskToken($registeredUrl) === WebhookUrlBuilder::maskToken($expectedUrl),
        );
    }

    /**
     * Webhooks belong to the PayPal app of the client ID: a sales channel with its own can't use the root's webhook.
     */
    private function isInheritedFromAnotherApp(string $webhookId, ?string $salesChannelId): bool
    {
        return $salesChannelId !== null
            && $webhookId === $this->systemConfigService->getString(Settings::WEBHOOK_ID)
            && $this->credentialsUtil->getClientId($salesChannelId) !== $this->credentialsUtil->getClientId();
    }

    private function buildExpectedUrl(?string $salesChannelId): ?string
    {
        $token = $this->systemConfigService->getString(Settings::WEBHOOK_EXECUTE_TOKEN, $salesChannelId);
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
