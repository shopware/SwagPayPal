<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Storefront\Data\Service;

use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Swag\PayPal\RestApi\PartnerAttributionId;
use Swag\PayPal\Setting\Service\CredentialsUtilInterface;
use Swag\PayPal\Setting\Settings;
use Swag\PayPal\Util\LocaleCodeProvider;
use Symfony\Component\Routing\RouterInterface;

#[Package('checkout')]
abstract class AbstractScriptDataService
{
    /**
     * @internal
     */
    public function __construct(
        protected readonly LocaleCodeProvider $localeCodeProvider,
        protected readonly SystemConfigService $systemConfigService,
        protected readonly CredentialsUtilInterface $credentialsUtil,
        protected readonly RouterInterface $router,
    ) {
    }

    /**
     * The values that depend on the PayPal environment. Cacheable pages carry those of the configured environment, so
     * {@see \Swag\PayPal\Storefront\Controller\ScriptConfigController} serves them to the scripts of a test session.
     *
     * @internal
     *
     * @return array{clientId: string, environment: string, merchantPayerId: string, partnerAttributionId: string}
     */
    public static function getEnvironmentData(CredentialsUtilInterface $credentialsUtil, string $salesChannelId): array
    {
        $merchantPayerId = $credentialsUtil->getMerchantPayerId($salesChannelId);

        return [
            'clientId' => $credentialsUtil->getClientId($salesChannelId),
            'environment' => $credentialsUtil->isSandbox($salesChannelId) ? 'sandbox' : 'production',
            'merchantPayerId' => $merchantPayerId,
            'partnerAttributionId' => $merchantPayerId ? PartnerAttributionId::PAYPAL_PPCP : PartnerAttributionId::PAYPAL_CLASSIC,
        ];
    }

    protected function getBaseData(SalesChannelContext $context, ?OrderEntity $order = null): array
    {
        $salesChannelId = $context->getSalesChannelId();
        // the token and the script values of an existing order follow the order, like its payment
        $orderParameters = $order !== null ? ['orderId' => $order->getId()] : [];

        return [
            '_v6Enabled' => $this->systemConfigService->getBool(Settings::SDK_V6_ENABLED, $salesChannelId),
            ...self::getEnvironmentData($this->credentialsUtil, $salesChannelId),
            'clientTokenUrl' => $this->router->generate('frontend.paypal.client_token', $orderParameters),
            'scriptConfigUrl' => $this->router->generate('frontend.paypal.script_config', $orderParameters),
            'languageIso' => $this->getButtonLanguage($context),
            'currency' => $context->getCurrency()->getIsoCode(),
            'intent' => \mb_strtolower($this->systemConfigService->getString(Settings::INTENT, $salesChannelId)),
        ];
    }

    protected function getButtonLanguage(SalesChannelContext $context): string
    {
        if ($settingsLocale = $this->systemConfigService->getString($this->getButtonLanguageSetting(), $context->getSalesChannelId())) {
            return $this->localeCodeProvider->getFormattedLocaleCode($settingsLocale);
        }

        return $this->localeCodeProvider->getFormattedLocaleCode(
            $this->localeCodeProvider->getLocaleCodeFromContext($context->getContext())
        );
    }

    protected function getButtonLanguageSetting(): string
    {
        return Settings::SPB_BUTTON_LANGUAGE_ISO;
    }
}
