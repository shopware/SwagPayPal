<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Webhook;

use Psr\Log\LoggerInterface;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Swag\PayPal\Checkout\TestMode\TestModeScope;
use Swag\PayPal\RestApi\V1\Resource\WebhookResource;
use Swag\PayPal\Setting\Service\CredentialsUtilInterface;
use Swag\PayPal\Setting\Settings;
use Swag\PayPal\Webhook\Registration\WebhookRegistrationChecker;
use Swag\PayPal\Webhook\Registration\WebhookUrlBuilder;

/**
 * The webhook of a live sales channel's sandbox account, where PayPal sends the events of its test orders
 *
 * @internal
 */
#[Package('checkout')]
class SandboxWebhookService extends WebhookService
{
    public function __construct(
        WebhookResource $webhookResource,
        WebhookRegistry $webhookRegistry,
        SystemConfigService $systemConfigService,
        WebhookRegistrationChecker $registrationChecker,
        WebhookUrlBuilder $urlBuilder,
        CredentialsUtilInterface $credentialsUtil,
        LoggerInterface $logger,
        private readonly TestModeScope $testModeScope,
    ) {
        parent::__construct($webhookResource, $webhookRegistry, $systemConfigService, $registrationChecker, $urlBuilder, $credentialsUtil, $logger);
    }

    public function getStatus(?string $salesChannelId): string
    {
        return $this->testModeScope->run(true, fn (): string => parent::getStatus($salesChannelId));
    }

    public function registerWebhook(?string $salesChannelId): string
    {
        return $this->testModeScope->run(true, fn (): string => parent::registerWebhook($salesChannelId));
    }

    public function deregisterWebhook(?string $salesChannelId): string
    {
        return $this->testModeScope->run(true, fn (): string => parent::deregisterWebhook($salesChannelId));
    }

    protected function getWebhookIdKey(): string
    {
        return Settings::WEBHOOK_ID_SANDBOX;
    }

    protected function getExecuteTokenKey(): string
    {
        return Settings::WEBHOOK_EXECUTE_TOKEN_SANDBOX;
    }
}
