<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Unit\Diagnostics\Util;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Swag\PayPal\Diagnostics\Util\StoredValue;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(StoredValue::class)]
class StoredValueTest extends TestCase
{
    /**
     * @param array<string, mixed> $expected
     */
    #[DataProvider('decodeProvider')]
    public function testDecodeReturnsArraysOrJsonObjectsAndEmptyOtherwise(mixed $value, array $expected): void
    {
        static::assertSame($expected, StoredValue::decode($value));
    }

    public static function decodeProvider(): \Generator
    {
        yield 'array' => [['at' => 'now'], ['at' => 'now']];
        yield 'JSON' => ['{"at":"now"}', ['at' => 'now']];
        yield 'no JSON' => ['now', []];
        yield 'JSON scalar' => ['1', []];
        yield 'null' => [null, []];
    }

    public function testDateParsesIsoStringsAndIsNullForInvalidOrMissingEntries(): void
    {
        $value = ['at' => '2026-11-12T10:00:00+00:00', 'invalid' => 'yesterday', 'number' => 1];

        static::assertEquals(new \DateTimeImmutable('2026-11-12T10:00:00+00:00'), StoredValue::date($value, 'at'));
        static::assertNull(StoredValue::date($value, 'invalid'));
        static::assertNull(StoredValue::date($value, 'number'));
        static::assertNull(StoredValue::date($value, 'missing'));
    }
}
