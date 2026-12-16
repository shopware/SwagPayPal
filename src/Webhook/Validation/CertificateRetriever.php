<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Webhook\Validation;

use Psr\Clock\ClockInterface;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Util\Hasher;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * @internal
 */
#[Package('checkout')]
class CertificateRetriever
{
    private const ALLOWED_HOSTS = [
        'api.paypal.com',
        'api.sandbox.paypal.com',
    ];

    /**
     * Neither subject nor chain of the certificate are checked and OpenSSL also finds a PEM inside e.g. an HTML body,
     * so only the path PayPal serves its certificates from is trusted, in any API version
     */
    private const CERT_PATH_PATTERN = '#^/v\d+/notifications/certs/[\w-]+$#';

    /**
     * The URL is sent by the unauthenticated webhook request, so what the response may cost is bounded here.
     * The certificate chain PayPal serves is ~8 kB of PEM.
     */
    private const MAX_CERTIFICATE_BYTES = 64 * 1024;

    /**
     * PayPal issues a URL per certificate, so a rotation never invalidates a cache entry
     */
    private const CACHE_TTL = 86400;

    private const CACHE_KEY_PREFIX = 'swag_paypal_webhook_public_key_';

    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly CacheInterface $cache,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * @throws WebhookSignatureException
     */
    public function getPublicKey(string $certUrl): \OpenSSLAsymmetricKey
    {
        $certUrl = $this->normalizeCertUrl($certUrl);

        $publicKey = $this->cache->get(
            self::CACHE_KEY_PREFIX . Hasher::hash($certUrl),
            fn (ItemInterface $item): string => $this->loadPublicKey($certUrl, $item),
        );

        $publicKey = \is_string($publicKey) ? \openssl_pkey_get_public($publicKey) : false;
        if ($publicKey === false) {
            throw WebhookSignatureException::certificateUnavailable($certUrl, 'Invalid cache entry');
        }

        return $publicKey;
    }

    /**
     * Loads the cache entry: the public key of the certificate in PEM format, which expires with the certificate at
     * the latest. Throwing skips the cache entry, so an unusable certificate is fetched again for the next delivery.
     *
     * @throws WebhookSignatureException
     */
    protected function loadPublicKey(string $certUrl, ItemInterface $item): string
    {
        $certificate = $this->fetchCertificate($certUrl);

        // both only regard the first certificate of the served chain, which is the one PayPal signs with
        $validity = \openssl_x509_parse($certificate);
        $publicKey = \openssl_pkey_get_public($certificate);
        $publicKey = $publicKey !== false ? \openssl_pkey_get_details($publicKey) : false;

        if (!\is_array($validity) || !isset($validity['validFrom_time_t'], $validity['validTo_time_t'])
            || !\is_array($publicKey) || !\is_string($publicKey['key'] ?? null)
        ) {
            throw WebhookSignatureException::certificateUnavailable($certUrl, 'Response contains no usable certificate');
        }

        $now = $this->clock->now()->getTimestamp();
        $validFrom = (int) $validity['validFrom_time_t'];
        $validTo = (int) $validity['validTo_time_t'];

        if ($now < $validFrom) {
            throw WebhookSignatureException::certificateUnavailable($certUrl, \sprintf('Certificate is not valid before %s', $this->formatTimestamp($validFrom)));
        }

        if ($now >= $validTo) {
            throw WebhookSignatureException::certificateUnavailable($certUrl, \sprintf('Certificate expired at %s', $this->formatTimestamp($validTo)));
        }

        $item->expiresAfter(\min(self::CACHE_TTL, $validTo - $now));

        return $publicKey['key'];
    }

    /**
     * Rebuilds the URL from its validated parts, so the request can't reach another host than the validated one
     */
    private function normalizeCertUrl(string $certUrl): string
    {
        $parts = \parse_url($certUrl);

        if (!\is_array($parts)
            || \strtolower($parts['scheme'] ?? '') !== 'https'
            || !\in_array(\strtolower($parts['host'] ?? ''), self::ALLOWED_HOSTS, true)
            || isset($parts['port']) || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])
            || !\preg_match(self::CERT_PATH_PATTERN, $parts['path'] ?? '')
        ) {
            throw WebhookSignatureException::invalidCertificateUrl($certUrl);
        }

        return \sprintf('https://%s%s', \strtolower($parts['host'] ?? ''), $parts['path'] ?? '');
    }

    private function fetchCertificate(string $certUrl): string
    {
        try {
            $response = $this->httpClient->request('GET', $certUrl, [
                // the host has been validated, a redirect could lead anywhere
                'max_redirects' => 0,
                'timeout' => 10,
                // throwing aborts the transfer
                'on_progress' => static function (int $downloaded, int $size) use ($certUrl): void {
                    if ($downloaded > self::MAX_CERTIFICATE_BYTES || $size > self::MAX_CERTIFICATE_BYTES) {
                        throw WebhookSignatureException::certificateUnavailable($certUrl, \sprintf('Response exceeds %d bytes', self::MAX_CERTIFICATE_BYTES));
                    }
                },
            ]);

            $statusCode = $response->getStatusCode();
            if ($statusCode !== Response::HTTP_OK) {
                throw WebhookSignatureException::certificateUnavailable($certUrl, \sprintf('Unexpected status code %d', $statusCode));
            }

            return $response->getContent();
        } catch (ExceptionInterface $e) {
            $previous = $e->getPrevious();
            if ($previous instanceof WebhookSignatureException) {
                throw $previous;
            }

            throw WebhookSignatureException::certificateUnavailable($certUrl, $e->getMessage(), $e);
        }
    }

    private function formatTimestamp(int $timestamp): string
    {
        return (new \DateTimeImmutable('@' . $timestamp))->format(\DATE_ATOM);
    }
}
