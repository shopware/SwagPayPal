<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Unit\Pos\Api\Common\_fixtures;

use Shopware\Core\Framework\Log\Package;
use Swag\PayPal\Pos\Api\Common\PosStruct;
use Swag\PayPal\Test\Unit\Pos\Api\Common\_fixtures\TestStruct\Bar;
use Swag\PayPal\Test\Unit\Pos\Api\Common\_fixtures\TestStruct\Foo;

/**
 * @internal
 */
#[Package('checkout')]
class TestStruct extends PosStruct
{
    protected string $id;

    protected Bar $bar;

    /**
     * @var Foo[]
     */
    protected array $foo;

    /**
     * @var Foo[]
     */
    protected array $foos;

    protected object $notExistingClass;

    protected array $notExistingCollectionClass;

    protected function setId(string $id): void
    {
        $this->id = $id;
    }

    protected function setBar(Bar $bar): void
    {
        $this->bar = $bar;
    }

    /**
     * @param Foo[] $foo
     */
    protected function setFoo(array $foo): void
    {
        $this->foo = $foo;
    }

    /**
     * @param Foo[] $foos
     */
    protected function setFoos(array $foos): void
    {
        $this->foos = $foos;
    }

    protected function setNotExistingClass(object $notExistingClass): void
    {
        $this->notExistingClass = $notExistingClass;
    }

    protected function setNotExistingCollectionClass(array $notExistingCollectionClass): void
    {
        $this->notExistingCollectionClass = $notExistingCollectionClass;
    }
}
