<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Shopware\PayPalSDK\Test\Request\TestClient;
use Swag\PayPal\Webhook\Validation\CertificateRetriever;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpClient\MockHttpClient;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

return static function (ContainerConfigurator $containerConfigurator): void {
    $services = $containerConfigurator->services();

    $services->set('paypal-sdk.client', TestClient::class);

    $services->set('swag_paypal.webhook.certificate_client', MockHttpClient::class)
        ->public();

    $services->get(CertificateRetriever::class)
        ->arg(0, service('swag_paypal.webhook.certificate_client'));
};
