<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Integration\Webhook\_fixtures;

use Shopware\Core\Framework\Log\Package;
use Swag\PayPal\Webhook\Validation\CertificateRetriever;
use Swag\PayPal\Webhook\Validation\WebhookSignatureValidator;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Signs webhook bodies the way PayPal does, with a key pair generated for the test run.
 * The generated certificate is valid from its generation on, so all times are relative to that.
 *
 * @internal
 */
#[Package('checkout')]
class WebhookSignatureFixture
{
    public const CERT_URL = 'https://api.paypal.com/v1/notifications/certs/CERT-360caa42-fca2a594-1d93a270';
    public const TRANSMISSION_ID = 'b2384410-f8d2-11ee-b6b5-1f37bb2a4f6a';

    private const CERTIFICATE_VALIDITY_DAYS = 2;

    /**
     * Deliveries are transmitted this long after the certificate became valid
     */
    private const TRANSMISSION_DELAY = 3600;

    private static ?\OpenSSLAsymmetricKey $privateKey = null;

    private static ?string $certificate = null;

    /**
     * @return array<string, string>
     */
    public static function createHeaders(
        string $body,
        string $webhookId,
        ?string $transmissionTime = null,
        string $transmissionId = self::TRANSMISSION_ID,
    ): array {
        $transmissionTime ??= self::getTransmissionTime();

        return [
            WebhookSignatureValidator::HEADER_TRANSMISSION_ID => $transmissionId,
            WebhookSignatureValidator::HEADER_TRANSMISSION_TIME => $transmissionTime,
            WebhookSignatureValidator::HEADER_TRANSMISSION_SIG => self::sign(
                \implode('|', [$transmissionId, $transmissionTime, $webhookId, \sprintf('%u', \crc32($body))])
            ),
            WebhookSignatureValidator::HEADER_CERT_URL => self::CERT_URL,
            WebhookSignatureValidator::HEADER_AUTH_ALGO => 'SHA256withRSA',
        ];
    }

    /**
     * Transmission time of the signed headers in the format PayPal sends it
     */
    public static function getTransmissionTime(int $offset = 0): string
    {
        return self::createClock($offset)->now()->format('Y-m-d\TH:i:s\Z');
    }

    /**
     * Clock at the transmission time of the signed headers
     */
    public static function createClock(int $offset = 0): MockClock
    {
        return self::createClockAt(self::getCertificateValidity()['validFrom'] + self::TRANSMISSION_DELAY + $offset);
    }

    public static function createClockAt(int $timestamp): MockClock
    {
        return new MockClock(new \DateTimeImmutable('@' . $timestamp));
    }

    /**
     * Serves the certificate of the generated key pair for every URL
     */
    public static function createCertificateRetriever(): CertificateRetriever
    {
        return new CertificateRetriever(
            new MockHttpClient(static fn (): MockResponse => new MockResponse(self::getCertificate())),
            new ArrayAdapter(),
            self::createClock(),
        );
    }

    /**
     * Self-signed X.509 certificate in PEM format, as PayPal serves it under the certificate URL
     */
    public static function getCertificate(): string
    {
        if (self::$certificate !== null) {
            return self::$certificate;
        }

        $privateKey = self::getPrivateKey();
        $csr = \openssl_csr_new(['commonName' => 'messageverificationcerts.paypal.com'], $privateKey, ['digest_alg' => 'sha256']);
        if (!$csr instanceof \OpenSSLCertificateSigningRequest) {
            throw new \RuntimeException('Could not create certificate signing request: ' . \openssl_error_string());
        }

        $certificate = \openssl_csr_sign($csr, null, $privateKey, self::CERTIFICATE_VALIDITY_DAYS, ['digest_alg' => 'sha256']);
        if ($certificate === false || !\openssl_x509_export($certificate, $pem)) {
            throw new \RuntimeException('Could not create certificate: ' . \openssl_error_string());
        }

        return self::$certificate = $pem;
    }

    /**
     * @return array{validFrom: int, validTo: int}
     */
    public static function getCertificateValidity(): array
    {
        $validity = \openssl_x509_parse(self::getCertificate());
        if (!\is_array($validity)) {
            throw new \RuntimeException('Could not parse certificate: ' . \openssl_error_string());
        }

        return ['validFrom' => (int) $validity['validFrom_time_t'], 'validTo' => (int) $validity['validTo_time_t']];
    }

    private static function sign(string $message): string
    {
        if (!\openssl_sign($message, $signature, self::getPrivateKey(), \OPENSSL_ALGO_SHA256)) {
            throw new \RuntimeException('Could not sign message: ' . \openssl_error_string());
        }

        return \base64_encode($signature);
    }

    private static function getPrivateKey(): \OpenSSLAsymmetricKey
    {
        if (self::$privateKey !== null) {
            return self::$privateKey;
        }

        $privateKey = \openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => \OPENSSL_KEYTYPE_RSA]);
        if ($privateKey === false) {
            throw new \RuntimeException('Could not create private key: ' . \openssl_error_string());
        }

        return self::$privateKey = $privateKey;
    }
}
