<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Unit;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Swag\PayPal\Test\Unit\Util\Log\PayPalLogTrait;
use Symfony\Component\Finder\Finder;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversNothing]
class TestSuiteLayoutTest extends TestCase
{
    private const RULE_FIXTURES_WITH_OWN_NAMESPACES = 'DevOps/StaticAnalyze/PHPStan/Rules/data';

    private const ALLOWED_UNIT_TEST_TRAITS = [PayPalLogTrait::class];

    public function testEveryTestBelongsToATestSuite(): void
    {
        $finder = (new Finder())
            ->in(\dirname(__DIR__))
            ->exclude(['unit', 'integration', 'acceptance'])
            ->files()
            ->name('*Test.php');

        $outsideOfSuites = \array_map(static fn ($file) => $file->getRelativePathname(), \iterator_to_array($finder, false));

        static::assertSame([], $outsideOfSuites, 'PHPUnit only runs tests in tests/unit and tests/integration');
    }

    public function testNamespaceMatchesSuiteDirectory(): void
    {
        $mismatches = [];
        foreach (['unit' => 'Unit', 'integration' => 'Integration'] as $directory => $namespace) {
            $finder = (new Finder())->in(\dirname(__DIR__) . '/' . $directory)->exclude(self::RULE_FIXTURES_WITH_OWN_NAMESPACES)->files()->name('*.php')->notName('TestBootstrap.php');

            foreach ($finder as $file) {
                $expected = \rtrim('Swag\PayPal\Test\\' . $namespace . '\\' . \str_replace('/', '\\', $file->getRelativePath()), '\\');
                if (!\str_contains($file->getContents(), 'namespace ' . $expected . ';')) {
                    $mismatches[] = $directory . '/' . $file->getRelativePathname();
                }
            }
        }

        static::assertSame([], $mismatches, 'Tests are namespaced Swag\PayPal\Test\Unit\… or Swag\PayPal\Test\Integration\… following their path');
    }

    public function testEveryTestCaseFileEndsInTest(): void
    {
        $misnamed = [];
        foreach (['unit' => 'Unit', 'integration' => 'Integration'] as $directory => $namespace) {
            $finder = (new Finder())->in(\dirname(__DIR__) . '/' . $directory)->exclude(self::RULE_FIXTURES_WITH_OWN_NAMESPACES)->files()->name('*.php')->notName(['*Test.php', 'TestBootstrap.php']);

            foreach ($finder as $file) {
                $class = 'Swag\PayPal\Test\\' . $namespace . '\\' . \str_replace(['/', '.php'], ['\\', ''], $file->getRelativePathname());
                if (\class_exists($class) && \is_subclass_of($class, TestCase::class) && !(new \ReflectionClass($class))->isAbstract()) {
                    $misnamed[] = $directory . '/' . $file->getRelativePathname();
                }
            }
        }

        static::assertSame([], $misnamed, 'PHPUnit only runs test cases in files ending in Test.php');
    }

    public function testUnitTestsComposeOnlyAllowedTraits(): void
    {
        $withTraits = [];
        $finder = (new Finder())->in(__DIR__)->exclude(self::RULE_FIXTURES_WITH_OWN_NAMESPACES)->files()->name('*.php')->notName('TestBootstrap.php');

        foreach ($finder as $file) {
            $class = 'Swag\PayPal\Test\Unit\\' . \str_replace(['/', '.php'], ['\\', ''], $file->getRelativePathname());
            if (!\class_exists($class) || !\is_subclass_of($class, TestCase::class)) {
                continue;
            }

            $traits = \array_values(\array_diff((new \ReflectionClass($class))->getTraitNames(), self::ALLOWED_UNIT_TEST_TRAITS));
            if ($traits !== []) {
                $withTraits[$file->getRelativePathname()] = $traits;
            }
        }

        static::assertSame([], $withTraits, 'Unit tests get fixtures from static fixture classes and doubles from Stub/ folders; traits are only for the behaviours in ALLOWED_UNIT_TEST_TRAITS');
    }
}
