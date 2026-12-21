<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Unit\Checkout\Payment\Service;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Commercial\Subscription\Checkout\Cart\Recurring\SubscriptionRecurringDataStruct;
use Shopware\Commercial\Subscription\Checkout\Cart\Recurring\SubscriptionsRecurringDataStruct;
use Shopware\Commercial\Subscription\Entity\Subscription\SubscriptionCollection;
use Shopware\Commercial\Subscription\Entity\Subscription\SubscriptionDefinition;
use Shopware\Commercial\Subscription\Entity\Subscription\SubscriptionEntity;
use Shopware\Commercial\Subscription\Framework\Struct\PlanIntervalMappingStruct;
use Shopware\Core\Checkout\Customer\CustomerCollection;
use Shopware\Core\Checkout\Customer\CustomerDefinition;
use Shopware\Core\Checkout\Order\Aggregate\OrderCustomer\OrderCustomerEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionEntity;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Checkout\Payment\Cart\PaymentTransactionStruct;
use Shopware\Core\Checkout\Payment\Cart\Recurring\RecurringDataStruct;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\Feature;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Struct\ArrayStruct;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Framework\Validation\DataBag\RequestDataBag;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\Test\Generator;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;
use Shopware\PayPalSDK\Struct\V2\Order\PaymentSource\Common\Attributes;
use Shopware\PayPalSDK\Struct\V2\Order\PaymentSource\Common\Attributes\Vault;
use Shopware\PayPalSDK\Struct\V2\Order\PaymentSource\Paypal;
use Swag\PayPal\Checkout\Exception\SubscriptionTypeNotSupportedException;
use Swag\PayPal\Checkout\Payment\Service\VaultTokenService;
use Swag\PayPal\Checkout\TestMode\TestModeScope;
use Swag\PayPal\DataAbstractionLayer\Extension\CustomerExtension;
use Swag\PayPal\DataAbstractionLayer\VaultToken\VaultTokenCollection;
use Swag\PayPal\DataAbstractionLayer\VaultToken\VaultTokenDefinition;
use Swag\PayPal\DataAbstractionLayer\VaultToken\VaultTokenEntity;
use Swag\PayPal\SwagPayPal;
use Symfony\Component\DependencyInjection\Exception\ServiceNotFoundException;
use Symfony\Component\HttpFoundation\ParameterBag;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(VaultTokenService::class)]
class VaultTokenServiceTest extends TestCase
{
    public function testGetAvailableTokenFromSubscription(): void
    {
        if (!\class_exists(SubscriptionDefinition::class)) {
            static::markTestSkipped('Commercial is not available');
        }

        $token = new VaultTokenEntity();
        $token->setId(Uuid::randomHex());

        $subscription = new SubscriptionEntity();
        $subscription->setId(Uuid::randomHex());
        $subscription->setNextSchedule(new \DateTime());
        $subscription->setCustomFields(['swagPaypalVaultToken_payment-method-id' => $token->getId()]);

        $transaction = new OrderTransactionEntity();
        $transaction->setId(Uuid::randomHex());
        $transaction->setPaymentMethodId('payment-method-id');

        $order = new OrderEntity();
        $order->setId(Uuid::randomHex());
        $orderCustomer = new OrderCustomerEntity();
        $orderCustomer->setCustomerId('customer-id');
        $order->setOrderCustomer($orderCustomer);

        /** @var StaticEntityRepository<VaultTokenCollection> $vaultTokenRepository */
        $vaultTokenRepository = new StaticEntityRepository([static function (Criteria $criteria) use ($token) {
            static::assertSame([$token->getId()], $criteria->getIds());
            static::assertCount(2, $criteria->getFilters());
            static::assertInstanceOf(EqualsFilter::class, $criteria->getFilters()[0]);
            static::assertSame('customerId', $criteria->getFilters()[0]->getField());
            static::assertSame('customer-id', $criteria->getFilters()[0]->getValue());
            static::assertInstanceOf(EqualsFilter::class, $criteria->getFilters()[1]);
            static::assertSame('paymentMethodId', $criteria->getFilters()[1]->getField());
            static::assertSame('payment-method-id', $criteria->getFilters()[1]->getValue());

            return new VaultTokenCollection([$token]);
        }], new VaultTokenDefinition());

        /** @var StaticEntityRepository<CustomerCollection> $customerRepository */
        $customerRepository = new StaticEntityRepository([], new CustomerDefinition());
        /** @var StaticEntityRepository<SubscriptionCollection> $subscriptionRepository */
        $subscriptionRepository = new StaticEntityRepository([], new SubscriptionDefinition());

        $vaultTokenService = new VaultTokenService(
            $vaultTokenRepository,
            $customerRepository,
            $subscriptionRepository,
            new TestModeScope(),
        );

        /** @deprecated tag:v11.0.0 - Condition will always be true */
        if (\class_exists(SubscriptionsRecurringDataStruct::class)) {
            $recurring = new SubscriptionsRecurringDataStruct(new SubscriptionCollection([$subscription]));
        } else {
            $recurring = new SubscriptionRecurringDataStruct($subscription);
        }

        static::assertSame($token, $vaultTokenService->getAvailableToken(
            new PaymentTransactionStruct($transaction->getId(), recurring: $recurring),
            $transaction,
            $order,
            Context::createDefaultContext()
        ));
    }

    public function testGetAvailableTokenFromSubscriptionWithoutToken(): void
    {
        if (!\class_exists(SubscriptionDefinition::class)) {
            static::markTestSkipped('Commercial is not available');
        }

        $subscription = new SubscriptionEntity();
        $subscription->setId(Uuid::randomHex());
        $subscription->setNextSchedule(new \DateTime());

        $transaction = new OrderTransactionEntity();
        $transaction->setId(Uuid::randomHex());
        $transaction->setPaymentMethodId('payment-method-id');

        $order = new OrderEntity();
        $order->setId(Uuid::randomHex());
        $orderCustomer = new OrderCustomerEntity();
        $orderCustomer->setCustomerId('customer-id');
        $order->setOrderCustomer($orderCustomer);

        /** @var StaticEntityRepository<VaultTokenCollection> $vaultTokenRepository */
        $vaultTokenRepository = new StaticEntityRepository([static function (Criteria $criteria) {
            static::assertCount(3, $criteria->getFilters());
            static::assertInstanceOf(EqualsFilter::class, $criteria->getFilters()[0]);
            static::assertSame('customerId', $criteria->getFilters()[0]->getField());
            static::assertSame('customer-id', $criteria->getFilters()[0]->getValue());
            static::assertInstanceOf(EqualsFilter::class, $criteria->getFilters()[1]);
            static::assertSame('paymentMethodId', $criteria->getFilters()[1]->getField());
            static::assertSame('payment-method-id', $criteria->getFilters()[1]->getValue());
            static::assertInstanceOf(EqualsFilter::class, $criteria->getFilters()[2]);
            static::assertSame('mainMapping.customerId', $criteria->getFilters()[2]->getField());
            static::assertSame('customer-id', $criteria->getFilters()[2]->getValue());

            return new VaultTokenCollection([]);
        }], new VaultTokenDefinition());

        /** @var StaticEntityRepository<CustomerCollection> $customerRepository */
        $customerRepository = new StaticEntityRepository([], new CustomerDefinition());
        /** @var StaticEntityRepository<SubscriptionCollection> $subscriptionRepository */
        $subscriptionRepository = new StaticEntityRepository([], new SubscriptionDefinition());

        $vaultTokenService = new VaultTokenService(
            $vaultTokenRepository,
            $customerRepository,
            $subscriptionRepository,
            new TestModeScope(),
        );

        /** @deprecated tag:v11.0.0 - Condition will always be true */
        if (\class_exists(SubscriptionsRecurringDataStruct::class)) {
            $recurring = new SubscriptionsRecurringDataStruct(new SubscriptionCollection([$subscription]));
        } else {
            $recurring = new SubscriptionRecurringDataStruct($subscription);
        }

        static::assertNull($vaultTokenService->getAvailableToken(
            new PaymentTransactionStruct($transaction->getId(), recurring: $recurring),
            $transaction,
            $order,
            Context::createDefaultContext()
        ));
    }

    public function testGetAvailableTokenFromCustomer(): void
    {
        $token = new VaultTokenEntity();
        $token->setId(Uuid::randomHex());

        $transaction = new OrderTransactionEntity();
        $transaction->setId(Uuid::randomHex());
        $transaction->setPaymentMethodId('payment-method-id');

        $order = new OrderEntity();
        $order->setId(Uuid::randomHex());
        $orderCustomer = new OrderCustomerEntity();
        $orderCustomer->setCustomerId('customer-id');
        $order->setOrderCustomer($orderCustomer);

        /** @var StaticEntityRepository<VaultTokenCollection> $vaultTokenRepository */
        $vaultTokenRepository = new StaticEntityRepository([static function (Criteria $criteria) use ($token) {
            static::assertCount(3, $criteria->getFilters());
            static::assertInstanceOf(EqualsFilter::class, $criteria->getFilters()[0]);
            static::assertSame('customerId', $criteria->getFilters()[0]->getField());
            static::assertSame('customer-id', $criteria->getFilters()[0]->getValue());
            static::assertInstanceOf(EqualsFilter::class, $criteria->getFilters()[1]);
            static::assertSame('paymentMethodId', $criteria->getFilters()[1]->getField());
            static::assertSame('payment-method-id', $criteria->getFilters()[1]->getValue());
            static::assertInstanceOf(EqualsFilter::class, $criteria->getFilters()[2]);
            static::assertSame('mainMapping.customerId', $criteria->getFilters()[2]->getField());
            static::assertSame('customer-id', $criteria->getFilters()[2]->getValue());

            return new VaultTokenCollection([$token]);
        }], new VaultTokenDefinition());

        /** @var StaticEntityRepository<CustomerCollection> $customerRepository */
        $customerRepository = new StaticEntityRepository([], new CustomerDefinition());

        $vaultTokenService = new VaultTokenService(
            $vaultTokenRepository,
            $customerRepository,
            null,
            new TestModeScope(),
        );

        static::assertSame($token, $vaultTokenService->getAvailableToken(
            new PaymentTransactionStruct($transaction->getId()),
            $transaction,
            $order,
            Context::createDefaultContext()
        ));
    }

    public function testGetAvailableTokenWithoutCustomerIdInOrder(): void
    {
        if (!\class_exists(SubscriptionDefinition::class)) {
            static::markTestSkipped('Commercial is not available');
        }

        /** @var StaticEntityRepository<VaultTokenCollection> $vaultTokenRepository */
        $vaultTokenRepository = new StaticEntityRepository([], new VaultTokenDefinition());
        /** @var StaticEntityRepository<CustomerCollection> $customerRepository */
        $customerRepository = new StaticEntityRepository([], new CustomerDefinition());
        /** @var StaticEntityRepository<SubscriptionCollection> $subscriptionRepository */
        $subscriptionRepository = new StaticEntityRepository([], new SubscriptionDefinition());

        $vaultTokenService = new VaultTokenService(
            $vaultTokenRepository,
            $customerRepository,
            $subscriptionRepository,
            new TestModeScope(),
        );

        static::assertNull($vaultTokenService->getAvailableToken(
            new PaymentTransactionStruct(Uuid::randomHex()),
            new OrderTransactionEntity(),
            new OrderEntity(),
            Context::createDefaultContext()
        ));
    }

    public function testGetTokenForPaymentOfTheCustomerUsesTheSavedToken(): void
    {
        if (!\class_exists(SubscriptionDefinition::class)) {
            static::markTestSkipped('Commercial is not available');
        }

        $savedToken = new VaultTokenEntity();
        $savedToken->setId(Uuid::randomHex());

        // e.g. a failed renewal the customer pays on the edit order page, which shows them their saved token
        $subscription = $this->createSubscription();
        $subscription->setCustomFields(['swagPaypalVaultToken_payment-method-id' => 'subscription-token-id']);
        $transaction = $this->createOrderTransaction(null);

        /** @var StaticEntityRepository<VaultTokenCollection> $vaultTokenRepository */
        $vaultTokenRepository = new StaticEntityRepository([static function (Criteria $criteria) use ($savedToken) {
            static::assertSame([], $criteria->getIds());
            static::assertCount(3, $criteria->getFilters());
            static::assertInstanceOf(EqualsFilter::class, $criteria->getFilters()[0]);
            static::assertSame('customerId', $criteria->getFilters()[0]->getField());
            static::assertSame('customer-id', $criteria->getFilters()[0]->getValue());
            static::assertInstanceOf(EqualsFilter::class, $criteria->getFilters()[1]);
            static::assertSame('paymentMethodId', $criteria->getFilters()[1]->getField());
            static::assertSame('payment-method-id', $criteria->getFilters()[1]->getValue());
            static::assertInstanceOf(EqualsFilter::class, $criteria->getFilters()[2]);
            static::assertSame('mainMapping.customerId', $criteria->getFilters()[2]->getField());
            static::assertSame('customer-id', $criteria->getFilters()[2]->getValue());

            return new VaultTokenCollection([$savedToken]);
        }], new VaultTokenDefinition());
        /** @var StaticEntityRepository<CustomerCollection> $customerRepository */
        $customerRepository = new StaticEntityRepository([], new CustomerDefinition());

        $vaultTokenService = new VaultTokenService($vaultTokenRepository, $customerRepository, null, new TestModeScope());

        static::assertSame($savedToken, $vaultTokenService->getTokenForPayment(
            new PaymentTransactionStruct($transaction->getId(), recurring: $this->createRecurring($subscription)),
            $transaction,
            $this->createOrder(),
            Context::createDefaultContext(),
            false,
        ));
    }

    public function testGetTokenForPaymentOfARenewalUsesTheTokenOfTheSubscription(): void
    {
        if (!\class_exists(SubscriptionDefinition::class)) {
            static::markTestSkipped('Commercial is not available');
        }

        $subscriptionToken = new VaultTokenEntity();
        $subscriptionToken->setId(Uuid::randomHex());

        $subscription = $this->createSubscription();
        $subscription->setCustomFields(['swagPaypalVaultToken_payment-method-id' => $subscriptionToken->getId()]);
        $transaction = $this->createOrderTransaction(null);

        /** @var StaticEntityRepository<VaultTokenCollection> $vaultTokenRepository */
        $vaultTokenRepository = new StaticEntityRepository([static function (Criteria $criteria) use ($subscriptionToken) {
            static::assertSame([$subscriptionToken->getId()], $criteria->getIds());
            static::assertCount(2, $criteria->getFilters());

            return new VaultTokenCollection([$subscriptionToken]);
        }], new VaultTokenDefinition());
        /** @var StaticEntityRepository<CustomerCollection> $customerRepository */
        $customerRepository = new StaticEntityRepository([], new CustomerDefinition());

        $vaultTokenService = new VaultTokenService($vaultTokenRepository, $customerRepository, null, new TestModeScope());

        static::assertSame($subscriptionToken, $vaultTokenService->getTokenForPayment(
            new PaymentTransactionStruct($transaction->getId(), recurring: $this->createRecurring($subscription)),
            $transaction,
            $this->createOrder(),
            Context::createDefaultContext(),
            true,
        ));
    }

    public function testGetTokenForPaymentWithoutCustomerIdInOrder(): void
    {
        /** @var StaticEntityRepository<SubscriptionCollection> $subscriptionRepository */
        $subscriptionRepository = new StaticEntityRepository([]);

        static::assertNull($this->createVaultTokenService($subscriptionRepository)->getTokenForPayment(
            new PaymentTransactionStruct(Uuid::randomHex()),
            $this->createOrderTransaction(null),
            new OrderEntity(),
            Context::createDefaultContext(),
            false,
        ));
    }

    public function testRequestVaultingStoresOnSuccessForMerchantUsage(): void
    {
        $paymentSource = new Paypal();

        /** @var StaticEntityRepository<VaultTokenCollection> $vaultTokenRepository */
        $vaultTokenRepository = new StaticEntityRepository([], new VaultTokenDefinition());
        /** @var StaticEntityRepository<CustomerCollection> $customerRepository */
        $customerRepository = new StaticEntityRepository([], new CustomerDefinition());
        /** @var StaticEntityRepository<SubscriptionCollection> $subscriptionRepository */
        $subscriptionRepository = new StaticEntityRepository([]);

        $vaultTokenService = new VaultTokenService(
            $vaultTokenRepository,
            $customerRepository,
            $subscriptionRepository,
            new TestModeScope(),
        );

        $vaultTokenService->requestVaulting($paymentSource);
        static::assertSame('ON_SUCCESS', $paymentSource->getAttributes()?->getVault()?->getStoreInVault());
        static::assertSame('MERCHANT', $paymentSource->getAttributes()->getVault()->getUsageType());
    }

    public function testGetSubscriptionsReturnsTheSubscriptionsOfARecurringTransaction(): void
    {
        if (!\class_exists(SubscriptionDefinition::class)) {
            static::markTestSkipped('Commercial is not available');
        }

        $subscription = new SubscriptionEntity();
        $subscription->setId(Uuid::randomHex());
        $subscription->setNextSchedule(new \DateTime());
        $subscriptions = new SubscriptionCollection([$subscription]);

        /** @var StaticEntityRepository<VaultTokenCollection> $vaultTokenRepository */
        $vaultTokenRepository = new StaticEntityRepository([], new VaultTokenDefinition());
        /** @var StaticEntityRepository<CustomerCollection> $customerRepository */
        $customerRepository = new StaticEntityRepository([], new CustomerDefinition());
        /** @var StaticEntityRepository<SubscriptionCollection> $subscriptionRepository */
        $subscriptionRepository = new StaticEntityRepository([], new SubscriptionDefinition());

        $vaultTokenService = new VaultTokenService(
            $vaultTokenRepository,
            $customerRepository,
            $subscriptionRepository,
            new TestModeScope(),
        );

        /** @deprecated tag:v11.0.0 - Condition will always be true */
        if (\class_exists(SubscriptionsRecurringDataStruct::class)) {
            $recurring = new SubscriptionsRecurringDataStruct($subscriptions);
        } else {
            $recurring = new SubscriptionRecurringDataStruct($subscription);
        }

        static::assertEquals($subscriptions, $vaultTokenService->getSubscriptions(
            new PaymentTransactionStruct(Uuid::randomHex(), recurring: $recurring),
        ));
    }

    public function testGetSubscriptionNonRecurring(): void
    {
        /** @var StaticEntityRepository<VaultTokenCollection> $vaultTokenRepository */
        $vaultTokenRepository = new StaticEntityRepository([], new VaultTokenDefinition());
        /** @var StaticEntityRepository<CustomerCollection> $customerRepository */
        $customerRepository = new StaticEntityRepository([], new CustomerDefinition());
        /** @var StaticEntityRepository<SubscriptionCollection> $subscriptionRepository */
        $subscriptionRepository = new StaticEntityRepository([]);

        $vaultTokenService = new VaultTokenService(
            $vaultTokenRepository,
            $customerRepository,
            $subscriptionRepository,
            new TestModeScope(),
        );

        static::assertNull($vaultTokenService->getSubscriptions(
            new PaymentTransactionStruct(Uuid::randomHex()),
        ));
    }

    public function testGetSubscriptionOfUnknownType(): void
    {
        /** @var StaticEntityRepository<VaultTokenCollection> $vaultTokenRepository */
        $vaultTokenRepository = new StaticEntityRepository([], new VaultTokenDefinition());
        /** @var StaticEntityRepository<CustomerCollection> $customerRepository */
        $customerRepository = new StaticEntityRepository([], new CustomerDefinition());
        /** @var StaticEntityRepository<SubscriptionCollection> $subscriptionRepository */
        $subscriptionRepository = new StaticEntityRepository([]);

        $vaultTokenService = new VaultTokenService(
            $vaultTokenRepository,
            $customerRepository,
            $subscriptionRepository,
            new TestModeScope(),
        );

        $this->expectException(SubscriptionTypeNotSupportedException::class);
        $vaultTokenService->getSubscriptions(new PaymentTransactionStruct(Uuid::randomHex(), recurring: new RecurringDataStruct(Uuid::randomHex(), new \DateTime())));
    }

    public function testSaveTokenToCustomer(): void
    {
        /** @var StaticEntityRepository<VaultTokenCollection> $vaultTokenRepository */
        $vaultTokenRepository = new StaticEntityRepository([[]], new VaultTokenDefinition());
        /** @var StaticEntityRepository<CustomerCollection> $customerRepository */
        $customerRepository = new StaticEntityRepository([], new CustomerDefinition());
        /** @var StaticEntityRepository<SubscriptionCollection> $subscriptionRepository */
        $subscriptionRepository = new StaticEntityRepository([]);

        $vaultTokenService = new VaultTokenService(
            $vaultTokenRepository,
            $customerRepository,
            $subscriptionRepository,
            new TestModeScope(),
        );

        $transaction = new OrderTransactionEntity();
        $transaction->setId(Uuid::randomHex());
        $transaction->setPaymentMethodId('payment-method-id');

        $order = new OrderEntity();
        $order->setId(Uuid::randomHex());
        $orderCustomer = new OrderCustomerEntity();
        $orderCustomer->setCustomerId('customer-id');
        $order->setOrderCustomer($orderCustomer);

        $context = Context::createDefaultContext();
        $customerId = 'customer-id';
        $vault = (new Vault())->assign(['id' => 'vault-id', 'customer' => ['id' => 'customer-id']]);
        $attributes = new Attributes();
        $attributes->setVault($vault);
        $paymentSource = new Paypal();
        $paymentSource->setEmailAddress('test@hatoken.de');
        $paymentSource->setAttributes($attributes);
        $vaultTokenService->saveToken(new PaymentTransactionStruct($transaction->getId()), $transaction, $paymentSource, $customerId, $context);

        static::assertArrayHasKey('id', $vaultTokenRepository->upserts[0][0]);
        static::assertSame($vaultTokenRepository->upserts[0][0]['token'], 'vault-id');
        static::assertSame($vaultTokenRepository->upserts[0][0]['tokenCustomer'], 'customer-id');
        static::assertSame($vaultTokenRepository->upserts[0][0]['paymentMethodId'], $transaction->getPaymentMethodId());
        static::assertSame($vaultTokenRepository->upserts[0][0]['identifier'], $paymentSource->getVaultIdentifier());
        static::assertSame($vaultTokenRepository->upserts[0][0]['customerId'], $customerId);

        static::assertSame([
            'id' => $customerId,
            CustomerExtension::CUSTOMER_VAULT_TOKEN_MAPPING_EXTENSION => [[
                'customerId' => $customerId,
                'paymentMethodId' => $transaction->getPaymentMethodId(),
                'tokenId' => $vaultTokenRepository->upserts[0][0]['id'],
            ]],
        ], $customerRepository->upserts[0][0]);
    }

    public function testSaveTokenToSubscription(): void
    {
        if (!\class_exists(SubscriptionDefinition::class)) {
            static::markTestSkipped('Commercial is not available');
        }

        /** @var StaticEntityRepository<VaultTokenCollection> $vaultTokenRepository */
        $vaultTokenRepository = new StaticEntityRepository([[]], new VaultTokenDefinition());
        /** @var StaticEntityRepository<CustomerCollection> $customerRepository */
        $customerRepository = new StaticEntityRepository([], new CustomerDefinition());
        /** @var StaticEntityRepository<SubscriptionCollection> $subscriptionRepository */
        $subscriptionRepository = new StaticEntityRepository([], new SubscriptionDefinition());

        $vaultTokenService = new VaultTokenService(
            $vaultTokenRepository,
            $customerRepository,
            $subscriptionRepository,
            new TestModeScope(),
        );

        $transaction = new OrderTransactionEntity();
        $transaction->setId(Uuid::randomHex());
        $transaction->setPaymentMethodId('payment-method-id');

        $subscription = new SubscriptionEntity();
        $subscription->setId(Uuid::randomHex());
        $subscription->setNextSchedule(new \DateTime());

        $context = Context::createDefaultContext();
        $customerId = 'customer-id';
        $vault = (new Vault())->assign(['id' => 'vault-id', 'customer' => ['id' => 'customer-id']]);
        $attributes = new Attributes();
        $attributes->setVault($vault);
        $paymentSource = new Paypal();
        $paymentSource->setEmailAddress('test@hatoken.de');
        $paymentSource->setAttributes($attributes);

        /** @deprecated tag:v11.0.0 - Condition will always be true */
        if (\class_exists(SubscriptionsRecurringDataStruct::class)) {
            $recurring = new SubscriptionsRecurringDataStruct(new SubscriptionCollection([$subscription]));
        } else {
            $recurring = new SubscriptionRecurringDataStruct($subscription);
        }

        $vaultTokenService->saveToken(
            new PaymentTransactionStruct($transaction->getId(), recurring: $recurring),
            $transaction,
            $paymentSource,
            $customerId,
            $context,
        );

        static::assertSame($vaultTokenRepository->upserts[0][0]['token'], 'vault-id');
        static::assertSame($vaultTokenRepository->upserts[0][0]['tokenCustomer'], 'customer-id');
        static::assertSame($vaultTokenRepository->upserts[0][0]['paymentMethodId'], $transaction->getPaymentMethodId());
        static::assertSame($vaultTokenRepository->upserts[0][0]['identifier'], $paymentSource->getVaultIdentifier());
        static::assertSame($vaultTokenRepository->upserts[0][0]['customerId'], $customerId);

        static::assertSame([
            'id' => $subscription->getId(),
            'customFields' => [
                'swagPaypalVaultToken_payment-method-id' => $vaultTokenRepository->upserts[0][0]['id'],
            ],
        ], $subscriptionRepository->upserts[0][0]);
    }

    public function testSaveTokenToSubscriptionWithoutRepository(): void
    {
        if (!\class_exists(SubscriptionDefinition::class)) {
            static::markTestSkipped('Commercial is not available');
        }

        /** @var StaticEntityRepository<VaultTokenCollection> $vaultTokenRepository */
        $vaultTokenRepository = new StaticEntityRepository([[]], new VaultTokenDefinition());
        /** @var StaticEntityRepository<CustomerCollection> $customerRepository */
        $customerRepository = new StaticEntityRepository([], new CustomerDefinition());

        $vaultTokenService = new VaultTokenService(
            $vaultTokenRepository,
            $customerRepository,
            null,
            new TestModeScope(),
        );

        $transaction = new OrderTransactionEntity();
        $transaction->setId(Uuid::randomHex());
        $transaction->setPaymentMethodId('payment-method-id');

        $subscription = new SubscriptionEntity();
        $subscription->setId(Uuid::randomHex());
        $subscription->setNextSchedule(new \DateTime());

        $context = Context::createDefaultContext();
        $customerId = 'customer-id';
        $vault = new Vault();
        $vault->setId('vault-id');
        $attributes = new Attributes();
        $attributes->setVault($vault);
        $paymentSource = new Paypal();
        $paymentSource->setEmailAddress('test@hatoken.de');
        $paymentSource->setAttributes($attributes);

        /** @deprecated tag:v11.0.0 - Condition will always be true */
        if (\class_exists(SubscriptionsRecurringDataStruct::class)) {
            $recurring = new SubscriptionsRecurringDataStruct(new SubscriptionCollection([$subscription]));
        } else {
            $recurring = new SubscriptionRecurringDataStruct($subscription);
        }

        $this->expectException(ServiceNotFoundException::class);
        $vaultTokenService->saveToken(
            new PaymentTransactionStruct($transaction->getId(), recurring: $recurring),
            $transaction,
            $paymentSource,
            $customerId,
            $context,
        );
    }

    public function testSaveUsedTokenToSubscriptions(): void
    {
        if (!\class_exists(SubscriptionsRecurringDataStruct::class)) {
            static::markTestSkipped('Commercial with mixed cart subscriptions is not available');
        }

        // any search fails, as the customer's saved token may have changed since the PayPal order was created
        /** @var StaticEntityRepository<VaultTokenCollection> $vaultTokenRepository */
        $vaultTokenRepository = new StaticEntityRepository([], new VaultTokenDefinition());
        /** @var StaticEntityRepository<CustomerCollection> $customerRepository */
        $customerRepository = new StaticEntityRepository([], new CustomerDefinition());
        /** @var StaticEntityRepository<SubscriptionCollection> $subscriptionRepository */
        $subscriptionRepository = new StaticEntityRepository([], new SubscriptionDefinition());

        $vaultTokenService = new VaultTokenService(
            $vaultTokenRepository,
            $customerRepository,
            $subscriptionRepository,
            new TestModeScope(),
        );

        $transaction = $this->createOrderTransaction('token-id');
        $subscription = $this->createSubscription();
        // e.g. a failed renewal the customer paid with their saved token instead of the one of the subscription
        $otherSubscription = $this->createSubscription();
        $otherSubscription->setCustomFields(['swagPaypalVaultToken_payment-method-id' => 'other-token-id']);

        $vaultTokenService->saveUsedTokenToSubscriptions(
            new PaymentTransactionStruct($transaction->getId(), recurring: new SubscriptionsRecurringDataStruct(new SubscriptionCollection([$subscription, $otherSubscription]))),
            $transaction,
            Context::createDefaultContext(),
        );

        static::assertSame([[
            [
                'id' => $subscription->getId(),
                'customFields' => ['swagPaypalVaultToken_payment-method-id' => 'token-id'],
            ],
            [
                'id' => $otherSubscription->getId(),
                'customFields' => ['swagPaypalVaultToken_payment-method-id' => 'token-id'],
            ],
        ]], $subscriptionRepository->upserts);
        static::assertSame([], $vaultTokenRepository->upserts);
        static::assertSame([], $customerRepository->upserts);
    }

    public function testSaveUsedTokenToSubscriptionsKeepsSavedToken(): void
    {
        if (!\class_exists(SubscriptionDefinition::class)) {
            static::markTestSkipped('Commercial is not available');
        }

        /** @var StaticEntityRepository<SubscriptionCollection> $subscriptionRepository */
        $subscriptionRepository = new StaticEntityRepository([], new SubscriptionDefinition());
        $vaultTokenService = $this->createVaultTokenService($subscriptionRepository);

        $transaction = $this->createOrderTransaction('token-id');
        $subscription = $this->createSubscription();
        $subscription->setCustomFields(['swagPaypalVaultToken_payment-method-id' => 'token-id']);

        $vaultTokenService->saveUsedTokenToSubscriptions(
            new PaymentTransactionStruct($transaction->getId(), recurring: $this->createRecurring($subscription)),
            $transaction,
            Context::createDefaultContext(),
        );

        static::assertSame([], $subscriptionRepository->upserts);
    }

    public function testSaveUsedTokenToSubscriptionsWithoutUsedToken(): void
    {
        if (!\class_exists(SubscriptionDefinition::class)) {
            static::markTestSkipped('Commercial is not available');
        }

        /** @var StaticEntityRepository<SubscriptionCollection> $subscriptionRepository */
        $subscriptionRepository = new StaticEntityRepository([], new SubscriptionDefinition());
        $vaultTokenService = $this->createVaultTokenService($subscriptionRepository);

        // e.g. a prepared order, whose new payment method `saveToken` or the webhook saves
        $transaction = $this->createOrderTransaction(null);

        $vaultTokenService->saveUsedTokenToSubscriptions(
            new PaymentTransactionStruct($transaction->getId(), recurring: $this->createRecurring($this->createSubscription())),
            $transaction,
            Context::createDefaultContext(),
        );

        static::assertSame([], $subscriptionRepository->upserts);
    }

    public function testSaveUsedTokenToSubscriptionsWithoutSubscription(): void
    {
        /** @var StaticEntityRepository<SubscriptionCollection> $subscriptionRepository */
        $subscriptionRepository = new StaticEntityRepository([]);
        $vaultTokenService = $this->createVaultTokenService($subscriptionRepository);

        $transaction = $this->createOrderTransaction('token-id');

        $vaultTokenService->saveUsedTokenToSubscriptions(
            new PaymentTransactionStruct($transaction->getId()),
            $transaction,
            Context::createDefaultContext(),
        );

        static::assertSame([], $subscriptionRepository->upserts);
    }

    /**
     * @param array<string, mixed> $args
     */
    #[DataProvider('shouldRequestVaultingDataProvider')]
    public function testShouldRequestVaulting(array $args, bool $expected): void
    {
        if (!\class_exists(SubscriptionDefinition::class)) {
            static::markTestSkipped('Commercial is not available');
        }

        /** @var StaticEntityRepository<VaultTokenCollection> $vaultTokenRepository */
        $vaultTokenRepository = new StaticEntityRepository([[]], new VaultTokenDefinition());
        /** @var StaticEntityRepository<CustomerCollection> $customerRepository */
        $customerRepository = new StaticEntityRepository([], new CustomerDefinition());

        $vaultTokenService = new VaultTokenService(
            $vaultTokenRepository,
            $customerRepository,
            null,
            new TestModeScope(),
        );

        $result = $vaultTokenService->shouldRequestVaulting(...$args);

        static::assertSame($expected, $result);
    }

    public static function shouldRequestVaultingDataProvider(): \Generator
    {
        yield 'empty' => [[], false];

        if (!\class_exists(SubscriptionDefinition::class)) {
            return;
        }

        $salesChannelContext = Generator::generateSalesChannelContext();
        yield 'non subscription context' => [['context' => clone $salesChannelContext], false];

        $salesChannelContext->addExtension('subscription', new ArrayStruct());
        yield 'subscription context' => [['context' => clone $salesChannelContext], true];

        if (\class_exists(PlanIntervalMappingStruct::class)) {
            $salesChannelContext->removeExtension('subscription');
            /** @var PlanIntervalMappingStruct<SalesChannelContext> $managedContexts */
            $managedContexts = new PlanIntervalMappingStruct();
            $salesChannelContext->addExtension('subscriptionManagedContexts', $managedContexts);
            yield 'empty managed subscription context' => [['context' => clone $salesChannelContext], false];

            $managedContexts->set('id', 'id', $salesChannelContext);
            yield 'managed subscription context' => [['context' => $salesChannelContext], true];
        }

        $bag = new RequestDataBag();
        yield 'empty parameter bag' => [['bag' => clone $bag], false];

        $bag->set(VaultTokenService::REQUEST_CREATE_VAULT, true);
        yield 'parameter bag' => [['bag' => clone $bag], true];

        $subscription = new SubscriptionEntity();
        $subscription->setId('subscription-id');
        $subscription->setNextSchedule(new \DateTimeImmutable());

        /** @deprecated tag:v11.0.0 - Condition will always be true */
        if (\class_exists(SubscriptionsRecurringDataStruct::class)) {
            yield 'payment transaction struct' => [
                ['paymentTransaction' => new PaymentTransactionStruct('id', recurring: new SubscriptionsRecurringDataStruct(new SubscriptionCollection([$subscription])))],
                true,
            ];
        }

        /** @deprecated tag:v11.0.0 - Will be removed in v6.8.0 */
        if (!Feature::isActive('v6.8.0.0')) {
            yield 'payment transaction struct deprecated' => [
                ['paymentTransaction' => new PaymentTransactionStruct('id', recurring: new SubscriptionRecurringDataStruct($subscription))],
                true,
            ];
        }
    }

    #[DataProvider('isSubscriptionContextDataProvider')]
    public function testIsSubscriptionContext(SalesChannelContext $salesChannelContext, bool $expected): void
    {
        /** @var StaticEntityRepository<VaultTokenCollection> $vaultTokenRepository */
        $vaultTokenRepository = new StaticEntityRepository([], new VaultTokenDefinition());
        /** @var StaticEntityRepository<CustomerCollection> $customerRepository */
        $customerRepository = new StaticEntityRepository([], new CustomerDefinition());

        $vaultTokenService = new VaultTokenService(
            $vaultTokenRepository,
            $customerRepository,
            null,
            new TestModeScope(),
        );

        static::assertSame($expected, $vaultTokenService->isSubscriptionContext($salesChannelContext));
    }

    public static function isSubscriptionContextDataProvider(): \Generator
    {
        $salesChannelContext = Generator::generateSalesChannelContext();
        yield 'regular checkout' => [clone $salesChannelContext, false];

        $salesChannelContext->addExtension('subscription', new ArrayStruct());
        yield 'subscription checkout' => [clone $salesChannelContext, true];

        if (!\class_exists(PlanIntervalMappingStruct::class)) {
            return;
        }

        $salesChannelContext->removeExtension('subscription');
        /** @var PlanIntervalMappingStruct<SalesChannelContext> $managedContexts */
        $managedContexts = new PlanIntervalMappingStruct();
        $salesChannelContext->addExtension('subscriptionManagedContexts', $managedContexts);
        yield 'regular checkout without subscription items' => [clone $salesChannelContext, false];

        $managedContexts->set('id', 'id', $salesChannelContext);
        yield 'regular checkout with subscription items' => [$salesChannelContext, true];
    }

    public function testTestOrderNeverPaysWithASavedToken(): void
    {
        $testModeScope = new TestModeScope();
        /** @var StaticEntityRepository<VaultTokenCollection> $vaultTokenRepository */
        $vaultTokenRepository = new StaticEntityRepository([], new VaultTokenDefinition());
        /** @var StaticEntityRepository<CustomerCollection> $customerRepository */
        $customerRepository = new StaticEntityRepository([], new CustomerDefinition());
        $vaultTokenService = new VaultTokenService($vaultTokenRepository, $customerRepository, null, $testModeScope);
        $transaction = $this->createOrderTransaction(null);

        // saved payment methods may be live tokens
        static::assertNull($testModeScope->run(true, fn () => $vaultTokenService->getTokenForPayment(
            new PaymentTransactionStruct($transaction->getId()),
            $transaction,
            $this->createOrder(),
            Context::createDefaultContext(),
            false,
        )));
        static::assertNull($testModeScope->run(true, fn () => $vaultTokenService->getAvailableToken(
            new PaymentTransactionStruct($transaction->getId()),
            $transaction,
            $this->createOrder(),
            Context::createDefaultContext(),
        )));
    }

    public function testTestOrderSavesNoTokenForTheCustomer(): void
    {
        $testModeScope = new TestModeScope();
        /** @var StaticEntityRepository<VaultTokenCollection> $vaultTokenRepository */
        $vaultTokenRepository = new StaticEntityRepository([[]], new VaultTokenDefinition());
        /** @var StaticEntityRepository<CustomerCollection> $customerRepository */
        $customerRepository = new StaticEntityRepository([], new CustomerDefinition());
        $vaultTokenService = new VaultTokenService($vaultTokenRepository, $customerRepository, null, $testModeScope);

        $transaction = $this->createOrderTransaction(null);
        $vault = (new Vault())->assign(['id' => 'sandbox-vault-id', 'customer' => ['id' => 'sandbox-customer-id']]);
        $attributes = new Attributes();
        $attributes->setVault($vault);
        $paymentSource = new Paypal();
        $paymentSource->setEmailAddress('test@example.com');
        $paymentSource->setAttributes($attributes);

        $testModeScope->run(true, static fn () => $vaultTokenService->saveToken(
            new PaymentTransactionStruct($transaction->getId()),
            $transaction,
            $paymentSource,
            'customer-id',
            Context::createDefaultContext(),
        ));

        // the token row is for the test subscriptions of the order
        static::assertSame('sandbox-vault-id', $vaultTokenRepository->upserts[0][0]['token']);
        static::assertSame([], $customerRepository->upserts);
    }

    public function testTestSessionDoesNotOfferSavingAPaymentMethod(): void
    {
        $testModeScope = new TestModeScope();
        /** @var StaticEntityRepository<VaultTokenCollection> $vaultTokenRepository */
        $vaultTokenRepository = new StaticEntityRepository([], new VaultTokenDefinition());
        /** @var StaticEntityRepository<CustomerCollection> $customerRepository */
        $customerRepository = new StaticEntityRepository([], new CustomerDefinition());
        $vaultTokenService = new VaultTokenService($vaultTokenRepository, $customerRepository, null, $testModeScope);
        $bag = new ParameterBag([VaultTokenService::REQUEST_CREATE_VAULT => true]);

        static::assertTrue($vaultTokenService->shouldRequestVaulting(bag: $bag));
        static::assertFalse($testModeScope->run(true, static fn () => $vaultTokenService->shouldRequestVaulting(bag: $bag)));
    }

    public function testTestSubscriptionKeepsItsSandboxToken(): void
    {
        if (!\class_exists(SubscriptionDefinition::class)) {
            static::markTestSkipped('Commercial is not available');
        }

        $testModeScope = new TestModeScope();
        $subscriptionToken = new VaultTokenEntity();
        $subscriptionToken->setId(Uuid::randomHex());
        $subscription = $this->createSubscription();
        $subscription->setCustomFields(['swagPaypalVaultToken_payment-method-id' => $subscriptionToken->getId()]);
        $transaction = $this->createOrderTransaction(null);
        $struct = new PaymentTransactionStruct($transaction->getId(), recurring: $this->createRecurring($subscription));
        $order = $this->createOrder();

        /** @var StaticEntityRepository<VaultTokenCollection> $vaultTokenRepository */
        $vaultTokenRepository = new StaticEntityRepository([new VaultTokenCollection([$subscriptionToken]), []], new VaultTokenDefinition());
        /** @var StaticEntityRepository<CustomerCollection> $customerRepository */
        $customerRepository = new StaticEntityRepository([], new CustomerDefinition());
        /** @var StaticEntityRepository<SubscriptionCollection> $subscriptionRepository */
        $subscriptionRepository = new StaticEntityRepository([], new SubscriptionDefinition());
        $vaultTokenService = new VaultTokenService($vaultTokenRepository, $customerRepository, $subscriptionRepository, $testModeScope);

        $attributes = new Attributes();
        $attributes->setVault((new Vault())->assign(['id' => 'sandbox-vault-id', 'customer' => ['id' => 'sandbox-customer-id']]));
        $paymentSource = new Paypal();
        $paymentSource->setEmailAddress('test@example.com');
        $paymentSource->setAttributes($attributes);

        $testModeScope->run(true, static function () use ($vaultTokenService, $struct, $transaction, $order, $subscriptionToken, $paymentSource): void {
            static::assertSame($subscriptionToken, $vaultTokenService->getTokenForPayment($struct, $transaction, $order, Context::createDefaultContext(), true));
            static::assertTrue($vaultTokenService->shouldRequestVaulting(paymentTransaction: $struct));
            $vaultTokenService->saveToken($struct, $transaction, $paymentSource, 'customer-id', Context::createDefaultContext());
        });

        static::assertSame([
            'id' => $subscription->getId(),
            'customFields' => ['swagPaypalVaultToken_payment-method-id' => $vaultTokenRepository->upserts[0][0]['id']],
        ], $subscriptionRepository->upserts[0][0]);
        static::assertSame([], $customerRepository->upserts);
    }

    /**
     * @param StaticEntityRepository<SubscriptionCollection> $subscriptionRepository
     */
    private function createVaultTokenService(StaticEntityRepository $subscriptionRepository): VaultTokenService
    {
        /** @var StaticEntityRepository<VaultTokenCollection> $vaultTokenRepository */
        $vaultTokenRepository = new StaticEntityRepository([], new VaultTokenDefinition());
        /** @var StaticEntityRepository<CustomerCollection> $customerRepository */
        $customerRepository = new StaticEntityRepository([], new CustomerDefinition());

        return new VaultTokenService($vaultTokenRepository, $customerRepository, $subscriptionRepository, new TestModeScope());
    }

    private function createOrderTransaction(?string $usedTokenId): OrderTransactionEntity
    {
        $transaction = new OrderTransactionEntity();
        $transaction->setId(Uuid::randomHex());
        $transaction->setPaymentMethodId('payment-method-id');
        $transaction->setCustomFields([SwagPayPal::ORDER_TRANSACTION_CUSTOM_FIELDS_PAYPAL_VAULT_TOKEN_ID => $usedTokenId]);

        return $transaction;
    }

    private function createOrder(): OrderEntity
    {
        $orderCustomer = new OrderCustomerEntity();
        $orderCustomer->setCustomerId('customer-id');

        $order = new OrderEntity();
        $order->setId(Uuid::randomHex());
        $order->setOrderCustomer($orderCustomer);

        return $order;
    }

    private function createSubscription(): SubscriptionEntity
    {
        $subscription = new SubscriptionEntity();
        $subscription->setId(Uuid::randomHex());
        $subscription->setNextSchedule(new \DateTime());

        return $subscription;
    }

    private function createRecurring(SubscriptionEntity $subscription): RecurringDataStruct
    {
        /** @deprecated tag:v11.0.0 - Condition will always be true */
        if (\class_exists(SubscriptionsRecurringDataStruct::class)) {
            return new SubscriptionsRecurringDataStruct(new SubscriptionCollection([$subscription]));
        }

        return new SubscriptionRecurringDataStruct($subscription);
    }
}
