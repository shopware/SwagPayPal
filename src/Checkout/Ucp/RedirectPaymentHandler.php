<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Checkout\Ucp;

use Shopware\Core\Framework\Log\Package;
use Swag\PayPal\Util\PaymentMethodUtil;
use Ucp\Sdk\Contract\PaymentHandlerInterface;
use Ucp\Sdk\Model\Checkout\PaymentInstrument;
use Ucp\Sdk\Model\Profile\PaymentHandlerDescriptor;
use Ucp\Sdk\Model\RequestContext;

/**
 * @internal
 */
#[Package('checkout')]
class RedirectPaymentHandler implements PaymentHandlerInterface
{
    public const ID_PREFIX = 'com.shopware.paypal.';

    private const VERSION = '2026-12-02';
    private const SPEC_URL = 'https://developer.shopware.com/ucp/payment-handlers/paypal';
    private const CONFIG_SCHEMA_URL = 'https://developer.shopware.com/ucp/payment-handlers/paypal/config.json';
    private const INSTRUMENT_SCHEMA_URL = 'https://ucp.dev/2026-08-25/schemas/common/types/payment_instrument.json';

    public function __construct(
        private readonly string $id,
        private readonly string $handlerIdentifier,
        private readonly PaymentMethodUtil $paymentMethodUtil,
    ) {
    }

    public function id(): string
    {
        return $this->id;
    }

    public function describe(RequestContext $context): PaymentHandlerDescriptor
    {
        return new PaymentHandlerDescriptor(
            id: $this->id,
            name: $this->id,
            version: self::VERSION,
            specUrl: self::SPEC_URL,
            configSchema: self::CONFIG_SCHEMA_URL,
            instrumentSchemas: [self::INSTRUMENT_SCHEMA_URL],
            config: [
                'tokenization' => false,
                'description' => 'No credential is needed. When the completion answers "requires_escalation", the buyer approves the payment at its "continue_url".',
            ],
        );
    }

    public function prepareInstrument(PaymentInstrument $instrument, RequestContext $context): array
    {
        $salesChannelId = $context->runtimeConfiguration?->tenantIdentifier;

        return [
            'paymentMethodId' => $salesChannelId === null ? '' : $this->paymentMethodId($salesChannelId) ?? '',
            'token' => '',
        ];
    }

    public function paymentMethodId(string $salesChannelId): ?string
    {
        return $this->paymentMethodUtil->getActivePaymentMethodId($this->handlerIdentifier, $salesChannelId);
    }

    public function supportsTokenization(): bool
    {
        return false;
    }

    public function tokenize(PaymentInstrument $instrument, RequestContext $context): ?array
    {
        return null;
    }
}
