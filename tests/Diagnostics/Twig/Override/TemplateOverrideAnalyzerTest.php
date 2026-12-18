<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Diagnostics\Twig\Override;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Swag\PayPal\Diagnostics\Twig\Inheritance\TemplateChain;
use Swag\PayPal\Diagnostics\Twig\Override\TemplateOverrideAnalyzer;
use Swag\PayPal\Diagnostics\Twig\Parser\TwigTemplateParser;
use Twig\Environment;
use Twig\Source;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(TemplateOverrideAnalyzer::class)]
class TemplateOverrideAnalyzerTest extends TestCase
{
    use KernelTestBehaviour;

    private const PATH = 'storefront/page/checkout/confirm/index.html.twig';

    private const PLUGIN = <<<'TWIG'
        {% sw_extends '@Storefront/storefront/page/checkout/confirm/index.html.twig' %}

        {% block page_checkout_confirm_form_submit %}
            {# @diagnostics checkout_buttons #}
            {% block page_checkout_confirm_form_submit_paypal_container %}{% endblock %}
        {% endblock %}
        TWIG;

    private const STOREFRONT = '{% sw_extends \'@Storefront/storefront/page/checkout/_page.html.twig\' %}';

    private TemplateOverrideAnalyzer $analyzer;

    protected function setUp(): void
    {
        $this->analyzer = new TemplateOverrideAnalyzer(new TwigTemplateParser($this->getTwig()));
    }

    public function testDoesNotParseTemplatesAboveWithoutCheckedBlocks(): void
    {
        $overrides = $this->analyzer->analyze(new TemplateChain(
            self::PATH,
            [new Source('{{ unknown_function() }}', '@Theme/' . self::PATH)],
            new Source('{% block page_checkout_confirm_form_submit_paypal_container %}{% endblock %}', '@SwagPayPal/' . self::PATH),
            [new Source(self::STOREFRONT, '@Storefront/' . self::PATH)],
            [],
        ));

        static::assertSame([], $overrides);
    }

    public function testTemplatesFromTheDatabaseHaveNoFile(): void
    {
        $overrides = $this->analyzer->analyze(new TemplateChain(
            self::PATH,
            [new Source('<p>Replaced</p>', '@App/' . self::PATH)],
            new Source(self::PLUGIN, '@SwagPayPal/' . self::PATH),
            [new Source(self::STOREFRONT, '@Storefront/' . self::PATH)],
            [],
        ));

        static::assertCount(1, $overrides);
        static::assertNull($overrides[0]->file);
    }

    private function getTwig(): Environment
    {
        $twig = static::getContainer()->get('twig');
        static::assertInstanceOf(Environment::class, $twig);

        return $twig;
    }
}
