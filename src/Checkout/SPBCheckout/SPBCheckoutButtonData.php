<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Checkout\SPBCheckout;

use Shopware\Core\Framework\Log\Package;
use Swag\PayPal\Storefront\Data\Struct\AbstractCheckoutData;

#[Package('checkout')]
class SPBCheckoutButtonData extends AbstractCheckoutData
{
    protected string $buttonColor;

    /**
     * @deprecated tag:v11.0.0 - Will be removed without replacement, as SDK v6 does not show alternative payment methods in the Smart Payment Buttons
     */
    protected bool $useAlternativePaymentMethods;

    /**
     * @var string[]
     *
     * @deprecated tag:v11.0.0 - Will be removed without replacement, as SDK v6 does not show alternative payment methods in the Smart Payment Buttons
     */
    protected array $disabledAlternativePaymentMethods;

    protected bool $showPayLater;

    protected bool $appSwitchEnabled;

    public function getButtonColor(): string
    {
        return $this->buttonColor;
    }

    /**
     * @deprecated tag:v11.0.0 - Will be removed without replacement, as SDK v6 does not show alternative payment methods in the Smart Payment Buttons
     */
    public function getUseAlternativePaymentMethods(): bool
    {
        return $this->useAlternativePaymentMethods;
    }

    /**
     * @return string[]
     *
     * @deprecated tag:v11.0.0 - Will be removed without replacement, as SDK v6 does not show alternative payment methods in the Smart Payment Buttons
     */
    public function getDisabledAlternativePaymentMethods(): array
    {
        return $this->disabledAlternativePaymentMethods;
    }

    /**
     * @param string[] $disabledAlternativePaymentMethods
     *
     * @deprecated tag:v11.0.0 - Will be removed without replacement, as SDK v6 does not show alternative payment methods in the Smart Payment Buttons
     */
    public function setDisabledAlternativePaymentMethods(array $disabledAlternativePaymentMethods): void
    {
        $this->disabledAlternativePaymentMethods = $disabledAlternativePaymentMethods;
    }

    public function getShowPayLater(): bool
    {
        return $this->showPayLater;
    }

    public function getAppSwitchEnabled(): bool
    {
        return $this->appSwitchEnabled;
    }
}
