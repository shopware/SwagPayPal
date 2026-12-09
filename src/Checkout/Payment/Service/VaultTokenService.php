<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Checkout\Payment\Service;

use Shopware\Commercial\Subscription\Checkout\Cart\Recurring\SubscriptionRecurringDataStruct;
use Shopware\Commercial\Subscription\Checkout\Cart\Recurring\SubscriptionsRecurringDataStruct;
use Shopware\Commercial\Subscription\Entity\Subscription\SubscriptionCollection;
use Shopware\Commercial\Subscription\Entity\Subscription\SubscriptionEntity;
use Shopware\Commercial\Subscription\Framework\Struct\PlanIntervalMappingStruct;
use Shopware\Core\Checkout\Customer\CustomerCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionEntity;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Checkout\Payment\Cart\PaymentTransactionStruct;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\PayPalSDK\Contract\Struct\V2\Order\PaymentSource\VaultablePaymentSourceInterface;
use Shopware\PayPalSDK\Struct\V2\Order\PaymentSource\Common\Attributes;
use Shopware\PayPalSDK\Struct\V2\Order\PaymentSource\Common\Attributes\Vault;
use Swag\PayPal\Checkout\Exception\SubscriptionTypeNotSupportedException;
use Swag\PayPal\Checkout\TestMode\TestModeScope;
use Swag\PayPal\DataAbstractionLayer\Extension\CustomerExtension;
use Swag\PayPal\DataAbstractionLayer\VaultToken\VaultTokenCollection;
use Swag\PayPal\DataAbstractionLayer\VaultToken\VaultTokenEntity;
use Swag\PayPal\SwagPayPal;
use Symfony\Component\DependencyInjection\Exception\ServiceNotFoundException;
use Symfony\Component\HttpFoundation\ParameterBag;

#[Package('checkout')]
class VaultTokenService
{
    public const CUSTOM_FIELD_SUBSCRIPTION_VAULT = 'swagPaypalVaultToken_%s';
    public const REQUEST_CREATE_VAULT = 'createVault';

    /**
     * @internal
     *
     * @param EntityRepository<VaultTokenCollection> $vaultTokenRepository
     * @param EntityRepository<CustomerCollection> $customerRepository
     * @param EntityRepository<SubscriptionCollection>|null $subscriptionRepository
     */
    public function __construct(
        private readonly EntityRepository $vaultTokenRepository,
        private readonly EntityRepository $customerRepository,
        private readonly ?EntityRepository $subscriptionRepository,
        private readonly TestModeScope $testModeScope,
    ) {
    }

    public function getAvailableToken(PaymentTransactionStruct $struct, OrderTransactionEntity $orderTransaction, OrderEntity $order, Context $context): ?VaultTokenEntity
    {
        $customerId = $order->getOrderCustomer()?->getCustomerId();
        if (!$customerId) {
            return null;
        }

        $criteria = $this->createTokenCriteria($customerId, $orderTransaction->getPaymentMethodId());

        if ($subscriptions = $this->getSubscriptions($struct)) {
            $customFieldKey = $this->getSubscriptionCustomFieldKey($orderTransaction->getPaymentMethodId());
            $tokenIds = \array_unique(\array_values(
                $subscriptions->fmap(static fn (SubscriptionEntity $subscription): string => (string) $subscription->getCustomFieldsValue($customFieldKey))
            ));

            if (\count($tokenIds) > 1) {
                throw new SubscriptionTypeNotSupportedException('recurring data struct containing multiple subscriptions');
            }

            if ($tokenIds) {
                $criteria->setIds($tokenIds);
            }
        }

        if (!$criteria->getIds()) {
            // the saved payment methods of the customer are live ones, a test order only uses tokens of its test subscriptions
            if ($this->testModeScope->isActive()) {
                return null;
            }

            $criteria->addFilter(new EqualsFilter('mainMapping.customerId', $customerId));
        }

        return $this->vaultTokenRepository->search($criteria, $context)->getEntities()->first();
    }

    /**
     * Renewals keep using the token of their subscriptions. A payment of the customer, e.g. of a failed renewal, uses
     * the one they saved last for the payment method instead, as the storefront shows them that one, and their
     * subscriptions keep it afterwards.
     *
     * @internal
     */
    public function getTokenForPayment(PaymentTransactionStruct $struct, OrderTransactionEntity $orderTransaction, OrderEntity $order, Context $context, bool $isRecurring): ?VaultTokenEntity
    {
        if ($isRecurring) {
            return $this->getAvailableToken($struct, $orderTransaction, $order, $context);
        }

        // the saved payment methods of the customer are live ones
        if ($this->testModeScope->isActive()) {
            return null;
        }

        $customerId = $order->getOrderCustomer()?->getCustomerId();
        if (!$customerId) {
            return null;
        }

        $criteria = $this->createTokenCriteria($customerId, $orderTransaction->getPaymentMethodId());
        $criteria->addFilter(new EqualsFilter('mainMapping.customerId', $customerId));

        return $this->vaultTokenRepository->search($criteria, $context)->getEntities()->first();
    }

    public function saveToken(PaymentTransactionStruct $struct, OrderTransactionEntity $orderTransaction, VaultablePaymentSourceInterface $paymentSource, string $customerId, Context $context): void
    {
        $token = $paymentSource->getAttributes()?->getVault();
        if (!$token || !$token->getId()) {
            return;
        }

        $tokenId = $this->findTokenId($token->getId(), $customerId, $context);
        if (!$tokenId) {
            $tokenId = Uuid::randomHex();
            $this->vaultTokenRepository->upsert([
                [
                    'id' => $tokenId,
                    'token' => $token->getId(),
                    'tokenCustomer' => $token->getCustomer()?->getId(),
                    'paymentMethodId' => $orderTransaction->getPaymentMethodId(),
                    'identifier' => $paymentSource->getVaultIdentifier(),
                    'customerId' => $customerId,
                ],
            ], $context);
        }

        // a sandbox token of a test order must not replace a live saved payment method, only its test subscriptions use it
        if (!$this->testModeScope->isActive()) {
            $this->saveTokenToCustomer($tokenId, $orderTransaction->getPaymentMethodId(), $customerId, $context);
        }

        if ($subscriptions = $this->getSubscriptions($struct)) {
            $this->saveTokenToSubscriptions($subscriptions, $tokenId, $orderTransaction->getPaymentMethodId(), $context);
        }
    }

    /**
     * PayPal returns no vault for a payment with an already saved payment method, so this saves its token to the
     * subscriptions. Their renewals then keep using it, even after the customer removed it or saved another one.
     *
     * @internal
     */
    public function saveUsedTokenToSubscriptions(PaymentTransactionStruct $struct, OrderTransactionEntity $orderTransaction, Context $context): void
    {
        // recorded when the PayPal order was created, as the customer's saved one may have changed since
        $tokenId = $orderTransaction->getCustomFieldsValue(SwagPayPal::ORDER_TRANSACTION_CUSTOM_FIELDS_PAYPAL_VAULT_TOKEN_ID);
        if (!\is_string($tokenId) || $tokenId === '') {
            return;
        }

        $subscriptions = $this->getSubscriptions($struct);
        if (!$subscriptions) {
            return;
        }

        $customFieldKey = $this->getSubscriptionCustomFieldKey($orderTransaction->getPaymentMethodId());
        $subscriptions = $subscriptions->filter(static fn (SubscriptionEntity $subscription): bool => $subscription->getCustomFieldsValue($customFieldKey) !== $tokenId);
        if ($subscriptions->count() === 0) {
            return;
        }

        $this->saveTokenToSubscriptions($subscriptions, $tokenId, $orderTransaction->getPaymentMethodId(), $context);
    }

    /**
     * @deprecated tag:v11.0.0 - Will be removed and is replaced by {@see self::getSubscriptions}
     */
    public function getSubscription(PaymentTransactionStruct $struct): ?SubscriptionEntity
    {
        return $this->getSubscriptions($struct)?->first();
    }

    public function getSubscriptions(PaymentTransactionStruct $struct): ?SubscriptionCollection
    {
        $recurring = $struct->getRecurring();
        if ($recurring === null) {
            return null;
        }

        if (\class_exists(SubscriptionsRecurringDataStruct::class) && $recurring instanceof SubscriptionsRecurringDataStruct) {
            return $recurring->getSubscriptions();
        }

        /** @deprecated tag:v11.0.0 - Will be removed with 6.8.0.0 */
        if ($recurring instanceof SubscriptionRecurringDataStruct) {
            return new SubscriptionCollection([$recurring->getSubscription()]);
        }

        throw new SubscriptionTypeNotSupportedException($recurring::class);
    }

    public function requestVaulting(VaultablePaymentSourceInterface $paymentSource): void
    {
        $vault = new Vault();
        $vault->setStoreInVault(Vault::STORE_IN_VAULT_ON_SUCCESS);
        $vault->setUsageType(Vault::USAGE_TYPE_MERCHANT);

        $attributes = new Attributes();
        $attributes->setVault($vault);

        $paymentSource->setAttributes($attributes);
    }

    /**
     * @internal
     */
    public function shouldRequestVaulting(
        ?SalesChannelContext $context = null,
        ?ParameterBag $bag = null,
        ?PaymentTransactionStruct $paymentTransaction = null,
    ): bool {
        if ($context && $this->isSubscriptionContext($context)) {
            return true;
        }

        // test mode, for a test session or a test order, saves no payment methods for the customer, see saveToken()
        if ($bag && $bag->getBoolean(VaultTokenService::REQUEST_CREATE_VAULT) && !$this->testModeScope->isActive()) {
            return true;
        }

        if ($paymentTransaction && $this->getSubscriptions($paymentTransaction)) {
            return true;
        }

        return false;
    }

    /**
     * Whether the checkout contains a subscription, either as its own subscription cart or mixed into the regular cart
     *
     * @internal
     */
    public function isSubscriptionContext(SalesChannelContext $context): bool
    {
        return $context->hasExtension('subscription')
            || (\class_exists(PlanIntervalMappingStruct::class) && $context->getExtensionOfType('subscriptionManagedContexts', PlanIntervalMappingStruct::class)?->all());
    }

    private function saveTokenToSubscriptions(SubscriptionCollection $subscriptions, string $tokenId, string $paymentMethodId, Context $context): void
    {
        if ($this->subscriptionRepository === null) {
            throw new ServiceNotFoundException('subscription.repository');
        }

        $this->subscriptionRepository->upsert(\array_values($subscriptions->map(fn (SubscriptionEntity $subscription) => [
            'id' => $subscription->getId(),
            'customFields' => [
                $this->getSubscriptionCustomFieldKey($paymentMethodId) => $tokenId,
            ],
        ])), $context);
    }

    private function saveTokenToCustomer(string $tokenId, string $paymentMethodId, string $customerId, Context $context): void
    {
        $this->customerRepository->upsert([[
            'id' => $customerId,
            CustomerExtension::CUSTOMER_VAULT_TOKEN_MAPPING_EXTENSION => [[
                'customerId' => $customerId,
                'paymentMethodId' => $paymentMethodId,
                'tokenId' => $tokenId,
            ]],
        ]], $context);
    }

    private function createTokenCriteria(string $customerId, string $paymentMethodId): Criteria
    {
        $criteria = new Criteria();
        $criteria->setLimit(1);
        $criteria->addFilter(new EqualsFilter('customerId', $customerId));
        $criteria->addFilter(new EqualsFilter('paymentMethodId', $paymentMethodId));

        return $criteria;
    }

    private function findTokenId(string $token, string $customerId, Context $context): ?string
    {
        $criteria = new Criteria();
        $criteria->addFilter(new EqualsFilter('token', $token));
        $criteria->addFilter(new EqualsFilter('customerId', $customerId));

        return $this->vaultTokenRepository->searchIds($criteria, $context)->firstId();
    }

    private function getSubscriptionCustomFieldKey(string $paymentMethodId): string
    {
        return \sprintf(self::CUSTOM_FIELD_SUBSCRIPTION_VAULT, $paymentMethodId);
    }
}
