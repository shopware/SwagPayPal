<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Diagnostics\Twig\Override;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Swag\PayPal\Diagnostics\Twig\Inheritance\TemplateChain;
use Swag\PayPal\Diagnostics\Twig\Override\TemplateOverride;
use Swag\PayPal\Diagnostics\Twig\Override\TemplateOverrideAnalyzer;
use Swag\PayPal\Diagnostics\Twig\Override\TemplateOverrideType;
use Swag\PayPal\Diagnostics\Twig\Parser\ParentCall;
use Swag\PayPal\Diagnostics\Twig\Parser\TwigTemplateParser;
use Twig\Environment;
use Twig\Source;

/**
 * Every case directory of `_fixtures` holds the templates above the plugin as `<position>-<Namespace>.html.twig`, the most derived first.
 * `SwagPayPal.html.twig` and `Storefront.html.twig` replace the shared ones of `_fixtures` for the plugin and the template below it.
 * `ancestor-<name>.html.twig` are the templates the one below the plugin extends or uses, nearest first; a case that has some replaces all shared ones.
 *
 * @phpstan-type Expected list<array{TemplateOverrideType, string, ?string, int, array<string, string>}>
 *
 * @internal
 */
#[Package('checkout')]
#[CoversClass(TemplateOverrideAnalyzer::class)]
#[CoversClass(TwigTemplateParser::class)]
class TemplateOverrideFixturesTest extends TestCase
{
    use KernelTestBehaviour;

    private const FIXTURES = __DIR__ . '/../_fixtures';

    private const PATH = 'storefront/page/checkout/confirm/index.html.twig';

    private const ASIDE = 'page_checkout_aside_actions';

    private const SUBMIT = 'page_checkout_confirm_form_submit';

    private const CHECKED = ['page_checkout_confirm_form_submit_paypal_container' => 'checkout_buttons'];

    /**
     * Cases that only differ in the body of the block `page_checkout_confirm_form_submit` in the theme
     */
    private const PARENT_RULES = [
        'parent-expression-ternary' => ParentCall::Conditional,
        'parent-expression-ternary-else' => ParentCall::Conditional,
        'parent-expression-elvis' => ParentCall::Conditional,
        'parent-expression-null-coalescing' => ParentCall::Conditional,
        'parent-expression-and' => ParentCall::Conditional,
        'parent-expression-or' => ParentCall::Conditional,
        'parent-expression-nested-in-a-filter' => ParentCall::Conditional,
        'parent-every-branch-of-an-if' => ParentCall::Always,
        'parent-both-branches-of-an-if' => ParentCall::Always,
        'parent-if-without-else' => ParentCall::Conditional,
        'parent-a-branch-without-it' => ParentCall::Conditional,
        'parent-the-else-without-it' => ParentCall::Conditional,
        'parent-only-the-else' => ParentCall::Conditional,
        'parent-an-empty-branch' => ParentCall::Conditional,
        'parent-no-branch' => ParentCall::None,
        'parent-no-branch-without-else' => ParentCall::None,
        'parent-nested-ifs-with-else' => ParentCall::Always,
        'parent-nested-if-without-else' => ParentCall::Conditional,
        'parent-a-later-condition' => ParentCall::Conditional,
        'parent-before-the-if' => ParentCall::Always,
        'parent-both-sides-of-a-ternary' => ParentCall::Always,
        'parent-one-side-of-a-ternary' => ParentCall::Conditional,
        'parent-the-condition-of-a-ternary' => ParentCall::Always,
        'parent-both-sides-of-a-ternary-in-an-if' => ParentCall::Always,
        'parent-the-left-of-an-elvis' => ParentCall::Always,
        'parent-both-sides-of-an-and' => ParentCall::Always,
        'parent-the-right-of-an-or' => ParentCall::Conditional,
        'parent-every-branch-of-an-if-in-a-loop' => ParentCall::Conditional,
        'parent-a-loop-without-an-else' => ParentCall::Conditional,
        'parent-a-loop-with-an-else-and-both-calls' => ParentCall::Always,
        'parent-a-loop-with-an-else-and-only-the-body' => ParentCall::Conditional,
        'parent-a-loop-with-an-else-and-only-the-else' => ParentCall::Conditional,
        'parent-a-loop-with-an-empty-else' => ParentCall::Conditional,
        'parent-a-loop-with-an-else-and-no-call' => ParentCall::None,
        'parent-a-loop-with-an-else-in-an-if' => ParentCall::Conditional,
        'parent-a-loop-with-an-else-and-a-call-in-the-other-branch' => ParentCall::Always,
        'parent-captured-by-set' => ParentCall::Always,
        'parent-after-a-conditional-one' => ParentCall::Always,
    ];

    private TemplateOverrideAnalyzer $analyzer;

    protected function setUp(): void
    {
        $this->analyzer = new TemplateOverrideAnalyzer(new TwigTemplateParser($this->getTwig()));
    }

    /**
     * @param Expected $expected
     */
    #[DataProvider('provideCases')]
    public function testReportsTheOverridesOfTheCase(string $case, array $expected): void
    {
        $overrides = $this->analyzer->analyze($this->loadChain($case));

        static::assertSame($expected, \array_map(
            static fn (TemplateOverride $override) => [$override->type, $override->namespace, $override->block, $override->line, $override->affectedBlocks],
            $overrides,
        ));
    }

    /**
     * @return iterable<string, array{string, Expected}>
     */
    public static function provideCases(): iterable
    {
        yield 'nothing-above-the-plugin' => ['nothing-above-the-plugin', []];
        yield 'missing-parent-on-checked-block' => ['missing-parent-on-checked-block', [self::hidden(TemplateOverrideType::MissingParent, 'Theme', 'page_checkout_confirm_form_submit_paypal_container', 3)]];
        yield 'missing-parent-on-surrounding-block' => ['missing-parent-on-surrounding-block', [self::hidden(TemplateOverrideType::MissingParent, 'Theme', self::ASIDE, 3)]];
        yield 'missing-parent-in-extension-between-plugin-and-theme' => ['missing-parent-in-extension-between-plugin-and-theme', [self::hidden(TemplateOverrideType::MissingParent, 'Extension', self::SUBMIT, 3)]];
        yield 'unchecked-block-overridden-without-parent' => ['unchecked-block-overridden-without-parent', []];
        yield 'parent-called-by-theme' => ['parent-called-by-theme', []];
        yield 'surrounding-block-redeclares-checked-parent-block' => ['surrounding-block-redeclares-checked-parent-block', []];
        yield 'conditional-parent' => ['conditional-parent', [self::hidden(TemplateOverrideType::ConditionalParent, 'Theme', self::SUBMIT, 3)]];
        yield 'conditional-block' => ['conditional-block', [self::hidden(TemplateOverrideType::ConditionalBlock, 'Theme', self::ASIDE, 3)]];
        yield 'conditional-block-rendered-through-unconditional-parent' => ['conditional-block-rendered-through-unconditional-parent', []];
        yield 'conditional-block-rendered-through-unconditional-parent-without-own-parent' => ['conditional-block-rendered-through-unconditional-parent-without-own-parent', [self::hidden(TemplateOverrideType::MissingParent, 'Theme', self::SUBMIT, 6)]];
        yield 'conditional-block-without-own-parent' => ['conditional-block-without-own-parent', [self::hidden(TemplateOverrideType::MissingParent, 'Theme', self::SUBMIT, 5)]];
        yield 'conditional-block-and-parent-in-the-else' => ['conditional-block-and-parent-in-the-else', []];
        yield 'parent-and-conditional-block-above-a-replaced-block' => ['parent-and-conditional-block-above-a-replaced-block', [self::hidden(TemplateOverrideType::MissingParent, 'Extension', self::ASIDE, 3)]];
        yield 'parent-and-conditional-block-in-the-else-above-a-replaced-block' => ['parent-and-conditional-block-in-the-else-above-a-replaced-block', [self::hidden(TemplateOverrideType::MissingParent, 'Extension', self::ASIDE, 3)]];
        yield 'block-function-renders-the-checked-block' => ['block-function-renders-the-checked-block', []];
        yield 'block-function-renders-the-checked-block-in-an-if' => ['block-function-renders-the-checked-block-in-an-if', [self::hidden(TemplateOverrideType::ConditionalBlock, 'Theme', self::ASIDE, 3)]];
        yield 'block-function-in-a-wrapper-renders-the-checked-block' => ['block-function-in-a-wrapper-renders-the-checked-block', []];
        yield 'block-function-in-a-wrapper-in-an-if' => ['block-function-in-a-wrapper-in-an-if', [self::hidden(TemplateOverrideType::ConditionalBlock, 'Theme', 'theme_wrapper', 4)]];
        yield 'block-function-calls-a-wrapper-of-another-template' => ['block-function-calls-a-wrapper-of-another-template', []];
        yield 'block-function-calls-a-top-level-wrapper-of-the-same-template' => ['block-function-calls-a-top-level-wrapper-of-the-same-template', []];
        yield 'block-function-calls-a-wrapper-without-the-checked-block' => ['block-function-calls-a-wrapper-without-the-checked-block', [self::hidden(TemplateOverrideType::MissingParent, 'Theme', self::ASIDE, 3)]];
        yield 'sw-block-function-renders-the-checked-block' => ['sw-block-function-renders-the-checked-block', []];
        yield 'block-function-in-a-defined-test' => ['block-function-in-a-defined-test', [self::hidden(TemplateOverrideType::MissingParent, 'Theme', self::ASIDE, 3)]];
        yield 'missing-parent-on-a-block-of-the-storefront-parent-template' => ['missing-parent-on-a-block-of-the-storefront-parent-template', [self::hidden(TemplateOverrideType::MissingParent, 'Theme', 'page_checkout_aside_container', 3)]];
        yield 'missing-parent-on-a-block-of-a-used-template' => ['missing-parent-on-a-block-of-a-used-template', [self::hidden(TemplateOverrideType::MissingParent, 'Theme', 'page_checkout_aside_container', 3)]];
        yield 'conditional-block-with-conditional-outer-parent' => ['conditional-block-with-conditional-outer-parent', [self::hidden(TemplateOverrideType::ConditionalBlock, 'Theme', self::ASIDE, 3)]];
        yield 'template-replaced-without-extends' => ['template-replaced-without-extends', [self::hidden(TemplateOverrideType::TemplateReplaced, 'Theme', null, 0)]];
        yield 'template-replaced-by-extending-another-template' => ['template-replaced-by-extending-another-template', [self::hidden(TemplateOverrideType::TemplateReplaced, 'Theme', null, 1)]];
        yield 'template-replaced-only-the-replacing-template-is-reported' => ['template-replaced-only-the-replacing-template-is-reported', [self::hidden(TemplateOverrideType::TemplateReplaced, 'Theme', null, 0)]];
        yield 'plugin-template-skipped' => ['plugin-template-skipped', [self::hidden(TemplateOverrideType::PluginTemplateSkipped, 'Theme', null, 1)]];
        yield 'twig-extends-of-the-plugin-template-skips-the-templates-in-between' => ['twig-extends-of-the-plugin-template-skips-the-templates-in-between', []];
        yield 'dynamic-extends' => ['dynamic-extends', [self::hidden(TemplateOverrideType::DynamicExtends, 'Theme', null, 1)]];
        yield 'unreadable' => ['unreadable', [[TemplateOverrideType::Unreadable, 'Theme', null, 2, []]]];
        yield 'unreadable-missing-included-template' => ['unreadable-missing-included-template', [[TemplateOverrideType::Unreadable, 'Theme', null, -1, []]]];
        yield 'unreadable-extends-without-a-template' => ['unreadable-extends-without-a-template', [[TemplateOverrideType::Unreadable, 'Theme', null, -1, []]]];
        yield 'wrapper-block-overridden-without-parent' => ['wrapper-block-overridden-without-parent', [self::hidden(TemplateOverrideType::MissingParent, 'Theme', 'extension_wrapper', 3)]];
        yield 'wrapper-block-overridden-with-parent' => ['wrapper-block-overridden-with-parent', []];
        yield 'other-scope-is-ignored' => ['other-scope-is-ignored', []];
        yield 'plugin-template-without-checked-blocks' => ['plugin-template-without-checked-blocks', []];

        foreach (self::PARENT_RULES as $case => $parentCall) {
            yield $case => [$case, match ($parentCall) {
                ParentCall::Always => [],
                ParentCall::Conditional => [self::hidden(TemplateOverrideType::ConditionalParent, 'Theme', self::SUBMIT, 3)],
                ParentCall::None => [self::hidden(TemplateOverrideType::MissingParent, 'Theme', self::SUBMIT, 3)],
            }];
        }
    }

    public function testEveryFixtureHasACase(): void
    {
        $directories = \array_map('basename', \glob(self::FIXTURES . '/*', \GLOB_ONLYDIR) ?: []);
        $cases = \array_map(static fn (array $case) => $case[0], \iterator_to_array(self::provideCases(), false));

        static::assertEqualsCanonicalizing($directories, $cases);
    }

    /**
     * @return array{TemplateOverrideType, string, ?string, int, array<string, string>}
     */
    private static function hidden(TemplateOverrideType $type, string $namespace, ?string $block, int $line): array
    {
        return [$type, $namespace, $block, $line, self::CHECKED];
    }

    private function loadChain(string $case): TemplateChain
    {
        $directory = self::FIXTURES . '/' . $case;

        $above = \glob($directory . '/[0-9]*-*.html.twig') ?: [];
        \sort($above, \SORT_NATURAL);

        return new TemplateChain(
            self::PATH,
            \array_map(fn (string $file) => $this->source($file, (string) \preg_replace('/^\d+-|\.html\.twig$/', '', \basename($file))), $above),
            $this->source($this->find($case, 'SwagPayPal'), 'SwagPayPal'),
            [$this->source($this->find($case, 'Storefront'), 'Storefront')],
            \array_map(fn (string $file) => $this->source($file, 'Storefront'), $this->findAncestors($case)),
        );
    }

    /**
     * @return list<string>
     */
    private function findAncestors(string $case): array
    {
        $files = \glob(self::FIXTURES . '/' . $case . '/ancestor-*.html.twig') ?: \glob(self::FIXTURES . '/ancestor-*.html.twig') ?: [];
        \sort($files, \SORT_NATURAL);

        return $files;
    }

    private function find(string $case, string $namespace): string
    {
        $file = self::FIXTURES . '/' . $case . '/' . $namespace . '.html.twig';

        return \is_file($file) ? $file : self::FIXTURES . '/' . $namespace . '.html.twig';
    }

    private function source(string $file, string $namespace): Source
    {
        $code = \file_get_contents($file);
        static::assertIsString($code);

        return new Source($code, '@' . $namespace . '/' . self::PATH, $file);
    }

    private function getTwig(): Environment
    {
        $twig = static::getContainer()->get('twig');
        static::assertInstanceOf(Environment::class, $twig);

        return $twig;
    }
}
