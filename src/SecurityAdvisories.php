<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal;

use Shopware\Core\Framework\Log\Package;

/**
 * List of all fixed security advisories
 */
#[Package('checkout')]
class SecurityAdvisories
{
    public const ADVISORIES = [
        'GHSAmwvm68w432gq' => [
            'description' => 'PayPal order ID can be reused for another order',
            'link' => 'https://github.com/shopware/SwagPayPal/security/advisories/GHSA-mwvm-68w4-32gq',
        ],
        'GHSA8j9c4v95332r' => [
            'description' => 'Completed PayPal order ID can be reused for logging in as a guest user',
            'link' => 'https://github.com/shopware/SwagPayPal/security/advisories/GHSA-8j9c-4v95-332r',
        ],
        'GHSA425g2mfx6q9w' => [
            'description' => 'PayPal Pay Upon Invoice instructions can be retrieved for orders of other customers',
            'link' => 'https://github.com/shopware/SwagPayPal/security/advisories/GHSA-425g-2mfx-6q9w',
        ],
        'GHSA297q7w28fxwf' => [
            'description' => 'PayPal transaction custom fields can trigger stored XSS in the Administration',
            'link' => 'https://github.com/shopware/SwagPayPal/security/advisories/GHSA-297q-7w28-fxwf',
        ],
        'GHSA9h6wp6crfqx4' => [
            'description' => 'PayPal onboarding return URL can change the saved merchant ID',
            'link' => 'https://github.com/shopware/SwagPayPal/security/advisories/GHSA-9h6w-p6cr-fqx4',
        ],
        'GHSAv7mf35jvxq23' => [
            'description' => 'Unauthenticated Agentic Commerce requests can repeatedly fetch PayPal signing keys',
            'link' => 'https://github.com/shopware/SwagPayPal/security/advisories/GHSA-v7mf-35jv-xq23',
        ],
        'GHSA5vvw6g7hmrmq' => [
            'description' => 'PayPal webhooks are not verified to be sent by PayPal',
            'link' => 'https://github.com/shopware/SwagPayPal/security/advisories/GHSA-5vvw-6g7h-mrmq',
        ],
    ];

    /**
     * Check if an advisory is fixed, case insensitive and ignoring dashes
     */
    public static function isFixed(string $advisoryId): bool
    {
        $advisoryId = str_replace('-', '', $advisoryId);

        foreach (self::ADVISORIES as $id => $_) {
            if (strcasecmp($advisoryId, $id) === 0) {
                return true;
            }
        }

        return false;
    }
}
