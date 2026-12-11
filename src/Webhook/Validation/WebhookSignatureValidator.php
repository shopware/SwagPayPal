<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Webhook\Validation;

use Psr\Clock\ClockInterface;
use Shopware\Core\Framework\Log\Package;
use Symfony\Component\HttpFoundation\Request;

/**
 * Verifies the signature PayPal adds to every webhook delivery
 *
 * @see https://developer.paypal.com/api/rest/webhooks/rest/#link-selfverificationmethod
 *
 * @internal
 */
#[Package('checkout')]
class WebhookSignatureValidator
{
    public const HEADER_TRANSMISSION_ID = 'paypal-transmission-id';
    public const HEADER_TRANSMISSION_TIME = 'paypal-transmission-time';
    public const HEADER_TRANSMISSION_SIG = 'paypal-transmission-sig';
    public const HEADER_CERT_URL = 'paypal-cert-url';
    public const HEADER_AUTH_ALGO = 'paypal-auth-algo';

    /**
     * PayPal resends a failed delivery for 3 days with its original transmission time, one day is added as a margin.
     * Deliveries further apart from the current time are rejected, so a captured delivery can't be replayed later on
     */
    public const MAX_TRANSMISSION_TIME_DRIFT = 4 * 24 * 60 * 60;

    private const DEFAULT_AUTH_ALGO = 'SHA256withRSA';

    public function __construct(
        private readonly CertificateRetriever $certificateRetriever,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * @param list<string> $webhookIds IDs of the webhooks the request may have been sent for, a signature for any of them is accepted
     *
     * @throws WebhookSignatureException
     */
    public function validate(Request $request, array $webhookIds): void
    {
        if ($webhookIds === []) {
            throw WebhookSignatureException::webhookIdNotRegistered();
        }

        $transmissionId = $this->getRequiredHeader($request, self::HEADER_TRANSMISSION_ID);
        $transmissionTime = $this->getRequiredHeader($request, self::HEADER_TRANSMISSION_TIME);
        $signature = $this->getRequiredHeader($request, self::HEADER_TRANSMISSION_SIG);
        $certUrl = $this->getRequiredHeader($request, self::HEADER_CERT_URL);
        $algorithm = $this->resolveAlgorithm((string) $request->headers->get(self::HEADER_AUTH_ALGO, self::DEFAULT_AUTH_ALGO));

        $this->validateTransmissionTime($transmissionTime);

        $signature = \base64_decode($signature, true);
        if ($signature === false || $signature === '') {
            throw WebhookSignatureException::invalidHeader(self::HEADER_TRANSMISSION_SIG, 'Not encoded in Base64');
        }

        $publicKey = $this->certificateRetriever->getPublicKey($certUrl);
        $crc = \sprintf('%u', \crc32($request->getContent()));

        foreach ($webhookIds as $webhookId) {
            $message = \implode('|', [$transmissionId, $transmissionTime, $webhookId, $crc]);

            if (\openssl_verify($message, $signature, $publicKey, $algorithm) === 1) {
                return;
            }
        }

        throw WebhookSignatureException::signatureMismatch();
    }

    private function getRequiredHeader(Request $request, string $header): string
    {
        $value = (string) $request->headers->get($header);
        if ($value === '') {
            throw WebhookSignatureException::missingHeader($header);
        }

        return $value;
    }

    private function resolveAlgorithm(string $authAlgo): int
    {
        // SHA-1 is not supported, as PayPal does not use it and OpenSSL 3 may reject it
        return match (\mb_strtoupper($authAlgo)) {
            'SHA256WITHRSA' => \OPENSSL_ALGO_SHA256,
            'SHA384WITHRSA' => \OPENSSL_ALGO_SHA384,
            'SHA512WITHRSA' => \OPENSSL_ALGO_SHA512,
            default => throw WebhookSignatureException::invalidHeader(self::HEADER_AUTH_ALGO, \sprintf('Unsupported algorithm "%s"', $authAlgo)),
        };
    }

    private function validateTransmissionTime(string $transmissionTime): void
    {
        try {
            $timestamp = (new \DateTimeImmutable($transmissionTime))->getTimestamp();
        } catch (\Exception) {
            throw WebhookSignatureException::invalidHeader(self::HEADER_TRANSMISSION_TIME, 'Not a valid date');
        }

        if (\abs($this->clock->now()->getTimestamp() - $timestamp) > self::MAX_TRANSMISSION_TIME_DRIFT) {
            throw WebhookSignatureException::invalidHeader(
                self::HEADER_TRANSMISSION_TIME,
                \sprintf('Deviates more than %d seconds from the current time', self::MAX_TRANSMISSION_TIME_DRIFT),
            );
        }
    }
}
