<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Diagnostics\ExpressCallback;

use Shopware\Core\Framework\Log\Package;
use Swag\PayPal\Diagnostics\Severity;

/**
 * @internal
 */
#[Package('checkout')]
enum ExpressCallbackFindingType: string
{
    /**
     * Without trusted proxies, Symfony builds `http://` URLs, and PayPal doesn't follow them to HTTPS
     */
    case UntrustedProxy = 'untrusted_proxy';

    case Sandbox = 'sandbox';

    public function severity(): Severity
    {
        return match ($this) {
            self::UntrustedProxy => Severity::Warning,
            self::Sandbox => Severity::Notice,
        };
    }
}
