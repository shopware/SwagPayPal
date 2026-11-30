<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Diagnostics\Twig\Parser;

use Shopware\Core\Framework\Log\Package;
use Twig\Environment;
use Twig\Node\BlockNode;
use Twig\Node\BlockReferenceNode;
use Twig\Node\Expression\Binary\AndBinary;
use Twig\Node\Expression\Binary\ElvisBinary;
use Twig\Node\Expression\Binary\NullCoalesceBinary;
use Twig\Node\Expression\Binary\OrBinary;
use Twig\Node\Expression\ConditionalExpression;
use Twig\Node\Expression\ConstantExpression;
use Twig\Node\Expression\ParentExpression;
use Twig\Node\Expression\Ternary\ConditionalTernary;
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
        $stream = $this->twig->tokenize($source);

        // Read before parsing, Shopware replaces `sw_extends` by `extends` while parsing
        [$extendsTag, $extendsLine] = $this->findExtendsTag($stream);

        $module = $this->twig->parse($stream);

        $parent = $module->hasNode('parent') ? $module->getNode('parent') : null;
        $extendsTarget = $parent instanceof ConstantExpression && \is_string($parent->getAttribute('value')) ? $parent->getAttribute('value') : null;

        $blockNodes = [];
        foreach ($module->getNode('blocks') as $name => $node) {
            $block = $node instanceof BlockNode ? $node : $this->findBlockNode($node);
            if ($block !== null) {
                $blockNodes[(string) $name] = $block;
            }
        }

        $nesting = [];
        foreach ($blockNodes as $outer => $block) {
            foreach ($this->findNestedBlocks($block->getNode('body')) as $inner => $conditional) {
                $nesting[$inner] ??= [$outer, $conditional];
            }
        }

        $definitions = [];
        foreach ($blockNodes as $name => $block) {
            [$parentBlock, $conditional] = $nesting[$name] ?? [null, false];
            $definitions[$name] = new BlockDefinition($name, $block->getTemplateLine(), $parentBlock, $conditional, $this->findParentCall($block->getNode('body')));
        }

        return new TemplateStructure(
            name: $source->getName(),
            file: $source->getPath() === '' ? null : $source->getPath(),
            extendsTag: $parent === null ? null : $extendsTag,
            extendsTarget: $extendsTarget,
            extendsLine: $extendsLine,
            blocks: $definitions,
            checkedBlocks: $this->readCheckedBlocks($source->getCode()),
        );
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

    private function findParentCall(Node $node): ParentCall
    {
        if ($node instanceof ParentExpression) {
            return ParentCall::Always;
        }

        if ($node instanceof IfNode) {
            return $this->findParentCallInIf($node);
        }

        if ($node instanceof ForNode) {
            return $this->findParentCallInFor($node);
        }

        $children = \array_values(\iterator_to_array($node));

        if ($this->isInstanceOfAny($node, self::TERNARY_EXPRESSIONS) && \count($children) === 3) {
            // the operands are named by the Twig version, but always in the order test, left, right
            return $this->inSequence([
                $this->findParentCall($children[0]),
                $this->inAlternatives([$this->findParentCall($children[1]), $this->findParentCall($children[2])]),
            ]);
        }

        if ($this->isInstanceOfAny($node, self::SHORT_CIRCUIT_EXPRESSIONS) && $node->hasNode('left') && $node->hasNode('right')) {
            return $this->inSequence([$this->findParentCall($node->getNode('left')), $this->conditional($this->findParentCall($node->getNode('right')))]);
        }

        return $this->inSequence(\array_map($this->findParentCall(...), $children));
    }

    private function findParentCallInFor(ForNode $node): ParentCall
    {
        // Twig before 3.19 has no ForElseNode, so the node is read by its name
        if (!$node->hasNode('else')) {
            return $this->conditional($this->inSequence(\array_map($this->findParentCall(...), \array_values(\iterator_to_array($node)))));
        }

        // the body runs for a non-empty sequence, the else for an empty one
        $others = \array_diff_key(\iterator_to_array($node), ['body' => true, 'else' => true]);
        $loop = $this->inAlternatives([$this->findParentCall($node->getNode('body')), $this->findParentCall($node->getNode('else'))]);

        return $this->inSequence([$this->conditional($this->inSequence(\array_map($this->findParentCall(...), \array_values($others)))), $loop]);
    }

    private function findParentCallInIf(IfNode $node): ParentCall
    {
        // conditions and bodies alternate, the body of an empty last branch has no node
        $tests = \array_values(\iterator_to_array($node->getNode('tests')));

        $calls = [];
        $branches = [$node->hasNode('else') ? $this->findParentCall($node->getNode('else')) : ParentCall::None];
        foreach ($tests as $index => $test) {
            $call = $this->findParentCall($test);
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
     * @return array<string, bool> block names mapped to whether they sit inside an `if` or `for`
     */
    private function findNestedBlocks(Node $node, bool $conditional = false): array
    {
        if ($node instanceof BlockReferenceNode) {
            return [(string) $node->getAttribute('name') => $conditional];
        }

        $conditional = $conditional || $node instanceof IfNode || $node instanceof ForNode;

        $nested = [];
        foreach ($node as $child) {
            $nested += $this->findNestedBlocks($child, $conditional);
        }

        return $nested;
    }
}
