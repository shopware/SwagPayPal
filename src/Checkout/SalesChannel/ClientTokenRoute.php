<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Checkout\SalesChannel;

use OpenApi\Attributes as OA;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Plugin\Exception\DecorationPatternException;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Swag\PayPal\Checkout\TestMode\CustomerOrderLoader;
use Swag\PayPal\Checkout\TestMode\TestModeScope;
use Swag\PayPal\Checkout\TokenResponse;
use Swag\PayPal\RestApi\V1\Resource\TokenResource;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

#[Package('checkout')]
#[Route(defaults: ['_routeScope' => ['store-api']])]
class ClientTokenRoute extends AbstractClientTokenRoute
{
    /**
     * @internal
     */
    public function __construct(
        private readonly TokenResource $tokenResource,
        private readonly TestModeScope $testModeScope,
        private readonly CustomerOrderLoader $customerOrderLoader,
    ) {
    }

    public function getDecorated(): AbstractClientTokenRoute
    {
        throw new DecorationPatternException(self::class);
    }

    #[OA\Post(
        path: '/paypal/client-token',
        operationId: 'paypalClientToken',
        description: 'Retrieves a client ID token for the current sales channel',
        tags: ['Store API', 'PayPal'],
        parameters: [new OA\Parameter(
            name: 'orderId',
            description: 'Identifier of an order of the customer to pay, whose environment the token follows',
            in: 'query',
            required: false,
            schema: new OA\Schema(type: 'string', pattern: '^[0-9a-f]{32}$')
        )],
        responses: [new OA\Response(
            response: Response::HTTP_OK,
            description: 'Client ID token',
            content: new OA\JsonContent(properties: [new OA\Property(
                property: 'token',
                type: 'string'
            )])
        )]
    )]
    #[Route(path: '/store-api/paypal/client-token', name: 'store-api.paypal.client-token', methods: ['POST'], defaults: ['_loginRequired' => false])]
    public function getClientToken(Request $request, SalesChannelContext $salesChannelContext): Response
    {
        $getClientToken = fn (): string => $this->tokenResource->getClientToken($salesChannelContext)->getAccessToken();
        $order = $this->customerOrderLoader->load($request->query->getAlnum('orderId'), $salesChannelContext);

        $clientToken = $this->testModeScope->runForOrderOrContext($order, $salesChannelContext, $getClientToken);

        return new TokenResponse($clientToken);
    }
}
