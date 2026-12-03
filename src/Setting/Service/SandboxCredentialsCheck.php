<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Setting\Service;

use Shopware\Core\Framework\Log\Package;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Swag\PayPal\Setting\Settings;

/**
 * Test orders and test sessions are paid in the sandbox, so they need the sandbox credentials of the sales channel,
 * whether it is set to sandbox or not: the client ID and secret, like a sales channel set to sandbox. Without them,
 * PayPal is hidden in test sessions and for test orders.
 *
 * A setup that keeps the sandbox credentials elsewhere replaces this service.
 *
 * @internal
 */
#[Package('checkout')]
class SandboxCredentialsCheck
{
    private const REQUIRED_SETTINGS = [
        Settings::CLIENT_ID_SANDBOX,
        Settings::CLIENT_SECRET_SANDBOX,
    ];

    public function __construct(
        private readonly SystemConfigService $systemConfigService,
    ) {
    }

    /**
     * Returns the first sandbox setting test orders and test sessions are missing, or null if they can use the sandbox
     */
    public function getMissingSetting(?string $salesChannelId): ?string
    {
        foreach (self::REQUIRED_SETTINGS as $setting) {
            if ($this->systemConfigService->getString($setting, $salesChannelId) === '') {
                return $setting;
            }
        }

        return null;
    }
}
