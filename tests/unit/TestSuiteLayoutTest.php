<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test;

use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Symfony\Component\Finder\Finder;

/**
 * @internal
 */
#[Package('checkout')]
class TestSuiteLayoutTest extends TestCase
{
    public function testEveryTestBelongsToATestSuite(): void
    {
        $finder = (new Finder())
            ->in(\dirname(__DIR__))
            ->exclude(['unit', 'integration', 'DevOps', 'acceptance'])
            ->files()
            ->name('*Test.php');

        $outsideOfSuites = \array_map(static fn ($file) => $file->getRelativePathname(), \iterator_to_array($finder, false));

        static::assertSame([], $outsideOfSuites, 'PHPUnit only runs tests in tests/unit and tests/integration');
    }
}
