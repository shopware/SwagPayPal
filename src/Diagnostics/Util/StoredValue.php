<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Diagnostics\Util;

use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 */
#[Package('checkout')]
final class StoredValue
{
    private function __construct()
    {
    }

    /**
     * @return array<string, mixed>
     */
    public static function decode(mixed $value): array
    {
        // The MySQL storage returns arrays JSON encoded
        if (\is_string($value)) {
            $value = \json_decode($value, true);
        }

        return \is_array($value) ? $value : [];
    }

    /**
     * @param array<string, mixed> $value
     */
    public static function date(array $value, string $key): ?\DateTimeImmutable
    {
        $date = \is_string($value[$key] ?? null) ? \DateTimeImmutable::createFromFormat(\DateTimeInterface::ATOM, $value[$key]) : false;

        return $date === false ? null : $date;
    }
}
