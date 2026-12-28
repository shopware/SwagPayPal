<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Integration\Setting;

use PHPUnit\Framework\Attributes\DataProvider;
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
        $requestsBefore = \count($this->sentPayPalRequests());

        $this->queuePayPalResponses(['merchant_id' => 'otherMerchant'], [], ['id' => 'WEBHOOK-2']);
        $information = $this->save($this->getBrowser(), [
            Settings::CLIENT_ID => 'otherClientId',
            Settings::CLIENT_SECRET => 'otherClientSecret',
            Settings::MERCHANT_PAYER_ID => 'otherMerchant',
        ]);

        static::assertSame([], $information['null']['webhookErrors']);
        static::assertSame([
            'GET /v1/customer/partners/' . PartnerId::LIVE . '/merchant-integrations/otherMerchant',
            'DELETE /v1/notifications/webhooks/WEBHOOK-1',
            'POST /v1/notifications/webhooks',
        ], \array_slice($this->sentPayPalRequests(), $requestsBefore));
        static::assertSame('WEBHOOK-2', $this->config(Settings::WEBHOOK_ID));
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

    public function testSwitchingTheSandboxOffRegistersTheWebhooksOfTheLiveAccounts(): void
    {
        $this->queuePayPalResponses(['merchant_id' => 'merchantPayerId'], ['merchant_id' => 'channelMerchant']);
        $this->save($this->getBrowser(), [...self::CREDENTIALS, Settings::SANDBOX => true]);
        $this->save($this->getBrowser(), [
            Settings::CLIENT_ID => 'channelClientId',
            Settings::CLIENT_SECRET => 'channelClientSecret',
            Settings::MERCHANT_PAYER_ID => 'channelMerchant',
        ], salesChannelId: TestDefaults::SALES_CHANNEL);
        static::assertNull($this->config(Settings::WEBHOOK_ID, TestDefaults::SALES_CHANNEL));

        $this->queuePayPalResponses(['id' => 'WEBHOOK-1'], ['id' => 'WEBHOOK-2']);
        $information = $this->save($this->getBrowser(), [...self::CREDENTIALS, Settings::SANDBOX => false]);

        static::assertFalse($information['null']['liveCredentialsChanged']);
        static::assertSame([], $information['null']['webhookErrors']);
        static::assertSame('WEBHOOK-1', $this->config(Settings::WEBHOOK_ID));
        static::assertSame('WEBHOOK-2', $this->config(Settings::WEBHOOK_ID, TestDefaults::SALES_CHANNEL));
    }

    #[DataProvider('provideEnvironmentSettings')]
    public function testASalesChannelThatStaysLiveGetsItsOwnWebhookWhenAllOthersSwitch(string $setting, string $previousSetting): void
    {
        $this->queuePayPalResponses(['merchant_id' => 'merchantPayerId']);
        $this->save($this->getBrowser(), [...self::CREDENTIALS, $setting => false, $previousSetting => true]);
        $this->save($this->getBrowser(), [$setting => false], salesChannelId: TestDefaults::SALES_CHANNEL);

        $this->queuePayPalResponses(['id' => 'WEBHOOK-1']);
        $information = $this->save($this->getBrowser(), [$setting => true, $previousSetting => false]);

        static::assertSame([], $information['null']['webhookErrors']);
        static::assertNull($this->config(Settings::WEBHOOK_ID));
        static::assertSame('WEBHOOK-1', $this->config(Settings::WEBHOOK_ID, TestDefaults::SALES_CHANNEL));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideEnvironmentSettings(): iterable
    {
        yield 'sandbox' => [Settings::SANDBOX, Settings::IS_LOCAL_ENVIRONMENT];
        yield 'local environment' => [Settings::IS_LOCAL_ENVIRONMENT, Settings::SANDBOX];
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
