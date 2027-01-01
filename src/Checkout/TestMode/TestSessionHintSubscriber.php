<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Checkout\TestMode;

use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Struct\ArrayStruct;
use Shopware\Storefront\Page\Account\Order\AccountEditOrderPageLoadedEvent;
use Shopware\Storefront\Page\Checkout\Confirm\CheckoutConfirmPageLoadedEvent;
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
            CheckoutConfirmPageLoadedEvent::class => 'addHint',
            'subscription.' . CheckoutConfirmPageLoadedEvent::class => 'addHint',
            AccountEditOrderPageLoadedEvent::class => 'addHint',
        ];
    }

    public function addHint(CheckoutConfirmPageLoadedEvent|AccountEditOrderPageLoadedEvent $event): void
    {
        $context = $event->getSalesChannelContext();
        // customers pay test orders created in the Administration outside a test session
        if (!$this->testModeScope->isTestContext($context)
            || ($event instanceof AccountEditOrderPageLoadedEvent && !TestModeScope::isTestOrder($event->getPage()->getOrder()))) {
            return;
        }

        if (!$this->paymentMethodUtil->isPaymentMethodActive($context)) {
            return;
        }

        try {
            // the check that hides PayPal in test sessions and for test orders
            $this->testModeScope->run(true, fn () => $this->settingsValidationService->validate($context->getSalesChannelId()));
        } catch (PayPalSettingsInvalidException) {
            $event->getPage()->addExtension(self::EXTENSION_NAME, new ArrayStruct());
        }
    }
}
