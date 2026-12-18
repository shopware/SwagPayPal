<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Webhook\Validation;

use Shopware\Core\Framework\HttpException;
use Shopware\Core\Framework\Log\Package;
use Symfony\Component\HttpFoundation\Response;

#[Package('checkout')]
class WebhookSignatureException extends HttpException
{
    public const WEBHOOK_ID_NOT_REGISTERED = 'WEBHOOK_ID_NOT_REGISTERED';
    public const WEBHOOK_SIGNATURE_MISSING_HEADER = 'WEBHOOK_SIGNATURE_MISSING_HEADER';
    public const WEBHOOK_SIGNATURE_INVALID_HEADER = 'WEBHOOK_SIGNATURE_INVALID_HEADER';
    public const WEBHOOK_SIGNATURE_INVALID_CERTIFICATE_URL = 'WEBHOOK_SIGNATURE_INVALID_CERTIFICATE_URL';
    public const WEBHOOK_SIGNATURE_CERTIFICATE_UNAVAILABLE = 'WEBHOOK_SIGNATURE_CERTIFICATE_UNAVAILABLE';
    public const WEBHOOK_SIGNATURE_MISMATCH = 'WEBHOOK_SIGNATURE_MISMATCH';

    public static function webhookIdNotRegistered(): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::WEBHOOK_ID_NOT_REGISTERED,
            'No PayPal webhook ID is registered for the Shopware token, the webhook has to be registered again.',
        );
    }

    public static function missingHeader(string $header): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::WEBHOOK_SIGNATURE_MISSING_HEADER,
            'The webhook header "{{ header }}" is missing.',
            ['header' => $header],
        );
    }

    public static function invalidHeader(string $header, string $reason): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::WEBHOOK_SIGNATURE_INVALID_HEADER,
            'The webhook header "{{ header }}" is invalid: {{ reason }}',
            ['header' => $header, 'reason' => $reason],
        );
    }

    public static function invalidCertificateUrl(string $url): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::WEBHOOK_SIGNATURE_INVALID_CERTIFICATE_URL,
            'The certificate URL "{{ url }}" is not an HTTPS URL of PayPal.',
            ['url' => $url],
        );
    }

    public static function certificateUnavailable(string $url, string $reason, ?\Throwable $previous = null): self
    {
        return new self(
            Response::HTTP_BAD_GATEWAY,
            self::WEBHOOK_SIGNATURE_CERTIFICATE_UNAVAILABLE,
            'The PayPal certificate "{{ url }}" is unavailable: {{ reason }}',
            ['url' => $url, 'reason' => $reason],
            $previous,
        );
    }

    public static function signatureMismatch(): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::WEBHOOK_SIGNATURE_MISMATCH,
            'The webhook signature does not match the webhook ID registered for the Shopware token.',
        );
    }
}
