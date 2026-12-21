<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Unit\Pos\Api\Common;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Swag\PayPal\Pos\Api\Common\PosStruct;
use Swag\PayPal\Test\Unit\Pos\Api\Common\_fixtures\TestStruct;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(PosStruct::class)]
class PosStructTest extends TestCase
{
    public function testAssignHydratesNestedStructsAndMapsKeysToCamelCase(): void
    {
        $data = [
            'id' => 'testId',
            'bar' => [
                'bar' => 'testBar',
            ],
            'foo' => [
                [
                    'foo_baz' => 'fooBazTest',
                    'fooBoo' => 'fooBooTest',
                ],
                null,
                [
                    'foo-baz' => 'secondFooBaz',
                    'fooBoo' => 'secondFooBoo',
                ],
            ],
            'foos' => [
                [
                    'fooBaz' => 'pluralFooBaz',
                    'fooBoo' => 'pluralFooBoo',
                ],
            ],
        ];

        $testStruct = new TestStruct();
        static::assertSame($testStruct, $testStruct->assign($data));

        $testJsonString = \json_encode($testStruct);
        static::assertNotFalse($testJsonString);

        static::assertSame([
            'id' => 'testId',
            'bar' => [
                'bar' => 'testBar',
            ],
            'foo' => [
                [
                    'fooBaz' => 'fooBazTest',
                    'fooBoo' => 'fooBooTest',
                ],
                [
                    'fooBaz' => 'secondFooBaz',
                    'fooBoo' => 'secondFooBoo',
                ],
            ],
            'foos' => [
                [
                    'fooBaz' => 'pluralFooBaz',
                    'fooBoo' => 'pluralFooBoo',
                ],
            ],
            'notExistingClass' => null,
            'notExistingCollectionClass' => null,
        ], \json_decode($testJsonString, true));
    }

    public function testAssignWithNoGetter(): void
    {
        $data = [
            'no_setter' => 'testValue',
            'not_existing_class' => [
                'test' => 'value',
            ],
            'not_existing_collection_class' => [
                [
                    'test' => 'value',
                ],
                null,
            ],
            'id' => 'testId',
        ];

        $paypalStruct = new TestStruct();
        $paypalStruct->assign($data);

        $testJsonString = \json_encode($paypalStruct);
        static::assertNotFalse($testJsonString);

        $posStructArray = \json_decode($testJsonString, true);

        unset($data['not_existing_collection_class'][1]);

        static::assertSame('testId', $posStructArray['id']);
        static::assertNull($posStructArray['bar']);
        static::assertNull($posStructArray['foo']);
        static::assertNull($posStructArray['notExistingClass']);
        static::assertSame($posStructArray['notExistingCollectionClass'], $data['not_existing_collection_class']);
        static::assertIsArray($posStructArray['notExistingCollectionClass']);
    }
}
