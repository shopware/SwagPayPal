import { mount } from '@vue/test-utils';
import 'SwagPayPal/module/swag-paypal-payment/extension/sw-order-detail-details';

Shopware.Component.register('sw-order-detail-details', {
    template: '<div>{% block sw_order_detail_details_shipping_tracking_codes %}{% endblock %}</div>',
    props: {
        order: {
            type: Object,
            required: true,
        },
    },
});

async function createWrapper(resourceId) {
    const order = {
        salesChannelId: 'sales-channel-id',
        transactions: { last: () => ({ customFields: { swag_paypal_resource_id: resourceId } }) },
    };

    return mount(await Shopware.Component.build('sw-order-detail-details'), {
        propsData: { order },
        mocks: {
            $tc: (key) => key,
        },
        provide: {
            systemConfigApiService: { getValues: jest.fn(() => Promise.resolve({})) },
        },
        stubs: {
            'sw-text-field': true,
            i18n: { template: '<div class="i18n"><slot name="orderLink" /></div>' },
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
