<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Diagnostics\ExpressCallback;

use OpenApi\Attributes as OA;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Struct\Struct;
use Swag\PayPal\Diagnostics\Severity;

/**
 * @internal
 */
#[OA\Schema(
    schema: 'swag_paypal_diagnostics_express_callback_finding',
    description: 'Something that keeps PayPal from reaching the shop, or makes it unreliable',
    required: ['type', 'severity'],
    properties: [
        new OA\Property(property: 'type', type: 'string', enum: ['untrusted_proxy', 'sandbox']),
        new OA\Property(property: 'severity', type: 'string', enum: ['error', 'warning', 'notice', 'unknown']),
    ],
)]
#[Package('checkout')]
final class ExpressCallbackFinding extends Struct
{
    public readonly Severity $severity;

    public function __construct(
        public readonly ExpressCallbackFindingType $type,
    ) {
        $this->severity = $type->severity();
    }
}
