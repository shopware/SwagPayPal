<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Storefront\Data\Service;

use Shopware\Core\Framework\Log\Package;
use Swag\PayPal\Checkout\TestMode\TestModeScope;
use Swag\PayPal\RestApi\PartnerAttributionId;
use Swag\PayPal\Setting\Service\CredentialsUtilInterface;
use Symfony\Component\Routing\RouterInterface;

/**
 * The script values that depend on the PayPal environment
 *
 * @internal
 */
#[Package('checkout')]
class ScriptConfigService
{
    public function __construct(
        private readonly CredentialsUtilInterface $credentialsUtil,
        private readonly RouterInterface $router,
        private readonly TestModeScope $testModeScope,
    ) {
    }

    /**
     * @return array{clientId: string, environment: string, merchantPayerId: string, partnerAttributionId: string}
     */
    public function getConfig(string $salesChannelId): array
    {
        $merchantPayerId = $this->credentialsUtil->getMerchantPayerId($salesChannelId);

        return [
            'clientId' => $this->credentialsUtil->getClientId($salesChannelId),
            'environment' => $this->credentialsUtil->isSandbox($salesChannelId) ? 'sandbox' : 'production',
            'merchantPayerId' => $merchantPayerId,
            'partnerAttributionId' => $merchantPayerId ? PartnerAttributionId::PAYPAL_PPCP : PartnerAttributionId::PAYPAL_CLASSIC,
        ];
    }

    /**
     * Null if core has no test sessions, or if the values already follow the session or the order, as in the cart and the checkout
     */
    public function getUrl(): ?string
    {
        return $this->testModeScope->isDecided() || !$this->testModeScope->supportsTestOrders() ? null : $this->router->generate('frontend.paypal.script_config');
    }
}
