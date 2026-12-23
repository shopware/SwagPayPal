<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Swag\PayPal\Checkout\Payment\PayPalPaymentHandler;
use Swag\PayPal\Checkout\Ucp\PaymentHandlerProfileContributor;
use Swag\PayPal\Checkout\Ucp\RedirectPaymentHandler;
use Swag\PayPal\Setting\Service\SettingsValidationService;
use Swag\PayPal\Util\PaymentMethodUtil;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Ucp\Sdk\Contract\PaymentHandlerInterface;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;
use function Symfony\Component\DependencyInjection\Loader\Configurator\tagged_iterator;

return static function (ContainerConfigurator $containerConfigurator): void {
    // the SDK ships with the Agentic Commerce plugin
    if (!\interface_exists(PaymentHandlerInterface::class)) {
        return;
    }

    $services = $containerConfigurator->services();

    $handlerIdentifiers = [
        'wallet' => PayPalPaymentHandler::class,
        'bancontact' => 'Swag\PayPal\Checkout\Payment\Method\BancontactAPMHandler',
        'blik' => 'Swag\PayPal\Checkout\Payment\Method\BlikAPMHandler',
        'eps' => 'Swag\PayPal\Checkout\Payment\Method\EpsAPMHandler',
        'ideal' => 'Swag\PayPal\Checkout\Payment\Method\IdealAPMHandler',
        'mybank' => 'Swag\PayPal\Checkout\Payment\Method\MyBankAPMHandler',
        'p24' => 'Swag\PayPal\Checkout\Payment\Method\P24APMHandler',
        'trustly' => 'Swag\PayPal\Checkout\Payment\Method\TrustlyAPMHandler',
    ];

    foreach ($handlerIdentifiers as $name => $handlerIdentifier) {
        $services->set('swag_paypal.ucp.payment_handler.' . $name, RedirectPaymentHandler::class)
            ->args([
                RedirectPaymentHandler::ID_PREFIX . $name,
                $handlerIdentifier,
                service(PaymentMethodUtil::class),
            ])
            ->tag('ucp_sdk.payment_handler')
            ->tag('swag_paypal.ucp.payment_handler');
    }

    $services->set(PaymentHandlerProfileContributor::class)
        ->args([
            tagged_iterator('swag_paypal.ucp.payment_handler'),
            service(SettingsValidationService::class),
        ])
        ->tag('ucp_sdk.profile_contributor');
};
