<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Unit\Pos\Helper;

use Shopware\Core\Defaults;
use Shopware\Core\Framework\DataAbstractionLayer\Pricing\CashRoundingConfig;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\Currency\CurrencyEntity;
use Shopware\Core\System\SalesChannel\SalesChannelEntity;
use Shopware\Core\Test\TestDefaults;
use Swag\PayPal\Pos\DataAbstractionLayer\Entity\PosSalesChannelEntity;
use Swag\PayPal\SwagPayPal;
use Swag\PayPal\Test\Unit\Pos\_fixtures\ConstantsForTesting;

/**
 * @internal
 */
#[Package('checkout')]
final class PosSalesChannelFactory
{
    public static function create(): SalesChannelEntity
    {
        $currency = new CurrencyEntity();
        $currency->setId(Defaults::CURRENCY);
        $currency->setIsoCode('EUR');
        $currency->setFactor(1.0);
        $currency->setItemRounding(new CashRoundingConfig(2, 0.01, true));

        $salesChannel = new SalesChannelEntity();
        $salesChannel->setId(TestDefaults::SALES_CHANNEL);
        $salesChannel->setActive(true);
        $salesChannel->setTypeId(SwagPayPal::SALES_CHANNEL_TYPE_POS);
        $salesChannel->setCurrencyId($currency->getId());
        $salesChannel->setCurrency($currency);

        $posSalesChannel = new PosSalesChannelEntity();
        $posSalesChannel->setId(Uuid::randomHex());
        $posSalesChannel->setSalesChannelId($salesChannel->getId());
        $posSalesChannel->setMediaDomain(ConstantsForTesting::DOMAIN);
        $posSalesChannel->setApiKey(ConstantsForTesting::VALID_API_KEY);
        $posSalesChannel->setReplace(PosSalesChannelEntity::REPLACE_PERMANENTLY);
        $posSalesChannel->setSyncPrices(true);
        $posSalesChannel->setProductStreamId(null);
        $posSalesChannel->setWebhookSigningKey(ConstantsForTesting::WEBHOOK_SIGNING_KEY);
        $salesChannel->addExtension(SwagPayPal::SALES_CHANNEL_POS_EXTENSION, $posSalesChannel);

        return $salesChannel;
    }
}
