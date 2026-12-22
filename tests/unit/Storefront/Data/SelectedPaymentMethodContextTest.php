<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Unit\Storefront\Data;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Payment\PaymentMethodCollection;
use Shopware\Core\Checkout\Payment\PaymentMethodEntity;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Test\Generator;
use Shopware\Storefront\Page\Account\Order\AccountEditOrderPage;
use Shopware\Storefront\Page\Account\Order\AccountEditOrderPageLoadedEvent;
use Shopware\Storefront\Page\Checkout\Confirm\CheckoutConfirmPage;
use Shopware\Storefront\Page\Checkout\Confirm\CheckoutConfirmPageLoadedEvent;
use Swag\PayPal\Storefront\Data\SelectedPaymentMethodContext;
use Symfony\Component\HttpFoundation\Request;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(SelectedPaymentMethodContext::class)]
class SelectedPaymentMethodContextTest extends TestCase
{
    public function testConfirmPageUsesTheContextOfTheEvent(): void
    {
        $context = Generator::generateSalesChannelContext();

        static::assertSame($context, SelectedPaymentMethodContext::fromEvent(new CheckoutConfirmPageLoadedEvent(new CheckoutConfirmPage(), $context, new Request())));
    }

    public function testEditOrderPageUsesItsSelectedPaymentMethod(): void
    {
        $context = Generator::generateSalesChannelContext();
        $sessionPaymentMethod = $context->getPaymentMethod();
        $selected = $this->createPaymentMethod();

        $result = SelectedPaymentMethodContext::fromEvent(new AccountEditOrderPageLoadedEvent(
            $this->createEditOrderPage($selected->getId(), $sessionPaymentMethod, $selected),
            $context,
            new Request(),
        ));

        static::assertSame($selected, $result?->getPaymentMethod());
        static::assertSame($context->getToken(), $result->getToken());
        static::assertSame($sessionPaymentMethod, $context->getPaymentMethod());
    }

    public function testEditOrderPageWithoutAvailablePaymentMethodSelected(): void
    {
        $context = Generator::generateSalesChannelContext();

        foreach ([null, Uuid::randomHex()] as $selectedPaymentMethodId) {
            static::assertNull(SelectedPaymentMethodContext::fromEvent(new AccountEditOrderPageLoadedEvent(
                $this->createEditOrderPage($selectedPaymentMethodId, $context->getPaymentMethod()),
                $context,
                new Request(),
            )));
        }
    }

    /**
     * @deprecated tag:v11.0.0 - remove with min-version of 6.7.15.0
     */
    public function testEditOrderPageWithoutOwnPaymentMethodUsesTheContextOfTheEvent(): void
    {
        // @phpstan-ignore-next-line method may or may not exist depending on Shopware version
        if (method_exists(AccountEditOrderPage::class, 'getSelectedPaymentMethodId')) {
            static::markTestSkipped('The page selects a payment method');
        }

        $context = Generator::generateSalesChannelContext();

        static::assertSame($context, SelectedPaymentMethodContext::fromEvent(new AccountEditOrderPageLoadedEvent(new AccountEditOrderPage(), $context, new Request())));
    }

    private function createEditOrderPage(?string $selectedPaymentMethodId, PaymentMethodEntity ...$paymentMethods): AccountEditOrderPage
    {
        $page = new AccountEditOrderPage();
        // @deprecated tag:v11.0.0 - remove skip with min-version of 6.7.15.0
        // @phpstan-ignore-next-line method may or may not exist depending on Shopware version
        if (!method_exists($page, 'setSelectedPaymentMethodId')) {
            static::markTestSkipped('The page has no payment method of its own');
        }

        $page->setPaymentMethods(new PaymentMethodCollection($paymentMethods));
        $page->setSelectedPaymentMethodId($selectedPaymentMethodId);

        return $page;
    }

    private function createPaymentMethod(): PaymentMethodEntity
    {
        $paymentMethod = new PaymentMethodEntity();
        $paymentMethod->setId(Uuid::randomHex());

        return $paymentMethod;
    }
}
