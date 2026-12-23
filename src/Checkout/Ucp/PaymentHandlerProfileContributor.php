<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Checkout\Ucp;

use Shopware\Core\Framework\Log\Package;
use Swag\PayPal\Setting\Exception\PayPalSettingsInvalidException;
use Swag\PayPal\Setting\Service\SettingsValidationServiceInterface;
use Ucp\Sdk\Contract\ProfileContributorInterface;
use Ucp\Sdk\Model\Profile\PaymentHandlerDescriptor;
use Ucp\Sdk\Model\Profile\PlatformProfile;
use Ucp\Sdk\Model\Profile\ProfileBuildInput;

/**
 * @internal
 */
#[Package('checkout')]
class PaymentHandlerProfileContributor implements ProfileContributorInterface
{
    /**
     * @param iterable<RedirectPaymentHandler> $handlers
     */
    public function __construct(
        private readonly iterable $handlers,
        private readonly SettingsValidationServiceInterface $settingsValidationService,
    ) {
    }

    public function contribute(PlatformProfile $profile, ProfileBuildInput $input): PlatformProfile
    {
        $unofferedHandlerIds = $this->getUnofferedHandlerIds($input->tenantIdentifier);
        if ($unofferedHandlerIds === []) {
            return $profile;
        }

        $paymentHandlers = [];
        foreach ($profile->paymentHandlers as $name => $descriptors) {
            $offeredDescriptors = \array_values(\array_filter(
                $descriptors,
                static fn (PaymentHandlerDescriptor $descriptor): bool => !\in_array($descriptor->id, $unofferedHandlerIds, true),
            ));

            if ($offeredDescriptors !== []) {
                $paymentHandlers[$name] = $offeredDescriptors;
            }
        }

        return new PlatformProfile(
            version: $profile->version,
            services: $profile->services,
            capabilities: $profile->capabilities,
            paymentHandlers: $paymentHandlers,
            signingKeys: $profile->signingKeys,
            supportedVersions: $profile->supportedVersions,
        );
    }

    /**
     * @return list<string>
     */
    private function getUnofferedHandlerIds(?string $salesChannelId): array
    {
        $hasValidSettings = $salesChannelId !== null && $this->hasValidSettings($salesChannelId);

        $unofferedHandlerIds = [];
        foreach ($this->handlers as $handler) {
            if (!$hasValidSettings || $handler->paymentMethodId($salesChannelId) === null) {
                $unofferedHandlerIds[] = $handler->id();
            }
        }

        return $unofferedHandlerIds;
    }

    private function hasValidSettings(string $salesChannelId): bool
    {
        try {
            $this->settingsValidationService->validate($salesChannelId);
        } catch (PayPalSettingsInvalidException) {
            return false;
        }

        return true;
    }
}
