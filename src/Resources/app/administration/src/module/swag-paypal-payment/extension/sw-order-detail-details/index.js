import template from './sw-order-detail-details.html.twig';
import './sw-order-detail-details.scss';
import { PAYPAL_RESOURCE_ID_PATTERN } from '../../../../constant/swag-paypal.constant';

const { Component } = Shopware;

Component.override('sw-order-detail-details', {
    template,

    computed: {
        transaction() {
            return this.order?.transactions.last();
        },

        payPalResourceId() {
            const resourceId = this.transaction?.customFields?.swag_paypal_resource_id;

            return typeof resourceId === 'string' && PAYPAL_RESOURCE_ID_PATTERN.test(resourceId) ? resourceId : null;
        },

        payPalCarrier() {
            return this.order?.deliveries?.first().shippingMethod?.customFields?.swag_paypal_carrier ?? '';
        },

        payPalOrderLink() {
            const prefix = this.transaction?.customFields?.swag_paypal_is_sandbox ? 'sandbox' : 'www';

            return `https://${prefix}.paypal.com/activity/payment/${this.payPalResourceId}`;
        },
    },
});
