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

async function createWrapper(resourceId: unknown, customFields = {}, sandbox = false) {
    const order = {
        salesChannelId: 'sales-channel-id',
        transactions: { last: () => ({ customFields: { swag_paypal_resource_id: resourceId, ...customFields } }) },
    };

    return mount(await Shopware.Component.build('sw-order-detail-details') as never, {
        props: { order },
        global: {
            provide: {
                systemConfigApiService: { getValues: jest.fn(() => Promise.resolve({ 'SwagPayPal.settings.sandbox': sandbox })) },
            },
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
        { order: 'a test order on a live sales channel', customFields: { swag_paypal_is_sandbox: true }, sandbox: false, host: 'sandbox' },
        { order: 'a live order after the switch to the sandbox', customFields: { swag_paypal_is_sandbox: false }, sandbox: true, host: 'www' },
        { order: 'an order without a recorded environment', customFields: {}, sandbox: true, host: 'sandbox' },
    ])('should link $order to $host', async ({ customFields, sandbox, host }) => {
        const wrapper = await createWrapper('5O190127TN364715T', customFields, sandbox);
        await flushPromises();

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
