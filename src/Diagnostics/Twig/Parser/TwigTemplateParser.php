<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Diagnostics\Twig\Parser;

use Shopware\Core\Framework\Log\Package;
use Twig\Environment;
use Twig\Error\Error;
use Twig\Error\SyntaxError;
use Twig\Node\BlockNode;
use Twig\Node\BlockReferenceNode;
use Twig\Node\Expression\Binary\AndBinary;
use Twig\Node\Expression\Binary\ElvisBinary;
use Twig\Node\Expression\Binary\NullCoalesceBinary;
use Twig\Node\Expression\Binary\OrBinary;
use Twig\Node\Expression\BlockReferenceExpression;
use Twig\Node\Expression\ConditionalExpression;
use Twig\Node\Expression\ConstantExpression;
use Twig\Node\Expression\ParentExpression;
use Twig\Node\Expression\Ternary\ConditionalTernary;
use Twig\Node\Expression\Test\DefinedTest;
use Twig\Node\ForNode;
use Twig\Node\IfNode;
use Twig\Node\Node;
use Twig\Source;
use Twig\Token;
use Twig\TokenStream;

/**
 * `sw_extends` skips templates whose scopes don't match the request, so they come back without blocks.
 *
 * @internal
 */
#[Package('checkout')]
class TwigTemplateParser
{
    // Twig drops comments while lexing, so the markers are read from the source
    private const MARKER_PATTERN = '/\{#-?\s*@diagnostics\s+([a-z0-9_]+)\s*-?#\}\s*\{%-?\s*block\s+([A-Za-z0-9_]+)/';

    // Which classes Twig parses the operators to depends on its version, so classes it lacks are no error.
    private const TERNARY_EXPRESSIONS = [
        ConditionalExpression::class,
        ConditionalTernary::class,
    ];

    // Evaluate their right operand only sometimes.
    private const SHORT_CIRCUIT_EXPRESSIONS = [
        ElvisBinary::class,
        NullCoalesceBinary::class,
        AndBinary::class,
        OrBinary::class,
    ];

    public function __construct(private readonly Environment $twig)
    {
    }

    public function parse(Source $source): TemplateStructure
    {
        try {
            $stream = $this->twig->tokenize($source);

            // Read before parsing, Shopware replaces `sw_extends` by `extends` while parsing
            [$extendsTag, $extendsLine] = $this->findExtendsTag($stream);

            $module = $this->twig->parse($stream);
        } catch (Error $error) {
            // Shopware's token parsers throw loader errors without the source, like Twig does in `Environment::compileSource()`
            $error->setSourceContext($source);

            throw $error;
        } catch (\Exception $exception) {
            // Shopware's exceptions, e.g. of a `sw_extends` without a template, aren't Twig errors
            throw new SyntaxError(\sprintf('An exception has been thrown during the compilation of a template ("%s").', $exception->getMessage()), -1, $source, $exception);
        }

        $parent = $module->hasNode('parent') ? $module->getNode('parent') : null;

        return new TemplateStructure(
            name: $source->getName(),
            file: $source->getPath() === '' ? null : $source->getPath(),
            extendsTag: $parent === null ? null : $extendsTag,
            extendsTarget: $this->readString($parent),
            extendsLine: $extendsLine,
            blocks: $this->readBlocks($module),
            checkedBlocks: $this->readCheckedBlocks($source->getCode()),
            uses: $this->readUses($module),
        );
    }

    /**
     * @return array<string, BlockDefinition>
     */
    private function readBlocks(Node $module): array
    {
        $blocks = [];
        foreach ($module->getNode('blocks') as $name => $node) {
            $block = $node instanceof BlockNode ? $node : $this->findBlockNode($node);
            if ($block !== null) {
                $blocks[(string) $name] = $block;
            }
        }

        $nested = \array_map(fn (BlockNode $block) => $this->findNestedBlocks($block->getNode('body')), $blocks);

        $parentBlocks = [];
        foreach ($nested as $outer => $inners) {
            foreach ($inners as $inner) {
                $parentBlocks[$inner] ??= $outer;
            }
        }

        $definitions = [];
        foreach ($blocks as $name => $block) {
            $body = $block->getNode('body');

            $renderedBlocks = [];
            foreach ([...$nested[$name], ...$this->findBlockCalls($body)] as $rendered) {
                $renderedBlocks[$rendered] = $this->findParentCall($body, alsoRendering: $rendered);
            }

            $definitions[$name] = new BlockDefinition($name, $block->getTemplateLine(), $parentBlocks[$name] ?? null, $this->findParentCall($body), $renderedBlocks);
        }

        return $definitions;
    }

    /**
     * @return list<string>
     */
    private function readUses(Node $module): array
    {
        $uses = [];
        foreach ($module->getNode('traits') as $trait) {
            $uses[] = $this->readString($trait->getNode('template'));
        }

        return \array_values(\array_filter($uses));
    }

    private function readString(?Node $node): ?string
    {
        $value = $node instanceof ConstantExpression ? $node->getAttribute('value') : null;

        return \is_string($value) ? $value : null;
    }

    /**
     * @return array<string, string>
     */
    private function readCheckedBlocks(string $code): array
    {
        \preg_match_all(self::MARKER_PATTERN, $code, $matches, \PREG_SET_ORDER);

        $checkedBlocks = [];
        foreach ($matches as [, $feature, $block]) {
            $checkedBlocks[$block] = $feature;
        }

        return $checkedBlocks;
    }

    /**
     * @return array{0: TemplateStructure::TAG_*, 1: int}
     */
    private function findExtendsTag(TokenStream $stream): array
    {
        for ($offset = 0; !($token = $stream->look($offset))->test(Token::EOF_TYPE); ++$offset) {
            if (!$token->test(Token::BLOCK_START_TYPE)) {
                continue;
            }

            $tag = $stream->look($offset + 1);
            if ($tag->test(Token::NAME_TYPE, TemplateStructure::TAG_SW_EXTENDS)) {
                return [TemplateStructure::TAG_SW_EXTENDS, $tag->getLine()];
            }

            if ($tag->test(Token::NAME_TYPE, TemplateStructure::TAG_EXTENDS)) {
                return [TemplateStructure::TAG_EXTENDS, $tag->getLine()];
            }
        }

        return [TemplateStructure::TAG_EXTENDS, 0];
    }

    private function findBlockNode(Node $node): ?BlockNode
    {
        foreach ($node as $child) {
            if ($child instanceof BlockNode) {
                return $child;
            }
        }

        return null;
    }

    /**
     * @param string|null $alsoRendering a block whose rendering counts like a `parent()` call
     */
    private function findParentCall(Node $node, ?string $alsoRendering = null): ParentCall
    {
        // `block('name') is defined` only tests the block
        if ($node instanceof DefinedTest) {
            return ParentCall::None;
        }

        if ($node instanceof ParentExpression || ($alsoRendering !== null && $this->rendersBlock($node, $alsoRendering))) {
            return ParentCall::Always;
        }

        if ($node instanceof IfNode) {
            return $this->findParentCallInIf($node, $alsoRendering);
        }

        if ($node instanceof ForNode) {
            return $this->findParentCallInFor($node, $alsoRendering);
        }

        $find = fn (Node $child): ParentCall => $this->findParentCall($child, $alsoRendering);
        $children = \array_values(\iterator_to_array($node));

        if ($this->isInstanceOfAny($node, self::TERNARY_EXPRESSIONS) && \count($children) === 3) {
            // the operands are named by the Twig version, but always in the order test, left, right
            return $this->inSequence([
                $find($children[0]),
                $this->inAlternatives([$find($children[1]), $find($children[2])]),
            ]);
        }

        if ($this->isInstanceOfAny($node, self::SHORT_CIRCUIT_EXPRESSIONS) && $node->hasNode('left') && $node->hasNode('right')) {
            return $this->inSequence([$find($node->getNode('left')), $this->conditional($find($node->getNode('right')))]);
        }

        return $this->inSequence(\array_map($find, $children));
    }

    private function findParentCallInFor(ForNode $node, ?string $alsoRendering): ParentCall
    {
        $find = fn (Node $child): ParentCall => $this->findParentCall($child, $alsoRendering);

        // Twig before 3.19 has no ForElseNode, so the node is read by its name
        if (!$node->hasNode('else')) {
            return $this->conditional($this->inSequence(\array_map($find, \array_values(\iterator_to_array($node)))));
        }

        // the body runs for a non-empty sequence, the else for an empty one
        $others = \array_diff_key(\iterator_to_array($node), ['body' => true, 'else' => true]);
        $loop = $this->inAlternatives([$find($node->getNode('body')), $find($node->getNode('else'))]);

        return $this->inSequence([$this->conditional($this->inSequence(\array_map($find, \array_values($others)))), $loop]);
    }

    private function findParentCallInIf(IfNode $node, ?string $alsoRendering): ParentCall
    {
        // conditions and bodies alternate, the body of an empty last branch has no node
        $tests = \array_values(\iterator_to_array($node->getNode('tests')));

        $calls = [];
        $branches = [$node->hasNode('else') ? $this->findParentCall($node->getNode('else'), $alsoRendering) : ParentCall::None];
        foreach ($tests as $index => $test) {
            $call = $this->findParentCall($test, $alsoRendering);
            if ($index % 2 === 1) {
                $branches[] = $call;
            } else {
                // only the first condition is always evaluated
                $calls[] = $index === 0 ? $call : $this->conditional($call);
            }
        }

        if (\count($tests) % 2 === 1) {
            $branches[] = ParentCall::None;
        }

        return $this->inSequence([...$calls, $this->inAlternatives($branches)]);
    }

    private function rendersBlock(Node $node, string $block): bool
    {
        return ($node instanceof BlockReferenceNode && $node->getAttribute('name') === $block)
            || ($node instanceof BlockReferenceExpression && $this->getBlockCallName($node) === $block);
    }

    /**
     * Only `block('name')` and `sw_block('name')` of the current template, with a constant name
     */
    private function getBlockCallName(BlockReferenceExpression $node): ?string
    {
        return $node->hasNode('template') ? null : $this->readString($node->getNode('name'));
    }

    /**
     * @param list<ParentCall> $calls evaluated one after another
     */
    private function inSequence(array $calls): ParentCall
    {
        return match (true) {
            \in_array(ParentCall::Always, $calls, true) => ParentCall::Always,
            \in_array(ParentCall::Conditional, $calls, true) => ParentCall::Conditional,
            default => ParentCall::None,
        };
    }

    /**
     * @param non-empty-list<ParentCall> $calls of which only one is evaluated
     */
    private function inAlternatives(array $calls): ParentCall
    {
        $has = static fn (ParentCall $wanted): bool => \in_array($wanted, $calls, true);

        return match (true) {
            !$has(ParentCall::None) && !$has(ParentCall::Conditional) => ParentCall::Always,
            !$has(ParentCall::Always) && !$has(ParentCall::Conditional) => ParentCall::None,
            default => ParentCall::Conditional,
        };
    }

    private function conditional(ParentCall $call): ParentCall
    {
        return $call === ParentCall::None ? ParentCall::None : ParentCall::Conditional;
    }

    /**
     * @param list<class-string> $classes
     */
    private function isInstanceOfAny(Node $node, array $classes): bool
    {
        foreach ($classes as $class) {
            if ($node instanceof $class) {
                return true;
            }
        }

        return false;
    }

    /**
     * Nested blocks aren't part of a block's body, Twig puts a reference to them there.
     *
     * @return list<string>
     */
    private function findNestedBlocks(Node $node): array
    {
        if ($node instanceof BlockReferenceNode) {
            return [(string) $node->getAttribute('name')];
        }

        $nested = [];
        foreach ($node as $child) {
            $nested = [...$nested, ...$this->findNestedBlocks($child)];
        }

        return $nested;
    }

    /**
     * @return list<string>
     */
    private function findBlockCalls(Node $node): array
    {
        if ($node instanceof DefinedTest) {
            return [];
        }

        $calls = [];
        foreach ($node as $child) {
            $calls = [...$calls, ...$this->findBlockCalls($child)];
        }

        if ($node instanceof BlockReferenceExpression && ($name = $this->getBlockCallName($node)) !== null) {
            $calls[] = $name;
        }

        return $calls;
    }
}
