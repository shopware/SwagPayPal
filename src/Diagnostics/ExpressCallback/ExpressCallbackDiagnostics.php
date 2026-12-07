<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Diagnostics\ExpressCallback;

use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\SalesChannelCollection;
use Shopware\Core\System\SalesChannel\SalesChannelEntity;
use Shopware\Core\System\SalesChannel\SalesChannelException;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Swag\PayPal\Diagnostics\ExpressCallback\Recording\ExpressCallbackStorage;
use Swag\PayPal\Diagnostics\Reachability\ReachabilityProbe;
use Swag\PayPal\Diagnostics\Reachability\ReachabilityResult;
use Swag\PayPal\Setting\Service\CredentialsUtilInterface;
use Swag\PayPal\Setting\Settings;
use Swag\PayPal\Util\Lifecycle\Method\PayPalMethodData;
use Swag\PayPal\Util\PaymentMethodUtil;

/**
 * @internal
 */
#[Package('checkout')]
class ExpressCallbackDiagnostics
{
    /**
     * @param EntityRepository<SalesChannelCollection> $salesChannelRepository
     */
    public function __construct(
        private readonly EntityRepository $salesChannelRepository,
        private readonly SystemConfigService $systemConfigService,
        private readonly PaymentMethodUtil $paymentMethodUtil,
        private readonly ExpressCallbackStorage $callbackStorage,
        private readonly ReachabilityProbe $reachabilityProbe,
        private readonly CallbackUrlBuilder $callbackUrlBuilder,
        private readonly CredentialsUtilInterface $credentialsUtil,
    ) {
    }

    public function check(string $salesChannelId, Context $context, bool $behindUntrustedProxy): ExpressCallbackResult
    {
        $salesChannel = $this->getSalesChannel($salesChannelId, $context);
        $status = $this->getStatus($salesChannel);
        $lastCallback = $this->callbackStorage->getLastCallback($salesChannelId);

        if ($status !== ExpressCallbackStatus::Active) {
            return new ExpressCallbackResult($status, $lastCallback, []);
        }

        return new ExpressCallbackResult($status, $lastCallback, $this->getFindings($salesChannel, $behindUntrustedProxy));
    }

    /**
     * @return list<ReachabilityResult>
     */
    public function testReachability(string $salesChannelId, Context $context): array
    {
        $token = Uuid::randomHex();

        return $this->reachabilityProbe->probe(
            $this->callbackUrlBuilder->getCallbackUrls($this->getSalesChannel($salesChannelId, $context), $token),
            $token,
        );
    }

    private function getStatus(SalesChannelEntity $salesChannel): ExpressCallbackStatus
    {
        // Shopware serves neither the Storefront nor the Store API of an inactive Sales Channel
        if (!$salesChannel->getActive()) {
            return ExpressCallbackStatus::Inactive;
        }

        $payPalId = $this->paymentMethodUtil->getPaymentMethodId(PayPalMethodData::class);
        if ($payPalId === null || !$salesChannel->getPaymentMethods()?->get($payPalId)?->getActive()) {
            return ExpressCallbackStatus::Inactive;
        }

        if ($this->systemConfigService->getBool(Settings::IS_LOCAL_ENVIRONMENT, $salesChannel->getId())) {
            return ExpressCallbackStatus::LocalEnvironment;
        }

        if (!$this->systemConfigService->getBool(Settings::ECS_SHIPPING_CALLBACK_ENABLED, $salesChannel->getId())) {
            return ExpressCallbackStatus::Disabled;
        }

        return ExpressCallbackStatus::Active;
    }

    /**
     * @return list<ExpressCallbackFinding>
     */
    private function getFindings(SalesChannelEntity $salesChannel, bool $behindUntrustedProxy): array
    {
        $findings = [];

        if ($behindUntrustedProxy) {
            $findings[] = new ExpressCallbackFinding(ExpressCallbackFindingType::UntrustedProxy);
        }

        if ($this->credentialsUtil->isSandbox($salesChannel->getId())) {
            $findings[] = new ExpressCallbackFinding(ExpressCallbackFindingType::Sandbox);
        }

        \usort($findings, static fn (ExpressCallbackFinding $a, ExpressCallbackFinding $b) => $a->severity->compare($b->severity));

        return $findings;
    }

    private function getSalesChannel(string $salesChannelId, Context $context): SalesChannelEntity
    {
        $criteria = (new Criteria([$salesChannelId]))
            ->addAssociation('domains')
            ->addAssociation('paymentMethods');

        return $this->salesChannelRepository->search($criteria, $context)->getEntities()->first()
            ?? throw SalesChannelException::salesChannelNotFound($salesChannelId);
    }
}
