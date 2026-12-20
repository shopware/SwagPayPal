<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Checkout\ExpressCheckout\Service;

use Psr\Log\LoggerInterface;
use Shopware\Core\Checkout\Customer\SalesChannel\AbstractRegisterRoute;
use Shopware\Core\Content\Newsletter\Exception\SalesChannelDomainNotFoundException;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Routing\RoutingException;
use Shopware\Core\Framework\Struct\ArrayStruct;
use Shopware\Core\Framework\Validation\DataBag\RequestDataBag;
use Shopware\Core\PlatformRequest;
use Shopware\Core\System\SalesChannel\Entity\SalesChannelRepository;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Shopware\PayPalSDK\Struct\V2\Order;
use Swag\PayPal\Checkout\Exception\MissingCountryIdException;
use Swag\PayPal\Checkout\Exception\MissingPayloadException;
use Swag\PayPal\Util\Log\Log;
use Swag\PayPal\Util\Log\LogCode;

#[Package('checkout')]
class ExpressCustomerService
{
    public const EXPRESS_CHECKOUT_ACTIVE = 'payPalExpressCheckoutActive';
    public const EXPRESS_PAYER_ID = 'payPalExpressPayerId';

    /**
     * @internal
     */
    public function __construct(
        private readonly AbstractRegisterRoute $registerRoute,
        private readonly SalesChannelRepository $countryRepository,
        private readonly EntityRepository $countryStateRepository,
        private readonly EntityRepository $salutationRepository,
        private readonly SystemConfigService $systemConfigService,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function loginCustomer(Order $paypalOrder, SalesChannelContext $salesChannelContext, RequestDataBag $data): string
    {
        $salesChannelContext->getContext()->addExtension(self::EXPRESS_CHECKOUT_ACTIVE, new ArrayStruct());
        $customerDataBag = $this->getRegisterCustomerDataBag($paypalOrder, $salesChannelContext, $data);
        $response = $this->registerRoute->register($customerDataBag, $salesChannelContext, false);
        $salesChannelContext->getContext()->removeExtension(self::EXPRESS_CHECKOUT_ACTIVE);

        $newToken = $response->headers->get(PlatformRequest::HEADER_CONTEXT_TOKEN);

        if ($newToken === null || $newToken === '') {
            throw RoutingException::missingRequestParameter(PlatformRequest::HEADER_CONTEXT_TOKEN);
        }

        $customer = $response->getCustomer();
        $this->logger->info('Created customer {customerNumber} after the Express Checkout approval', Log::context(
            code: LogCode::EXPRESS_CUSTOMER_CREATED,
            customerId: $customer->getId(),
            customerNumber: $customer->getCustomerNumber(),
            guest: $customer->getGuest(),
            paypalOrderId: $paypalOrder->getId(),
        ));

        return $newToken;
    }

    private function getRegisterCustomerDataBag(Order $paypalOrder, SalesChannelContext $salesChannelContext, RequestDataBag $data): RequestDataBag
    {
        $salutationId = $this->getSalutationId($salesChannelContext->getContext());

        $paypal = $paypalOrder->getPaymentSource()?->getPaypal();
        if (!$paypal) {
            throw new MissingPayloadException($paypalOrder->getId(), 'paymentSource.paypal');
        }

        $data->add([
            'guest' => true,
            'storefrontUrl' => $this->getStorefrontUrl($salesChannelContext),
            'salutationId' => $salutationId,
            'email' => $paypal->getEmailAddress(),
            'firstName' => $paypal->getName()->getGivenName(),
            'lastName' => $paypal->getName()->getSurname(),
            'billingAddress' => $this->getAddressData($paypalOrder, $salesChannelContext, $salutationId),
            'acceptedDataProtection' => true,
            self::EXPRESS_PAYER_ID => $paypal->isset('accountId') ? $paypal->getAccountId() : null,
        ]);

        return $data;
    }

    /**
     * @return array<string, string|null>
     */
    private function getAddressData(Order $order, SalesChannelContext $context, ?string $salutationId = null): array
    {
        $paypal = $order->getPaymentSource()?->getPaypal();
        if (!$paypal) {
            throw new MissingPayloadException($order->getId(), 'paymentSource.paypal');
        }

        $firstName = $paypal->getName()->getGivenName();
        $lastName = $paypal->getName()->getSurname();
        $address = $paypal->getAddress();

        $shipping = $order->getPurchaseUnits()->first()?->getShipping();
        if ($shipping !== null) {
            $address = $shipping->getAddress();
            $names = \explode(' ', $shipping->getName()->getFullName());
            $lastName = \array_pop($names);
            $firstName = \implode(' ', $names);
        }

        $countryCode = $address->getCountryCode();
        $countryId = $this->getCountryId($countryCode, $context);

        if (!$countryId) {
            throw new MissingCountryIdException($order->getId(), $countryCode);
        }

        $countryStateId = $this->getCountryStateId($countryId, $countryCode, $address->getAdminArea1(), $context->getContext());
        $phone = $paypal->getPhoneNumber();

        return [
            'firstName' => $firstName,
            'lastName' => $lastName,
            'salutationId' => $salutationId,
            'street' => $address->getAddressLine1(),
            'zipcode' => $address->getPostalCode(),
            'countryId' => $countryId,
            'countryStateId' => $countryStateId,
            'phoneNumber' => $phone?->getNationalNumber(),
            'city' => $address->getAdminArea2(),
            'additionalAddressLine1' => $address->getAddressLine2(),
        ];
    }

    private function getSalutationId(Context $context): string
    {
        $criteria = new Criteria();
        $criteria->setLimit(1);
        $criteria->addFilter(new EqualsFilter('salutationKey', 'not_specified'));

        $salutationId = $this->salutationRepository->searchIds($criteria, $context)->firstId();

        if ($salutationId !== null) {
            return $salutationId;
        }

        $salutationId = $this->salutationRepository->searchIds($criteria->resetFilters(), $context)->firstId();

        if ($salutationId === null) {
            throw new \RuntimeException('No salutation found in Shopware');
        }

        return $salutationId;
    }

    private function getCountryId(string $code, SalesChannelContext $context): ?string
    {
        $criteria = new Criteria();
        $criteria->addFilter(new EqualsFilter('iso', $code));

        return $this->countryRepository->searchIds($criteria, $context)->firstId();
    }

    private function getCountryStateId(?string $countryId, string $countryCode, ?string $stateCode, Context $context): ?string
    {
        if ($countryId === null) {
            return null;
        }

        if ($stateCode === null || $stateCode === '') {
            return null;
        }

        $criteria = new Criteria();
        $criteria->addFilter(new EqualsFilter('countryId', $countryId));
        $criteria->addFilter(new EqualsFilter('shortCode', \sprintf('%s-%s', $countryCode, $stateCode)));

        return $this->countryStateRepository->searchIds($criteria, $context)->firstId();
    }

    private function getStorefrontUrl(SalesChannelContext $salesChannelContext): string
    {
        $salesChannel = $salesChannelContext->getSalesChannel();
        $domainUrl = $this->systemConfigService->get('core.loginRegistration.doubleOptInDomain', $salesChannel->getId());

        if (\is_string($domainUrl) && $domainUrl !== '') {
            return $domainUrl;
        }

        $domains = $salesChannel->getDomains();
        if ($domains === null) {
            throw new SalesChannelDomainNotFoundException($salesChannel);
        }

        $domain = $domains->first();
        if ($domain === null) {
            throw new SalesChannelDomainNotFoundException($salesChannel);
        }

        return $domain->getUrl();
    }
}
