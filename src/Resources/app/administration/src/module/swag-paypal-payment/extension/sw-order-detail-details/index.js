import template from './sw-order-detail-details.html.twig';
import './sw-order-detail-details.scss';
import { PAYPAL_RESOURCE_ID_PATTERN } from '../../../../constant/swag-paypal.constant';

const { Component } = Shopware;

Component.override('sw-order-detail-details', {
    template,

    inject: [
        'systemConfigApiService',
    ],

    data() {
        return {
            isPayPalSandbox: false,
        };
    },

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
            // the environment recorded with the payment decides, the setting only without a record
            const prefix = (this.transaction?.customFields?.swag_paypal_is_sandbox ?? this.isPayPalSandbox) ? 'sandbox' : 'www';

            return `https://${prefix}.paypal.com/activity/payment/${this.payPalResourceId}`;
        },
    },

    watch: {
        payPalResourceId: {
            async handler(value) {
                if (!value) {
                    return;
                }

                const salesChannelConfig = await this.systemConfigApiService.getValues(
                    'SwagPayPal.settings',
                    this.order.salesChannelId,
                );

                if (Object.hasOwn(salesChannelConfig, 'SwagPayPal.settings.sandbox')) {
                    this.isPayPalSandbox = salesChannelConfig['SwagPayPal.settings.sandbox'];
                }

                const config = await this.systemConfigApiService.getValues('SwagPayPal.settings');

                this.isPayPalSandbox = config['SwagPayPal.settings.sandbox'];
            },
            immediate: true,
        },
    },
});
