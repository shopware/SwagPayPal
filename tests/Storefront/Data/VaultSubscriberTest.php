<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Storefront\Data;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\Test\Generator;
use Shopware\Storefront\Page\Account\Order\AccountEditOrderPage;
use Shopware\Storefront\Page\Account\Order\AccountEditOrderPageLoadedEvent;
use Shopware\Storefront\Page\Checkout\Confirm\CheckoutConfirmPage;
use Shopware\Storefront\Page\Checkout\Confirm\CheckoutConfirmPageLoadedEvent;
use Swag\PayPal\Checkout\TestMode\TestModeScope;
use Swag\PayPal\Setting\Service\SettingsValidationServiceInterface;
use Swag\PayPal\Storefront\Data\Service\VaultDataService;
use Swag\PayPal\Storefront\Data\Struct\VaultData;
use Swag\PayPal\Storefront\Data\VaultSubscriber;
use Swag\PayPal\Test\Checkout\TestMode\TestOrderFactory;
use Symfony\Component\HttpFoundation\Request;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(VaultSubscriber::class)]
class VaultSubscriberTest extends TestCase
{
    private TestModeScope $testModeScope;

    private ?bool $testModeOfVaultData = null;

    protected function setUp(): void
    {
        $this->testModeScope = new TestModeScope();
    }

    public function testConfirmPageOfATestSessionRunsInTestMode(): void
    {
        $page = new CheckoutConfirmPage();

        $this->createSubscriber()->addVaultData(new CheckoutConfirmPageLoadedEvent($page, $this->createTestSessionContext(), new Request()));

        static::assertTrue($this->testModeOfVaultData);
    }

    public function testLiveOrderPaidAgainInATestSessionOffersTheSavedPaymentMethod(): void
    {
        $page = new AccountEditOrderPage();
        $page->setOrder(TestOrderFactory::createOrder(false));

        $this->createSubscriber()->addVaultData(new AccountEditOrderPageLoadedEvent($page, $this->createTestSessionContext(), new Request()));

        // the order decides, not the session
        static::assertFalse($this->testModeOfVaultData);
        static::assertTrue($page->hasExtension(VaultSubscriber::VAULT_EXTENSION));
    }

    public function testTestOrderPaidAgainOutsideATestSessionRunsInTestMode(): void
    {
        $page = new AccountEditOrderPage();
        $page->setOrder(TestOrderFactory::createOrder());

        $this->createSubscriber()->addVaultData(new AccountEditOrderPageLoadedEvent($page, Generator::generateSalesChannelContext(), new Request()));

        static::assertTrue($this->testModeOfVaultData);
    }

    private function createSubscriber(): VaultSubscriber
    {
        $vaultDataService = $this->createMock(VaultDataService::class);
        $vaultDataService
            ->expects($this->once())
            ->method('buildData')
            ->willReturnCallback(function (): VaultData {
                $this->testModeOfVaultData = $this->testModeScope->isActive();

                return new VaultData();
            });

        return new VaultSubscriber(
            static::createStub(SettingsValidationServiceInterface::class),
            $vaultDataService,
            $this->testModeScope,
        );
    }

    private function createTestSessionContext(): SalesChannelContext
    {
        $context = Generator::generateSalesChannelContext();
        $context->addState(TestModeScope::CONTEXT_STATE);

        return $context;
    }
}
