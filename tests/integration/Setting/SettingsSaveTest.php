<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Integration\Setting;

use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\AdminApiTestBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\IntegrationTestBehaviour;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Shopware\Core\Test\TestDefaults;
use Swag\PayPal\RestApi\PartnerId;
use Swag\PayPal\Setting\Settings;
use Swag\PayPal\Test\Integration\Helper\PayPalApiTrait;
use Swag\PayPal\Test\Integration\Helper\WebhookDeliveryTrait;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * @internal
 */
#[Package('checkout')]
class SettingsSaveTest extends TestCase
{
    use AdminApiTestBehaviour;
    use IntegrationTestBehaviour;
    use PayPalApiTrait;
    use WebhookDeliveryTrait;

    private const CREDENTIALS = [
        Settings::CLIENT_ID => 'clientId',
        Settings::CLIENT_SECRET => 'clientSecret',
        Settings::MERCHANT_PAYER_ID => 'merchantPayerId',
    ];

    private const OTHER_CREDENTIALS = [
        Settings::CLIENT_ID => 'otherClientId',
        Settings::CLIENT_SECRET => 'otherClientSecret',
        Settings::MERCHANT_PAYER_ID => 'otherMerchant',
    ];

    public function testSavingCredentialsRegistersAWebhookPayPalCanDeliverTo(): void
    {
        $this->queuePayPalResponses(['merchant_id' => 'merchantPayerId'], ['id' => 'WEBHOOK-1']);
        $information = $this->save($this->getBrowser(), self::CREDENTIALS);

        static::assertTrue($information['null']['liveCredentialsChanged']);
        static::assertTrue($information['null']['liveCredentialsValid']);
        static::assertSame([], $information['null']['webhookErrors']);
        static::assertSame('clientId', $this->config(Settings::CLIENT_ID));
        static::assertSame('WEBHOOK-1', $this->config(Settings::WEBHOOK_ID));
        static::assertSame([
            'GET /v1/customer/partners/' . PartnerId::LIVE . '/merchant-integrations/merchantPayerId',
            'POST /v1/notifications/webhooks',
        ], $this->sentPayPalRequests());
        $registered = $this->sentPayPalRequestBody('POST', '/v1/notifications/webhooks');
        static::assertSame([['name' => '*']], $registered['event_types']);

        $url = \parse_url($registered['url']);
        static::assertIsArray($url);
        static::assertSame('https', $url['scheme'] ?? null);
        $delivery = $this->deliverWebhook(
            ['id' => 'WH-1', 'event_type' => 'CUSTOMER.DISPUTE.CREATED', 'resource_type' => 'dispute', 'resource_version' => '2.0', 'resource' => ['id' => 'PP-D-1']],
            ($url['path'] ?? '') . '?' . ($url['query'] ?? ''),
            'WEBHOOK-1',
        );

        static::assertSame(Response::HTTP_OK, $delivery->getStatusCode(), (string) $delivery->getContent());
    }

    public function testSavingOtherCredentialsMovesTheWebhookToTheNewAccount(): void
    {
        $this->queuePayPalResponses(['merchant_id' => 'merchantPayerId'], ['id' => 'WEBHOOK-1']);
        $this->save($this->getBrowser(), self::CREDENTIALS);
        $registered = $this->sentPayPalRequestBody('POST', '/v1/notifications/webhooks');
        $requestsBefore = \count($this->sentPayPalRequests());

        $this->queuePayPalResponses(['merchant_id' => 'otherMerchant'], ['id' => 'WEBHOOK-1', 'url' => $registered['url']], [], ['id' => 'WEBHOOK-2']);
        $information = $this->save($this->getBrowser(), self::OTHER_CREDENTIALS);

        static::assertSame([], $information['null']['webhookErrors']);
        static::assertSame([
            'GET /v1/customer/partners/' . PartnerId::LIVE . '/merchant-integrations/otherMerchant',
            'GET /v1/notifications/webhooks/WEBHOOK-1',
            'DELETE /v1/notifications/webhooks/WEBHOOK-1',
            'POST /v1/notifications/webhooks',
        ], \array_slice($this->sentPayPalRequests(), $requestsBefore));
        static::assertSame('WEBHOOK-2', $this->config(Settings::WEBHOOK_ID));
    }

    public function testSavingOtherCredentialsInACopyOfTheShopKeepsTheWebhooksOfTheOriginal(): void
    {
        $this->queuePayPalResponses(['merchant_id' => 'merchantPayerId'], ['id' => 'WEBHOOK-1'], ['merchant_id' => 'channelMerchant'], ['id' => 'WEBHOOK-2']);
        $this->save($this->getBrowser(), self::CREDENTIALS);
        $this->save($this->getBrowser(), [
            Settings::CLIENT_ID => 'channelClientId',
            Settings::CLIENT_SECRET => 'channelClientSecret',
            Settings::MERCHANT_PAYER_ID => 'channelMerchant',
        ], salesChannelId: TestDefaults::SALES_CHANNEL);
        $requestsBefore = \count($this->sentPayPalRequests());

        // the copied database has the original's webhooks, which PayPal knows with the original's URL
        $url = 'https://original.example/api/_action/paypal/webhook/execute?sw-token=token';
        $this->queuePayPalResponses(['merchant_id' => 'otherMerchant'], ['id' => 'WEBHOOK-1', 'url' => $url], ['id' => 'WEBHOOK-3'], ['id' => 'WEBHOOK-2', 'url' => $url]);
        $information = $this->save($this->getBrowser(), self::OTHER_CREDENTIALS);

        static::assertSame([], $information['null']['webhookErrors']);
        static::assertSame([
            'GET /v1/customer/partners/' . PartnerId::LIVE . '/merchant-integrations/otherMerchant',
            'GET /v1/notifications/webhooks/WEBHOOK-1',
            'POST /v1/notifications/webhooks',
            'GET /v1/notifications/webhooks/WEBHOOK-2',
        ], \array_slice($this->sentPayPalRequests(), $requestsBefore));
        static::assertSame('WEBHOOK-3', $this->config(Settings::WEBHOOK_ID));
        static::assertSame('WEBHOOK-2', $this->config(Settings::WEBHOOK_ID, TestDefaults::SALES_CHANNEL));
    }

    public function testSavingOtherSettingsLeavesTheWebhookAlone(): void
    {
        $this->queuePayPalResponses(['merchant_id' => 'merchantPayerId'], ['id' => 'WEBHOOK-1']);
        $this->save($this->getBrowser(), self::CREDENTIALS);
        $requestsBefore = $this->sentPayPalRequests();

        $information = $this->save($this->getBrowser(), [...self::CREDENTIALS, Settings::INTENT => 'AUTHORIZE']);

        static::assertFalse($information['null']['liveCredentialsChanged']);
        static::assertSame('AUTHORIZE', $this->config(Settings::INTENT));
        static::assertSame('WEBHOOK-1', $this->config(Settings::WEBHOOK_ID));
        static::assertSame($requestsBefore, $this->sentPayPalRequests());
    }

    public function testCredentialsPayPalRejectsAreReportedAndGetNoWebhook(): void
    {
        $this->payPalRejectsCredentials = true;

        $information = $this->save($this->getBrowser(), self::CREDENTIALS);

        static::assertTrue($information['null']['liveCredentialsChanged']);
        static::assertFalse($information['null']['liveCredentialsValid']);
        static::assertNull($this->config(Settings::WEBHOOK_ID));
        static::assertSame([], $this->sentPayPalRequests());
    }

    public function testUserWithoutThePayPalPrivilegeCanNotSave(): void
    {
        $viewer = $this->createClient(null, false, true, [], ['swag_paypal.viewer', 'system_config:read']);
        $clientIdBefore = $this->config(Settings::CLIENT_ID);

        $this->save($viewer, self::CREDENTIALS, Response::HTTP_FORBIDDEN);

        static::assertNotSame(self::CREDENTIALS[Settings::CLIENT_ID], $clientIdBefore);
        static::assertSame($clientIdBefore, $this->config(Settings::CLIENT_ID));
        static::assertSame([], $this->sentPayPalRequests());
    }

    private function config(string $key, ?string $salesChannelId = null): mixed
    {
        return static::getContainer()->get(SystemConfigService::class)->get($key, $salesChannelId);
    }

    /**
     * @param array<string, mixed> $settings
     *
     * @return array<string, mixed>
     */
    private function save(KernelBrowser $browser, array $settings, int $expectedStatus = Response::HTTP_OK, ?string $salesChannelId = null): array
    {
        $browser->request(Request::METHOD_POST, '/api/_action/paypal/save-settings', [], [], ['CONTENT_TYPE' => 'application/json'], \json_encode([$salesChannelId ?? 'null' => $settings], \JSON_THROW_ON_ERROR));
        $content = (string) $browser->getResponse()->getContent();
        static::assertSame($expectedStatus, $browser->getResponse()->getStatusCode(), $content);

        $content = \json_decode($content, true, 512, \JSON_THROW_ON_ERROR);
        static::assertIsArray($content);

        return $content;
    }
}
