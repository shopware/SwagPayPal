<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Diagnostics\Util;

use Shopware\Core\Framework\Log\Package;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Request;

/**
 * @internal
 */
#[Package('checkout')]
final class UntrustedProxy
{
    private function __construct()
    {
    }

    /**
     * Behind a proxy Symfony doesn't trust, every absolute URL built from the request gets `http://`.
     */
    public static function isBehind(Request $request): bool
    {
        if ($request->isSecure()) {
            return false;
        }

        if (\str_starts_with(\strtolower((string) $request->headers->get('X-Forwarded-Proto')), 'https')) {
            return true;
        }

        // the standard Forwarded header names it `proto`, e.g. `for=192.0.2.60;proto=https`
        foreach (HeaderUtils::split(\strtolower((string) $request->headers->get('Forwarded')), ',;=') as $element) {
            if ((HeaderUtils::combine($element)['proto'] ?? null) === 'https') {
                return true;
            }
        }

        return false;
    }
}
