<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Checkout\TestMode;

use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Struct\ArrayStruct;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Storefront\Page\Account\Order\AccountEditOrderPageLoadedEvent;
use Shopware\Storefront\Page\Checkout\Confirm\CheckoutConfirmPageLoadedEvent;
use Shopware\Storefront\Page\Page;
use Swag\PayPal\Setting\Exception\PayPalSettingsInvalidException;
use Swag\PayPal\Setting\Service\SettingsValidationServiceInterface;
use Swag\PayPal\Util\PaymentMethodUtil;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Tells the merchant in a test session why PayPal is hidden, on pages that are never cached.
 *
 * @internal
 */
#[Package('checkout')]
class TestSessionHintSubscriber implements EventSubscriberInterface
{
    public const EXTENSION_NAME = 'swagPayPalTestSessionHint';

    public function __construct(
        private readonly TestModeScope $testModeScope,
        private readonly SettingsValidationServiceInterface $settingsValidationService,
        private readonly PaymentMethodUtil $paymentMethodUtil,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            CheckoutConfirmPageLoadedEvent::class => 'addHintToConfirmPage',
            'subscription.' . CheckoutConfirmPageLoadedEvent::class => 'addHintToConfirmPage',
            AccountEditOrderPageLoadedEvent::class => 'addHintToEditOrderPage',
        ];
    }

    public function addHintToConfirmPage(CheckoutConfirmPageLoadedEvent $event): void
    {
        if ($this->testModeScope->isTestContext($event->getSalesChannelContext())) {
            $this->addHint($event->getPage(), $event->getSalesChannelContext());
        }
    }

    public function addHintToEditOrderPage(AccountEditOrderPageLoadedEvent $event): void
    {
        // customers pay test orders created in the Administration outside a test session
        if (TestModeScope::isTestOrder($event->getPage()->getOrder())
            && $this->testModeScope->isTestContext($event->getSalesChannelContext())) {
            $this->addHint($event->getPage(), $event->getSalesChannelContext());
        }
    }

    private function addHint(Page $page, SalesChannelContext $salesChannelContext): void
    {
        if ($this->canPayInSandbox($salesChannelContext->getSalesChannelId())
            || !$this->paymentMethodUtil->isPaymentMethodActive($salesChannelContext)) {
            return;
        }

        $page->addExtension(self::EXTENSION_NAME, new ArrayStruct());
    }

    /**
     * The check that hides PayPal in test sessions and for test orders
     */
    private function canPayInSandbox(string $salesChannelId): bool
    {
        try {
            $this->testModeScope->run(true, fn () => $this->settingsValidationService->validate($salesChannelId));
        } catch (PayPalSettingsInvalidException) {
            return false;
        }

        return true;
    }
}
