<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Diagnostics\Twig\Parser;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Swag\PayPal\Diagnostics\Twig\Parser\ParentCall;
use Swag\PayPal\Diagnostics\Twig\Parser\TemplateStructure;
use Swag\PayPal\Diagnostics\Twig\Parser\TwigTemplateParser;
use Twig\Environment;
use Twig\Error\SyntaxError;
use Twig\Source;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(TwigTemplateParser::class)]
class TwigTemplateParserTest extends TestCase
{
    use KernelTestBehaviour;

    private const EXTENDS = "{% sw_extends '@Storefront/storefront/base.html.twig' %}\n";

    private TwigTemplateParser $parser;

    protected function setUp(): void
    {
        $this->parser = new TwigTemplateParser($this->getTwig());
    }

    public function testReadsNestedBlocksWithTheirLines(): void
    {
        $template = $this->parse(<<<'TWIG'
            {% block page %}
                {% block page_content %}
                    {% block page_content_button %}{% endblock %}
                {% endblock %}
            {% endblock %}
            TWIG);

        static::assertEqualsCanonicalizing(['page', 'page_content', 'page_content_button'], \array_keys($template->blocks));
        static::assertNull($template->blocks['page']->parentBlock);
        static::assertSame('page', $template->blocks['page_content']->parentBlock);
        static::assertSame('page_content', $template->blocks['page_content_button']->parentBlock);
        static::assertSame(3, $template->blocks['page_content_button']->line);
    }

    public function testRecognizesHowABlockCallsParent(): void
    {
        $template = $this->parse(self::EXTENDS . <<<'TWIG'
            {% block always %}<p>{{ parent() }}</p>{% endblock %}
            {% block conditional %}{% if shown %}{{ parent() }}{% endif %}{% endblock %}
            {% block looped %}{% for item in items %}{{ parent() }}{% endfor %}{% endblock %}
            {% block missing %}<p>replaced</p>{% endblock %}
            {% block captured %}{% set content %}{{ parent() }}{% endset %}{{ content|upper }}{% endblock %}
            TWIG);

        static::assertSame(ParentCall::Always, $template->blocks['always']->parentCall);
        static::assertSame(ParentCall::Conditional, $template->blocks['conditional']->parentCall);
        static::assertSame(ParentCall::Conditional, $template->blocks['looped']->parentCall);
        static::assertSame(ParentCall::None, $template->blocks['missing']->parentCall);
        static::assertSame(ParentCall::Always, $template->blocks['captured']->parentCall);
    }

    #[DataProvider('provideConditionalExpressions')]
    public function testParentInAConditionalExpressionIsConditional(string $expression): void
    {
        $template = $this->parse(self::EXTENDS . '{% block content %}{{ ' . $expression . ' }}{% endblock %}');

        static::assertSame(ParentCall::Conditional, $template->blocks['content']->parentCall);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideConditionalExpressions(): iterable
    {
        yield 'ternary' => ['shown ? parent() : ""'];
        yield 'ternary else' => ['shown ? "" : parent()'];
        yield 'elvis' => ['shown ?: parent()'];
        yield 'null coalescing' => ['shown ?? parent()'];
        yield 'and' => ['shown and parent()'];
        yield 'or' => ['shown or parent()'];
        yield 'nested in a filter' => ['(shown ? parent() : "")|upper'];
    }

    #[DataProvider('provideBranches')]
    public function testCombinesTheParentCallsOfTheBranches(string $body, ParentCall $expected): void
    {
        $template = $this->parse(self::EXTENDS . '{% block content %}' . $body . '{% endblock %}');

        static::assertSame($expected, $template->blocks['content']->parentCall);
    }

    /**
     * @return iterable<string, array{string, ParentCall}>
     */
    public static function provideBranches(): iterable
    {
        yield 'every branch of an if' => ['{% if a %}{{ parent() }}{% elseif b %}{{ parent() }}{% else %}{{ parent() }}{% endif %}', ParentCall::Always];
        yield 'both branches of an if' => ['{% if a %}{{ parent() }}{% else %}{{ parent() }}{% endif %}', ParentCall::Always];
        yield 'if without else' => ['{% if a %}{{ parent() }}{% elseif b %}{{ parent() }}{% endif %}', ParentCall::Conditional];
        yield 'a branch without it' => ['{% if a %}{{ parent() }}{% elseif b %}x{% else %}{{ parent() }}{% endif %}', ParentCall::Conditional];
        yield 'the else without it' => ['{% if a %}{{ parent() }}{% else %}x{% endif %}', ParentCall::Conditional];
        yield 'only the else' => ['{% if a %}x{% else %}{{ parent() }}{% endif %}', ParentCall::Conditional];
        yield 'an empty branch' => ['{% if a %}{{ parent() }}{% else %}{% endif %}', ParentCall::Conditional];
        yield 'no branch' => ['{% if a %}x{% else %}y{% endif %}', ParentCall::None];
        yield 'no branch without else' => ['{% if a %}x{% elseif b %}y{% endif %}', ParentCall::None];
        yield 'nested ifs with else' => ['{% if a %}{% if b %}{{ parent() }}{% else %}{{ parent() }}{% endif %}{% else %}{{ parent() }}{% endif %}', ParentCall::Always];
        yield 'nested if without else' => ['{% if a %}{% if b %}{{ parent() }}{% endif %}{% else %}{{ parent() }}{% endif %}', ParentCall::Conditional];
        yield 'a later condition' => ['{% if a %}x{% elseif parent() %}y{% else %}z{% endif %}', ParentCall::Conditional];
        yield 'before the if' => ['{{ parent() }}{% if a %}x{% endif %}', ParentCall::Always];
        yield 'both sides of a ternary' => ['{{ shown ? parent() : parent() }}', ParentCall::Always];
        yield 'one side of a ternary' => ['{{ shown ? parent() : "" }}', ParentCall::Conditional];
        yield 'the condition of a ternary' => ['{{ parent() ? "a" : "b" }}', ParentCall::Always];
        yield 'both sides of a ternary in an if' => ['{% if a %}{{ shown ? parent() : parent() }}{% else %}{{ parent() }}{% endif %}', ParentCall::Always];
        yield 'the left of an elvis' => ['{{ parent() ?: "" }}', ParentCall::Always];
        yield 'both sides of an and' => ['{{ parent() and parent() }}', ParentCall::Always];
        yield 'the right of an or' => ['{{ shown or parent() }}', ParentCall::Conditional];
        yield 'every branch of an if in a loop' => ['{% for i in items %}{% if a %}{{ parent() }}{% else %}{{ parent() }}{% endif %}{% endfor %}', ParentCall::Conditional];
        yield 'a loop without an else' => ['{% for i in items %}{{ parent() }}{% endfor %}', ParentCall::Conditional];
        yield 'a loop with an else and both calls' => ['{% for i in items %}{{ parent() }}{% else %}{{ parent() }}{% endfor %}', ParentCall::Always];
        yield 'a loop with an else and only the body' => ['{% for i in items %}{{ parent() }}{% else %}x{% endfor %}', ParentCall::Conditional];
        yield 'a loop with an else and only the else' => ['{% for i in items %}x{% else %}{{ parent() }}{% endfor %}', ParentCall::Conditional];
        yield 'a loop with an empty else' => ['{% for i in items %}{{ parent() }}{% else %}{% endfor %}', ParentCall::Conditional];
        yield 'a loop with an else and no call' => ['{% for i in items %}x{% else %}y{% endfor %}', ParentCall::None];
        yield 'a loop with an else in an if' => ['{% if a %}{% for i in items %}{{ parent() }}{% else %}{{ parent() }}{% endfor %}{% endif %}', ParentCall::Conditional];
        yield 'a loop with an else and a call in the other branch' => ['{% if a %}{% for i in items %}{{ parent() }}{% else %}{{ parent() }}{% endfor %}{% else %}{{ parent() }}{% endif %}', ParentCall::Always];
    }

    public function testUnconditionalParentCallWinsOverConditionalOne(): void
    {
        $template = $this->parse(self::EXTENDS . '{% block content %}{% if a %}{{ parent() }}{% endif %}{{ parent() }}{% endblock %}');

        static::assertSame(ParentCall::Always, $template->blocks['content']->parentCall);
    }

    public function testParentCallBelongsToTheInnermostBlock(): void
    {
        $template = $this->parse(self::EXTENDS . '{% block outer %}{% block inner %}{{ parent() }}{% endblock %}{% endblock %}');

        static::assertSame(ParentCall::None, $template->blocks['outer']->parentCall);
        static::assertSame(ParentCall::Always, $template->blocks['inner']->parentCall);
    }

    public function testBlockInsideAConditionIsConditional(): void
    {
        $template = $this->parse(self::EXTENDS . <<<'TWIG'
            {% block outer %}
                {% if a %}{% block inner %}{{ parent() }}{% endblock %}{% endif %}
                {% block after %}{% endblock %}
            {% endblock %}
            TWIG);

        static::assertTrue($template->blocks['inner']->conditional);
        static::assertSame(ParentCall::Always, $template->blocks['inner']->parentCall);
        static::assertFalse($template->blocks['after']->conditional);
    }

    public function testReadsSwExtends(): void
    {
        $template = $this->parse(self::EXTENDS);

        static::assertSame(TemplateStructure::TAG_SW_EXTENDS, $template->extendsTag);
        static::assertIsString($template->extendsTarget);
        // Shopware resolves the extended template through the inheritance chain, so only the path is fixed
        static::assertSame('storefront/base.html.twig', TemplateStructure::pathOf($template->extendsTarget));
        static::assertSame(1, $template->extendsLine);
    }

    public function testTemplateOfAnotherScopeHasNoBlocks(): void
    {
        $template = $this->parse(<<<'TWIG'
            {% sw_extends {
                template: '@Storefront/storefront/base.html.twig',
                scopes: ['subscription']
            } %}

            {% block content %}{% endblock %}
            TWIG);

        static::assertNotNull($template->extendsTarget);
        static::assertSame([], $template->blocks);
    }

    public function testReadsTwigExtends(): void
    {
        $template = $this->parse("\n{% extends '@Storefront/storefront/base.html.twig' %}");

        static::assertSame(TemplateStructure::TAG_EXTENDS, $template->extendsTag);
        static::assertSame('@Storefront/storefront/base.html.twig', $template->extendsTarget);
        static::assertSame(2, $template->extendsLine);
    }

    public function testExtendsOfAVariableHasNoTarget(): void
    {
        $template = $this->parse('{% extends ajax ? \'@Storefront/storefront/ajax.html.twig\' : \'@Storefront/storefront/base.html.twig\' %}');

        static::assertSame(TemplateStructure::TAG_EXTENDS, $template->extendsTag);
        static::assertNull($template->extendsTarget);
    }

    public function testTemplateWithoutExtends(): void
    {
        $template = $this->parse('{% block content %}{% endblock %}');

        static::assertNull($template->extendsTag);
        static::assertNull($template->extendsTarget);
    }

    public function testReadsBlocksMarkedForDiagnostics(): void
    {
        $template = $this->parse(self::EXTENDS . <<<'TWIG'
            {% block base_body_script %}
                {{ parent() }}

                {# @diagnostics funding_eligibility #}
                {% block paypal_funding_eligibility_script %}{% endblock %}

                {# @var \Swag\PayPal\Storefront\Data\Struct\FundingEligibilityData fundingEligibilityData #}
                {% block paypal_unchecked %}{% endblock %}
            {% endblock %}
            TWIG);

        static::assertSame(['paypal_funding_eligibility_script' => 'funding_eligibility'], $template->checkedBlocks);
    }

    public function testIgnoresMarkersThatAreNotDirectlyAboveABlock(): void
    {
        static::assertSame([], $this->parse(<<<'TWIG'
            {# @diagnostics express_checkout_button #}
            <div class="custom">{% block express %}{% endblock %}</div>
            {# @diagnostics Express Checkout button #}
            {% block express_described %}{% endblock %}
            TWIG)->checkedBlocks);
    }

    public function testKeepsNameAndFile(): void
    {
        $template = $this->parser->parse(new Source('', '@SwagPayPal/storefront/base.html.twig', 'custom/plugins/paypal/base.html.twig'));

        static::assertSame('@SwagPayPal/storefront/base.html.twig', $template->name);
        static::assertSame('custom/plugins/paypal/base.html.twig', $template->file);
    }

    public function testTemplatesFromTheDatabaseHaveNoFile(): void
    {
        // Shopware's loader for app templates creates sources without a path
        $template = $this->parser->parse(new Source('', '@SwagApp/storefront/base.html.twig'));

        static::assertNull($template->file);
    }

    public function testThrowsForTemplatesTwigCanNotParse(): void
    {
        $this->expectException(SyntaxError::class);

        $this->parse('{% block content %}{{ unknown_function() }}{% endblock %}');
    }

    private function parse(string $code): TemplateStructure
    {
        return $this->parser->parse(new Source($code, '@Theme/storefront/test.html.twig'));
    }

    private function getTwig(): Environment
    {
        $twig = static::getContainer()->get('twig');
        static::assertInstanceOf(Environment::class, $twig);

        return $twig;
    }
}
