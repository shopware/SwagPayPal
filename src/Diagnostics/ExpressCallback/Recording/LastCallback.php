<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Diagnostics\ExpressCallback\Recording;

use OpenApi\Attributes as OA;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Struct\Struct;

/**
 * @internal
 */
#[OA\Schema(
    schema: 'swag_paypal_diagnostics_express_callback_last_callback',
    description: 'The last valid shipping callback PayPal sent to the Sales Channel',
    required: ['at', 'origin'],
    properties: [
        new OA\Property(property: 'at', type: 'string', format: 'date-time'),
        new OA\Property(property: 'origin', description: 'Scheme and host the callback arrived at', type: 'string'),
    ],
)]
#[Package('checkout')]
final class LastCallback extends Struct
{
    public function __construct(
        public readonly \DateTimeImmutable $at,
        public readonly string $origin,
    ) {
    }
}
