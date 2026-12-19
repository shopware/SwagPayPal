<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Integration\Pos\Mock\Client\_fixtures;

use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Swag\PayPal\Pos\Api\Common\PosStruct;

/**
 * @internal
 */
#[Package('checkout')]
class CreateProductFixture
{
    /**
     * @var PosStruct[]
     */
    public static array $lastCreatedProducts = [];

    public static function post(?PosStruct $data): ?array
    {
        TestCase::assertNotNull($data);
        self::$lastCreatedProducts[] = $data;

        return null;
    }
}
