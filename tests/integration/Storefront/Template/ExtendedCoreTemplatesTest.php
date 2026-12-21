<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Integration\Storefront\Template;

use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Swag\PayPal\Diagnostics\Twig\Inheritance\TemplateChainLoader;
use Swag\PayPal\Diagnostics\Twig\Parser\TemplateStructure;
use Swag\PayPal\Diagnostics\Twig\Parser\TwigTemplateParser;
use Symfony\Component\Finder\Finder;
use Twig\Environment;
use Twig\Source;

/**
 * A block Shopware renames or removes takes the plugin's content with it without any error, so this test compares
 * the plugin's templates with the ones of the installed Shopware version. Nothing is rendered.
 *
 * @internal
 */
#[Package('checkout')]
class ExtendedCoreTemplatesTest extends TestCase
{
    use KernelTestBehaviour;

    private const VIEWS = __DIR__ . '/../../../../src/Resources/views/';

    /**
     * Removed with Shopware 6.7. The plugin keeps its deprecated blocks inside them until v11.0.0.
     */
    private const BLOCKS_SHOPWARE_REMOVED = [
        'page_checkout_change_payment_form_redirect',
        'page_checkout_change_shipping_form_redirect',
    ];

    private Environment $twig;

    private TwigTemplateParser $parser;

    /**
     * @var array<string, array<string, true>>
     */
    private array $coreBlocks = [];

    protected function setUp(): void
    {
        $twig = static::getContainer()->get('twig');
        static::assertInstanceOf(Environment::class, $twig);
        $this->twig = $twig;
        $this->parser = new TwigTemplateParser($twig);

        if (!$twig->getLoader()->exists('@Storefront/storefront/base.html.twig')) {
            static::markTestSkipped('The plugin\'s templates extend the ones of the Storefront');
        }
    }

    public function testEveryBlockThePluginExtendsExistsInShopwaresTemplate(): void
    {
        $extended = 0;
        $missing = [];
        $knownMissing = [];

        foreach ($this->pluginTemplates() as $path => $source) {
            $coreTemplate = $this->extendedCoreTemplate($source);
            if ($coreTemplate === null) {
                continue;
            }

            $coreBlocks = $this->blocksOf($coreTemplate);
            foreach ($this->parser->parse($source)->blocks as $block) {
                // blocks inside another block of the plugin are the plugin's own
                if ($block->parentBlock !== null) {
                    continue;
                }

                ++$extended;
                if (isset($coreBlocks[$block->name])) {
                    continue;
                }

                if (\in_array($block->name, self::BLOCKS_SHOPWARE_REMOVED, true)) {
                    $knownMissing[] = $block->name;
                } else {
                    $missing[] = \sprintf('%s: block "%s" is not part of %s', $path, $block->name, $coreTemplate);
                }
            }
        }

        static::assertSame([], $missing);
        static::assertSame(self::BLOCKS_SHOPWARE_REMOVED, $knownMissing);
        static::assertGreaterThan(0, $extended);
    }

    public function testEveryTemplateThePluginRefersToExists(): void
    {
        $references = 0;
        $missing = [];

        foreach ($this->pluginTemplates() as $path => $source) {
            \preg_match_all('/[\'"](@\w+\/[^\'"]+\.twig)[\'"]/', $source->getCode(), $matches);
            foreach ($matches[1] as $template) {
                ++$references;
                if (!$this->twig->getLoader()->exists($template)) {
                    $missing[] = \sprintf('%s: %s', $path, $template);
                }
            }
        }

        static::assertSame([], $missing);
        static::assertGreaterThan(0, $references);
    }

    /**
     * @return iterable<string, Source>
     */
    private function pluginTemplates(): iterable
    {
        foreach ((new Finder())->files()->in(self::VIEWS)->name('*.twig')->sortByName() as $file) {
            $path = $file->getRelativePathname();

            yield $path => $this->twig->getLoader()->getSourceContext('@' . TemplateChainLoader::PLUGIN_NAMESPACE . '/' . $path);
        }
    }

    /**
     * `sw_extends` continues with the next template of the same path, which another extension may provide. The
     * blocks the plugin relies on are the ones of Shopware's template.
     */
    private function extendedCoreTemplate(Source $source): ?string
    {
        if (!\preg_match('/\{%\s*sw_extends\s*(?:\{\s*template:\s*)?[\'"](@\w+\/[^\'"]+)[\'"]/', $source->getCode(), $match)) {
            return null;
        }

        return $match[1];
    }

    /**
     * @return array<string, true> the blocks of the template and of the templates it extends or uses
     */
    private function blocksOf(string $template): array
    {
        if (isset($this->coreBlocks[$template])) {
            return $this->coreBlocks[$template];
        }

        $this->coreBlocks[$template] = [];
        $source = $this->twig->getLoader()->getSourceContext($template);
        $structure = $this->parser->parse($source);
        $blocks = \array_fill_keys(\array_keys($structure->blocks), true);

        $namespace = TemplateStructure::namespaceOf($template);
        foreach ([$this->extendedCoreTemplate($source), ...$structure->uses] as $related) {
            if ($related === null) {
                continue;
            }

            // parsing resolves the names to the next template of the inheritance chain, which may be the plugin's
            $related = \sprintf('@%s/%s', TemplateStructure::namespaceOf($related) === TemplateChainLoader::PLUGIN_NAMESPACE ? $namespace : TemplateStructure::namespaceOf($related), TemplateStructure::pathOf($related));
            $blocks += $this->blocksOf($related);
        }

        return $this->coreBlocks[$template] = $blocks;
    }
}
