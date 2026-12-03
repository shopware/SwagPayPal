<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Storefront\Controller;

use OpenApi\Attributes as OA;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Storefront\Controller\StorefrontController;
use Swag\PayPal\Checkout\TestMode\CustomerOrderLoader;
use Swag\PayPal\Checkout\TestMode\TestModeScope;
use Swag\PayPal\Setting\Exception\PayPalSettingsInvalidException;
use Swag\PayPal\Setting\Service\CredentialsUtilInterface;
use Swag\PayPal\Setting\Service\SettingsValidationServiceInterface;
use Swag\PayPal\Storefront\Data\Service\AbstractScriptDataService;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The HTTP cache shares pages between test sessions and other visitors, so cacheable pages carry the PayPal script
 * values of the configured environment. In a test session, the scripts fetch the values for the sandbox from here.
 *
 * @internal
 */
#[Package('checkout')]
#[Route(defaults: ['_routeScope' => ['storefront']])]
class ScriptConfigController extends StorefrontController
{
    public function __construct(
        private readonly TestModeScope $testModeScope,
        private readonly CustomerOrderLoader $customerOrderLoader,
        private readonly SettingsValidationServiceInterface $settingsValidationService,
        private readonly CredentialsUtilInterface $credentialsUtil,
    ) {
    }

    #[OA\Get(
        path: '/paypal/script-config',
        operationId: 'paypalScriptConfig',
        description: 'The values of the PayPal scripts that depend on the PayPal environment, for test sessions on cacheable pages',
        tags: ['Store API', 'PayPal'],
        parameters: [new OA\Parameter(
            name: 'orderId',
            description: 'Identifier of an order of the customer to pay, whose environment the values follow',
            in: 'query',
            required: false,
            schema: new OA\Schema(type: 'string', pattern: '^[0-9a-f]{32}$')
        )],
        responses: [new OA\Response(
            response: Response::HTTP_OK,
            description: 'The values, or only `available: false` if PayPal cannot be used, e.g. in a test session without a sandbox account',
            content: new OA\JsonContent(properties: [
                new OA\Property(property: 'available', type: 'boolean'),
                new OA\Property(property: 'clientId', type: 'string'),
                new OA\Property(property: 'merchantPayerId', type: 'string'),
                new OA\Property(property: 'environment', type: 'string', enum: ['production', 'sandbox']),
                new OA\Property(property: 'partnerAttributionId', type: 'string'),
            ])
        )]
    )]
    #[Route(path: '/paypal/script-config', name: 'frontend.paypal.script_config', methods: ['GET'], defaults: ['XmlHttpRequest' => true])]
    public function scriptConfig(Request $request, SalesChannelContext $salesChannelContext): JsonResponse
    {
        $getConfig = fn (): array => $this->getConfig($salesChannelContext->getSalesChannelId());
        $order = $this->customerOrderLoader->load($request->query->getAlnum('orderId'), $salesChannelContext);

        return new JsonResponse($this->testModeScope->runForOrderOrContext($order, $salesChannelContext, $getConfig));
    }

    /**
     * @return array<string, string|bool>
     */
    private function getConfig(string $salesChannelId): array
    {
        try {
            $this->settingsValidationService->validate($salesChannelId);
        } catch (PayPalSettingsInvalidException) {
            // e.g. a test session of a sales channel without a sandbox account
            return ['available' => false];
        }

        return ['available' => true, ...AbstractScriptDataService::getEnvironmentData($this->credentialsUtil, $salesChannelId)];
    }
}
