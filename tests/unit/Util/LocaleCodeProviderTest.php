<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Unit\Util;

use Monolog\Level;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\System\Language\LanguageCollection;
use Shopware\Core\System\Language\LanguageDefinition;
use Shopware\Core\System\Language\LanguageEntity;
use Shopware\Core\System\Locale\LocaleEntity;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;
use Swag\PayPal\Test\Unit\Util\Log\Stub\PayPalLogRecorder;
use Swag\PayPal\Util\LocaleCodeProvider;
use Swag\PayPal\Util\Log\Log;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(LocaleCodeProvider::class)]
class LocaleCodeProviderTest extends TestCase
{
    private PayPalLogRecorder $payPalLogs;

    private LocaleCodeProvider $provider;

    protected function setUp(): void
    {
        $this->payPalLogs = new PayPalLogRecorder();
        $language = new LanguageEntity();
        $language->setId(Defaults::LANGUAGE_SYSTEM);
        $locale = new LocaleEntity();
        $locale->setCode('en-GB');
        $language->setLocale($locale);
        /** @var StaticEntityRepository<LanguageCollection> $languageRepository */
        $languageRepository = new StaticEntityRepository([new LanguageCollection([$language])], new LanguageDefinition());

        $this->provider = new LocaleCodeProvider(
            $languageRepository,
            $this->payPalLogs->createLogger()
        );
    }

    public function testGetLocaleCodeFromDefaultContext(): void
    {
        $iso = $this->provider->getLocaleCodeFromContext(Context::createDefaultContext());

        static::assertSame('en-GB', $iso);
    }

    public function testGetFormattedLocaleCodeWithSupportedLocale(): void
    {
        $locale = $this->provider->getFormattedLocaleCode('en_US');

        static::assertSame('en_US', $locale);
        static::assertSame([], $this->payPalLogs->getRecords());
    }

    public function testGetFormattedLocaleCodeWithUnsupportedLocale(): void
    {
        $locale = $this->provider->getFormattedLocaleCode('cch-ZZ');

        static::assertSame('en_GB', $locale);
        $this->payPalLogs->assertLogged(
            null,
            Level::Debug,
            [Log::LOCALE_CODE => 'cch-ZZ', Log::FALLBACK_LOCALE_CODE => 'en_GB'],
            'PayPal doesn\'t support locale {localeCode}, used {fallbackLocaleCode} instead',
        );
    }

    public function testGetFormattedLocaleCodeWithFallbackLocale(): void
    {
        $locale = $this->provider->getFormattedLocaleCode('en_ZA');

        static::assertSame('en_US', $locale);
        $this->payPalLogs->assertLogged(
            null,
            Level::Debug,
            [Log::LOCALE_CODE => 'en_ZA', Log::FALLBACK_LOCALE_CODE => 'en_US'],
            'PayPal doesn\'t support locale {localeCode}, used {fallbackLocaleCode} instead',
        );
    }
}
