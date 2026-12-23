import { mount } from '@vue/test-utils';
import '.';

Shopware.Component.register('sw-order-detail-details', {
    template: '<div>{% block sw_order_detail_details_shipping_tracking_codes %}{% endblock %}</div>',
    props: {
        order: {
            type: Object,
            required: true,
        },
    },
});

async function createWrapper(resourceId: unknown, customFields = {}) {
    const order = {
        transactions: { last: () => ({ customFields: { swag_paypal_resource_id: resourceId, ...customFields } }) },
    };

    return mount(await Shopware.Component.build('sw-order-detail-details') as never, {
        props: { order },
        global: {
            stubs: {
                'mt-text-field': true,
                'i18n-t': { template: '<div class="i18n-t"><slot name="orderLink" /></div>' },
            },
        },
    });
}

describe('sw-order-detail-details', () => {
    it('should render the PayPal order link', async () => {
        const wrapper = await createWrapper('5O190127TN364715T');

        const link = wrapper.get('.swag-paypal-order-carrier__description a');

        expect(link.attributes()).toStrictEqual({
            href: 'https://www.paypal.com/activity/payment/5O190127TN364715T',
            target: '_blank',
            rel: 'noopener noreferrer',
        });
    });

    it.each([
        { order: 'an order paid in the sandbox', customFields: { swag_paypal_is_sandbox: true }, host: 'sandbox' },
        { order: 'an order paid live', customFields: { swag_paypal_is_sandbox: false }, host: 'www' },
    ])('should link $order to $host', async ({ customFields, host }) => {
        const wrapper = await createWrapper('5O190127TN364715T', customFields);

        expect(wrapper.get('.swag-paypal-order-carrier__description a').attributes('href')).toBe(`https://${host}.paypal.com/activity/payment/5O190127TN364715T`);
    });

    it.each([
        'x" onmouseover="alert(1)',
        '"><img src=x onerror=alert(1)>',
        '../../../logout',
        'A'.repeat(65),
        '',
        123,
        { id: '5O190127TN364715T' },
        null,
        undefined,
    ])('should not render the PayPal carrier for the invalid resource id %j', async (resourceId) => {
        const wrapper = await createWrapper(resourceId);

        expect(wrapper.find('.swag-paypal-order-carrier').exists()).toBe(false);
        expect(wrapper.find('a').exists()).toBe(false);
    });
});
