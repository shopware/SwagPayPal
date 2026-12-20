<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Unit\Webhook\Validation;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Swag\PayPal\Test\Integration\Webhook\_fixtures\WebhookSignatureFixture;
use Swag\PayPal\Webhook\Validation\CertificateRetriever;
use Swag\PayPal\Webhook\Validation\WebhookSignatureException;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(CertificateRetriever::class)]
class CertificateRetrieverTest extends TestCase
{
    public function testFetchesCertificateAndCachesPublicKey(): void
    {
        $requests = 0;
        $cache = new ArrayAdapter();

        $retriever = new CertificateRetriever(
            new MockHttpClient(static function (string $method, string $url, array $options) use (&$requests): MockResponse {
                ++$requests;

                static::assertSame('GET', $method);
                static::assertSame(WebhookSignatureFixture::CERT_URL, $url);
                static::assertSame(0, $options['max_redirects']);

                return new MockResponse(WebhookSignatureFixture::getCertificate());
            }),
            $cache,
            WebhookSignatureFixture::createClock(),
        );

        $publicKey = $retriever->getPublicKey(WebhookSignatureFixture::CERT_URL);
        $cachedPublicKey = $retriever->getPublicKey(WebhookSignatureFixture::CERT_URL);

        static::assertSame(1, $requests);
        static::assertSame(\openssl_pkey_get_details($publicKey), \openssl_pkey_get_details($cachedPublicKey));

        $cacheEntries = \array_values($cache->getValues());
        static::assertCount(1, $cacheEntries);
        static::assertIsString($cacheEntries[0]);
        static::assertStringContainsString('-----BEGIN PUBLIC KEY-----', $cacheEntries[0]);
        static::assertStringNotContainsString('-----BEGIN CERTIFICATE-----', $cacheEntries[0]);
    }

    public function testFetchesSandboxCertificate(): void
    {
        $url = 'https://api.sandbox.paypal.com/v1/notifications/certs/CERT-360caa42-fca2a594-a5cafa77';

        $retriever = new CertificateRetriever(
            new MockHttpClient(static function (string $method, string $requestedUrl) use ($url): MockResponse {
                static::assertSame($url, $requestedUrl);

                return new MockResponse(WebhookSignatureFixture::getCertificate());
            }),
            new ArrayAdapter(),
            WebhookSignatureFixture::createClock(),
        );

        $retriever->getPublicKey($url);
    }

    public function testFetchesCertificateOfOtherApiVersion(): void
    {
        $url = 'https://api.paypal.com/v2/notifications/certs/CERT-360caa42-fca2a594-1d93a270';

        $retriever = new CertificateRetriever(
            new MockHttpClient(static function (string $method, string $requestedUrl) use ($url): MockResponse {
                static::assertSame($url, $requestedUrl);

                return new MockResponse(WebhookSignatureFixture::getCertificate());
            }),
            new ArrayAdapter(),
            WebhookSignatureFixture::createClock(),
        );

        $retriever->getPublicKey($url);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidUrlProvider(): iterable
    {
        yield 'not https' => ['http://api.paypal.com/v1/notifications/certs/CERT-1'];
        yield 'other host' => ['https://attacker.example/v1/notifications/certs/CERT-1'];
        yield 'paypal host as subdomain' => ['https://api.paypal.com.attacker.example/v1/notifications/certs/CERT-1'];
        yield 'other paypal host' => ['https://www.paypal.com/v1/notifications/certs/CERT-1'];
        yield 'paypal host as user info' => ['https://api.paypal.com@attacker.example/v1/notifications/certs/CERT-1'];
        yield 'user info' => ['https://user:pass@api.paypal.com/v1/notifications/certs/CERT-1'];
        yield 'port' => ['https://api.paypal.com:8443/v1/notifications/certs/CERT-1'];
        yield 'fragment' => ['https://api.paypal.com/v1/notifications/certs/CERT-1#fragment'];
        yield 'query' => ['https://api.paypal.com/v1/notifications/certs/CERT-1?format=pem'];
        yield 'without path' => ['https://api.paypal.com'];
        yield 'root path' => ['https://api.paypal.com/'];
        yield 'other path' => ['https://api.paypal.com/v1/oauth2/token'];
        yield 'certificate directory' => ['https://api.paypal.com/v1/notifications/certs/'];
        yield 'nested path' => ['https://api.paypal.com/v1/notifications/certs/CERT-1/other'];
        yield 'path traversal' => ['https://api.paypal.com/v1/notifications/certs/../../oauth2/token'];
        yield 'encoded path traversal' => ['https://api.paypal.com/v1/notifications/certs/%2E%2E%2F%2E%2E%2Foauth2%2Ftoken'];
        yield 'not a url' => ['not a url'];
    }

    #[DataProvider('invalidUrlProvider')]
    public function testRejectsInvalidUrl(string $url): void
    {
        $httpClient = new MockHttpClient(static function (): never {
            static::fail('No request must be sent for an invalid certificate URL');
        });

        $this->expectExceptionObject(WebhookSignatureException::invalidCertificateUrl($url));

        (new CertificateRetriever($httpClient, new ArrayAdapter(), WebhookSignatureFixture::createClock()))->getPublicKey($url);
    }

    public function testRejectsUnexpectedStatusCode(): void
    {
        $retriever = new CertificateRetriever(
            new MockHttpClient(new MockResponse('', ['http_code' => 302, 'response_headers' => ['Location' => 'https://attacker.example/cert.pem']])),
            new ArrayAdapter(),
            WebhookSignatureFixture::createClock(),
        );

        $this->expectExceptionObject(WebhookSignatureException::certificateUnavailable(WebhookSignatureFixture::CERT_URL, 'Unexpected status code 302'));

        $retriever->getPublicKey(WebhookSignatureFixture::CERT_URL);
    }

    public function testRejectsTooLargeResponse(): void
    {
        $retriever = new CertificateRetriever(
            new MockHttpClient(new MockResponse(\str_repeat('a', 64 * 1024 + 1))),
            new ArrayAdapter(),
            WebhookSignatureFixture::createClock(),
        );

        $this->expectExceptionObject(WebhookSignatureException::certificateUnavailable(WebhookSignatureFixture::CERT_URL, 'Response exceeds 65536 bytes'));

        $retriever->getPublicKey(WebhookSignatureFixture::CERT_URL);
    }

    public function testRejectsTransportError(): void
    {
        $retriever = new CertificateRetriever(
            new MockHttpClient(new MockResponse('', ['error' => 'Connection refused'])),
            new ArrayAdapter(),
            WebhookSignatureFixture::createClock(),
        );

        $this->expectExceptionObject(WebhookSignatureException::certificateUnavailable(WebhookSignatureFixture::CERT_URL, 'Connection refused'));

        $retriever->getPublicKey(WebhookSignatureFixture::CERT_URL);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function noCertificateProvider(): iterable
    {
        yield 'no PEM' => ['no certificate'];
        yield 'public key instead of certificate' => [<<<'PEM'
            -----BEGIN PUBLIC KEY-----
            MFwwDQYJKoZIhvcNAQEBBQADSwAwSAJBAMHNhCFzjf26HlWwCJzM4aTMXmVlb6SN
            vWDtQvR1bzqQX3x4WNBTrrM14pX7ybQf6KNr60r3cAQm3eDmXmF+LWMCAwEAAQ==
            -----END PUBLIC KEY-----
            PEM];
    }

    #[DataProvider('noCertificateProvider')]
    public function testRejectsResponseWithoutCertificate(string $response): void
    {
        $retriever = new CertificateRetriever(
            new MockHttpClient(new MockResponse($response)),
            new ArrayAdapter(),
            WebhookSignatureFixture::createClock(),
        );

        $this->expectExceptionObject(WebhookSignatureException::certificateUnavailable(WebhookSignatureFixture::CERT_URL, 'Response contains no usable certificate'));

        $retriever->getPublicKey(WebhookSignatureFixture::CERT_URL);
    }

    public function testRejectsCertificateNotYetValid(): void
    {
        $validFrom = WebhookSignatureFixture::getCertificateValidity()['validFrom'];

        $this->expectExceptionObject(WebhookSignatureException::certificateUnavailable(
            WebhookSignatureFixture::CERT_URL,
            \sprintf('Certificate is not valid before %s', (new \DateTimeImmutable('@' . $validFrom))->format(\DATE_ATOM)),
        ));

        $this->createRetrieverAt($validFrom - 1)->getPublicKey(WebhookSignatureFixture::CERT_URL);
    }

    public function testRejectsExpiredCertificate(): void
    {
        $validTo = WebhookSignatureFixture::getCertificateValidity()['validTo'];

        $this->expectExceptionObject(WebhookSignatureException::certificateUnavailable(
            WebhookSignatureFixture::CERT_URL,
            \sprintf('Certificate expired at %s', (new \DateTimeImmutable('@' . $validTo))->format(\DATE_ATOM)),
        ));

        $this->createRetrieverAt($validTo)->getPublicKey(WebhookSignatureFixture::CERT_URL);
    }

    /**
     * @return iterable<string, array{int, int}>
     */
    public static function cacheLifetimeProvider(): iterable
    {
        yield 'certificate expires after a day' => [100000, 86400];
        yield 'certificate expires within a day' => [600, 600];
    }

    #[DataProvider('cacheLifetimeProvider')]
    public function testLimitsCacheLifetimeToCertificateValidity(int $secondsUntilExpiry, int $expectedLifetime): void
    {
        $item = $this->createMock(ItemInterface::class);
        $item->expects($this->once())->method('expiresAfter')->with($expectedLifetime);

        $cache = static::createStub(CacheInterface::class);
        $cache->method('get')->willReturnCallback(static fn (string $key, callable $callback): mixed => $callback($item));

        $retriever = new CertificateRetriever(
            new MockHttpClient(new MockResponse(WebhookSignatureFixture::getCertificate())),
            $cache,
            WebhookSignatureFixture::createClockAt(WebhookSignatureFixture::getCertificateValidity()['validTo'] - $secondsUntilExpiry),
        );

        $retriever->getPublicKey(WebhookSignatureFixture::CERT_URL);
    }

    public function testDoesNotCacheUnusableCertificate(): void
    {
        $responses = ['no certificate', WebhookSignatureFixture::getCertificate()];

        $retriever = new CertificateRetriever(
            new MockHttpClient(static function () use (&$responses): MockResponse {
                $response = \array_shift($responses);
                static::assertIsString($response);

                return new MockResponse($response);
            }),
            new ArrayAdapter(),
            WebhookSignatureFixture::createClock(),
        );

        try {
            $retriever->getPublicKey(WebhookSignatureFixture::CERT_URL);
            static::fail('An unusable certificate must be rejected');
        } catch (WebhookSignatureException $e) {
            static::assertSame(WebhookSignatureException::WEBHOOK_SIGNATURE_CERTIFICATE_UNAVAILABLE, $e->getErrorCode());
            static::assertStringContainsString('Response contains no usable certificate', $e->getMessage());
        }

        $retriever->getPublicKey(WebhookSignatureFixture::CERT_URL);

        static::assertSame([], $responses);
    }

    private function createRetrieverAt(int $timestamp): CertificateRetriever
    {
        return new CertificateRetriever(
            new MockHttpClient(new MockResponse(WebhookSignatureFixture::getCertificate())),
            new ArrayAdapter(),
            WebhookSignatureFixture::createClockAt($timestamp),
        );
    }
}
