<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Integration\Util\Lifecycle;

use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Migration\MigrationCollection;
use Shopware\Core\Framework\Migration\MigrationCollectionLoader;
use Shopware\Core\Framework\Plugin\Context\ActivateContext;
use Shopware\Core\Framework\Plugin\Context\DeactivateContext;
use Shopware\Core\Framework\Plugin\Context\InstallContext;
use Shopware\Core\Framework\Plugin\Context\UninstallContext;
use Shopware\Core\Framework\Test\TestCaseBase\IntegrationTestBehaviour;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Swag\PayPal\Setting\Settings;
use Swag\PayPal\SwagPayPal;
use Swag\PayPal\Test\Integration\Helper\StoreApiCheckoutTrait;
use Swag\PayPal\Util\Lifecycle\Method\PayPalMethodData;

/**
 * @internal
 */
#[Package('checkout')]
class PluginLifecycleTest extends TestCase
{
    use IntegrationTestBehaviour;
    use StoreApiCheckoutTrait;

    protected function setUp(): void
    {
        $this->startCheckout(PayPalMethodData::class);
    }

    public function testDeactivatedPluginOffersNoPayPalInTheCheckoutUntilItIsActivatedAgain(): void
    {
        $payPal = $this->paymentMethodIds[PayPalMethodData::class];
        static::assertContains($payPal, $this->paymentMethodsInTheCheckout());

        $this->plugin()->deactivate(new DeactivateContext(...$this->lifecycleArguments()));

        static::assertNotContains($payPal, $this->paymentMethodsInTheCheckout());
        static::assertSame(0, $this->activePayPalPaymentMethods());

        $this->plugin()->activate(new ActivateContext(...$this->lifecycleArguments()));

        static::assertContains($payPal, $this->paymentMethodsInTheCheckout());
        static::assertGreaterThan(0, $this->activePayPalPaymentMethods());
    }

    public function testInstallingAgainKeepsTheMerchantsSettings(): void
    {
        $config = static::getContainer()->get(SystemConfigService::class);
        $config->set(Settings::INTENT, 'AUTHORIZE');
        $clientId = $config->get(Settings::CLIENT_ID);
        $paymentMethods = $this->payPalPaymentMethods(new Criteria());

        $this->plugin()->install(new InstallContext(...$this->lifecycleArguments()));

        static::assertSame('AUTHORIZE', $config->get(Settings::INTENT));
        static::assertSame($clientId, $config->get(Settings::CLIENT_ID));
        static::assertSame($paymentMethods, $this->payPalPaymentMethods(new Criteria()));
    }

    public function testUninstallingAndKeepingTheDataLeavesTheSettings(): void
    {
        $config = static::getContainer()->get(SystemConfigService::class);
        $clientId = $config->get(Settings::CLIENT_ID);
        static::assertNotNull($clientId);

        $this->plugin()->uninstall(new UninstallContext(...[...$this->lifecycleArguments(), true]));

        static::assertSame($clientId, $config->get(Settings::CLIENT_ID));
    }

    private function plugin(): SwagPayPal
    {
        return static::getContainer()->get(SwagPayPal::class);
    }

    /**
     * @return array{SwagPayPal, Context, string, string, MigrationCollection}
     */
    private function lifecycleArguments(): array
    {
        return [
            $this->plugin(),
            Context::createDefaultContext(),
            static::getContainer()->getParameter('kernel.shopware_version'),
            '1.0.0',
            static::getContainer()->get(MigrationCollectionLoader::class)->collect('core'),
        ];
    }

    /**
     * @return list<string>
     */
    private function paymentMethodsInTheCheckout(): array
    {
        return \array_column($this->storeApi('/store-api/payment-method', ['onlyAvailable' => true])['elements'], 'id');
    }

    private function activePayPalPaymentMethods(): int
    {
        return $this->payPalPaymentMethods((new Criteria())->addFilter(new EqualsFilter('active', true)));
    }

    private function payPalPaymentMethods(Criteria $criteria): int
    {
        $criteria->addFilter(new EqualsFilter('plugin.baseClass', SwagPayPal::class));

        return static::getContainer()->get('payment_method.repository')->searchIds($criteria, Context::createDefaultContext())->getTotal();
    }
}
