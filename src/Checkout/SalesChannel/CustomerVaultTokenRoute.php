<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Checkout\SalesChannel;

use OpenApi\Attributes as OA;
use Shopware\Core\Checkout\Customer\CustomerEntity;
use Shopware\Core\Checkout\Customer\CustomerException;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Routing\StoreApiRouteScope;
use Shopware\Core\PlatformRequest;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Swag\PayPal\Checkout\Exception\MissingCustomerVaultTokenException;
use Swag\PayPal\Checkout\TestMode\CustomerOrderLoader;
use Swag\PayPal\Checkout\TestMode\TestModeScope;
use Swag\PayPal\Checkout\TokenResponse;
use Swag\PayPal\DataAbstractionLayer\VaultToken\VaultTokenEntity;
use Swag\PayPal\RestApi\V1\Resource\TokenResourceInterface;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

#[Package('checkout')]
#[Route(defaults: ['_routeScope' => ['store-api']])]
class CustomerVaultTokenRoute
{
    /**
     * @internal
     */
    public function __construct(
        private EntityRepository $vaultRepository,
        /**
         * @deprecated tag:v11.0.0 - reason:remove-interface - Interface TokenResourceInterface will be replaced by TokenResource
         */
        private TokenResourceInterface $tokenResource,
        private readonly TestModeScope $testModeScope,
        private readonly CustomerOrderLoader $customerOrderLoader,
        private readonly RequestStack $requestStack,
    ) {
    }

    #[OA\Get(
        path: '/paypal/vault-token',
        operationId: 'getPayPalCustomerVaultToken',
        description: 'Tries to get the customer vault token',
        tags: ['Store API', 'PayPal'],
        parameters: [new OA\Parameter(
            name: 'orderId',
            description: 'Identifier of an order of the customer to pay again, whose environment the token follows',
            in: 'query',
            required: false,
            schema: new OA\Schema(type: 'string', pattern: '^[0-9a-f]{32}$')
        )],
        responses: [new OA\Response(
            response: Response::HTTP_OK,
            description: 'The customer vault token',
            content: new OA\JsonContent(properties: [new OA\Property(
                property: 'token',
                type: 'string'
            )])
        )],
    )]
    #[OA\Get(
        path: '/subscription/paypal/vault-token',
        operationId: 'getPayPalSubscriptionCustomerVaultToken',
        description: 'Tries to get the customer vault token for the payment method of the subscription selected by the subscription plan and interval headers',
        tags: ['Store API', 'PayPal'],
        parameters: [
            new OA\Parameter(
                name: 'sw-subscription-plan',
                description: 'Identifier of the subscription plan',
                in: 'header',
                required: true,
                schema: new OA\Schema(type: 'string', pattern: '^[0-9a-f]{32}$')
            ),
            new OA\Parameter(
                name: 'sw-subscription-interval',
                description: 'Identifier of the subscription interval',
                in: 'header',
                required: true,
                schema: new OA\Schema(type: 'string', pattern: '^[0-9a-f]{32}$')
            ),
        ],
        responses: [new OA\Response(
            response: Response::HTTP_OK,
            description: 'The customer vault token',
            content: new OA\JsonContent(properties: [new OA\Property(
                property: 'token',
                type: 'string'
            )])
        )],
    )]
    #[Route(path: '/store-api/paypal/vault-token', name: 'store-api.paypal.vault.token', defaults: ['_loginRequired' => true, '_loginRequiredAllowGuest' => false], methods: ['GET'])]
    #[Route(path: '/store-api/subscription/paypal/vault-token', name: 'store-api.subscription.paypal.vault.token', defaults: ['_loginRequired' => true, '_loginRequiredAllowGuest' => false, '_subscriptionCart' => true, '_subscriptionContext' => true], methods: ['GET'])]
    public function getVaultToken(SalesChannelContext $context): TokenResponse
    {
        $customer = $context->getCustomer();
        if (!$customer || $customer->getGuest()) {
            throw CustomerException::customerNotLoggedIn();
        }

        // an order paid again (its ID in the query) decides, else a caller's scope, else the session
        $order = $this->customerOrderLoader->load($this->getOrderId(), $context);

        return $this->testModeScope->runForOrderOrContext($order, $context, fn () => $this->fetchVaultToken($context, $customer));
    }

    private function getOrderId(): string
    {
        $request = $this->requestStack->getCurrentRequest();

        // checkout pages call this too, and an `orderId` in their URL isn't meant for it
        if ($request === null || !\in_array(StoreApiRouteScope::ID, $request->attributes->get(PlatformRequest::ATTRIBUTE_ROUTE_SCOPE, []), true)) {
            return '';
        }

        return $request->query->getAlnum('orderId');
    }

    private function fetchVaultToken(SalesChannelContext $context, CustomerEntity $customer): TokenResponse
    {
        $criteria = new Criteria();
        $criteria->addFilter(new EqualsFilter('mainMapping.customerId', $customer->getId()));
        $criteria->addFilter(new EqualsFilter('mainMapping.paymentMethodId', $context->getPaymentMethod()->getId()));

        // test orders and test sessions never use the saved payment methods of the customer
        /** @var VaultTokenEntity|null $vault */
        $vault = $this->testModeScope->isActive() ? null : $this->vaultRepository->search($criteria, $context->getContext())->getEntities()->first();

        $token = $this->tokenResource->getUserIdToken($context->getSalesChannelId(), $vault?->getTokenCustomer())->getIdToken();

        if ($token === null) {
            throw new MissingCustomerVaultTokenException($customer->getId());
        }

        return new TokenResponse($token);
    }
}
