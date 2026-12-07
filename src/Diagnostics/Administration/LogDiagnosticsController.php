<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Diagnostics\Administration;

use OpenApi\Attributes as OA;
use Shopware\Core\Framework\Log\Package;
use Swag\PayPal\Diagnostics\Log\Recording\DatabaseLogHandler;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * @internal
 */
#[Package('checkout')]
#[Route(defaults: ['_routeScope' => ['api']])]
class LogDiagnosticsController extends AbstractController
{
    public function __construct(private readonly DatabaseLogHandler $databaseLogHandler)
    {
    }

    #[OA\Get(
        path: '/_action/paypal/diagnostics/log',
        operationId: 'getPayPalLogDiagnostics',
        description: 'Tells whether the server stores the PayPal log, which the environment variable `PAYPAL_DB_LOGGER` can turn off',
        tags: ['Admin Api', 'PayPal'],
        responses: [new OA\Response(
            response: Response::HTTP_OK,
            description: 'The state of the log',
            content: new OA\JsonContent(
                required: ['enabled'],
                properties: [new OA\Property(property: 'enabled', type: 'boolean')],
                type: 'object',
            ),
        )],
    )]
    #[Route(
        path: '/api/_action/paypal/diagnostics/log',
        name: 'api.action.paypal.diagnostics.log',
        defaults: ['_acl' => ['swag_paypal_log:read']],
        methods: ['GET'],
    )]
    public function check(): JsonResponse
    {
        return new JsonResponse(['enabled' => $this->databaseLogHandler->isEnabled()]);
    }
}
