<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Integration\Helper;

use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\KernelLifecycleManager;
use Shopware\Core\Framework\Uuid\Uuid;
use Swag\PayPal\Test\Integration\Webhook\_fixtures\WebhookSignatureFixture;
use Swag\PayPal\Webhook\Validation\WebhookSignatureValidator;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Delivers events to the shop like PayPal does: over HTTP and signed, with the certificate served by the container's
 * certificate client instead of PayPal.
 *
 * @internal
 */
#[Package('checkout')]
trait WebhookDeliveryTrait
{
    private string $webhookCertificateUrl;

    #[Before]
    protected function servePayPalCertificate(): void
    {
        // every test gets its own URL, as verified certificates are cached
        $this->webhookCertificateUrl = 'https://api.paypal.com/v1/notifications/certs/CERT-' . Uuid::randomHex();
        $this->webhookCertificateClient()->setResponseFactory(static fn () => new MockResponse(WebhookSignatureFixture::getCertificate()));
    }

    #[After]
    protected function stopServingPayPalCertificate(): void
    {
        $this->webhookCertificateClient()->setResponseFactory(null);
    }

    /**
     * @param array<string, mixed> $event
     * @param string $url path and query of the URL PayPal delivers to
     */
    private function deliverWebhook(array $event, string $url, string $signedForWebhookId, ?string $transmissionTime = null): Response
    {
        $body = \json_encode($event, \JSON_THROW_ON_ERROR);
        $server = ['CONTENT_TYPE' => 'application/json'];
        $headers = WebhookSignatureFixture::createHeaders($body, $signedForWebhookId, $transmissionTime);
        $headers[WebhookSignatureValidator::HEADER_CERT_URL] = $this->webhookCertificateUrl;
        foreach ($headers as $header => $value) {
            $server['HTTP_' . \strtoupper(\str_replace('-', '_', $header))] = $value;
        }

        $browser = KernelLifecycleManager::createBrowser(static::getKernel());
        $browser->request(Request::METHOD_POST, $url, [], [], $server, $body);

        return $browser->getResponse();
    }

    private function webhookCertificateClient(): MockHttpClient
    {
        // @phpstan-ignore symfonyContainer.serviceNotFound (only registered in the test environment)
        $client = static::getContainer()->get('swag_paypal.webhook.certificate_client');
        static::assertInstanceOf(MockHttpClient::class, $client);

        return $client;
    }
}
