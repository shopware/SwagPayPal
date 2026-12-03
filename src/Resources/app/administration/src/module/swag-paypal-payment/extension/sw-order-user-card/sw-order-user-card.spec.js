import { mount } from '@vue/test-utils';
import 'SwagPayPal/module/swag-paypal-payment/extension/sw-order-user-card';

Shopware.Component.register('sw-order-user-card', {
    template: '<dl>{% block sw_order_detail_base_secondary_info_order_overview_right_column_slot %}{% endblock %}</dl>',
    props: {
        currentOrder: {
            type: Object,
            required: true,
        },
    },
    data() {
        return {
            delivery: null,
        };
    },
});

async function createWrapper(resourceId) {
    const currentOrder = {
        salesChannelId: 'sales-channel-id',
        transactions: { last: () => ({ customFields: { swag_paypal_resource_id: resourceId } }) },
    };

    return mount(await Shopware.Component.build('sw-order-user-card'), {
        propsData: { currentOrder },
        mocks: {
            $tc: (key) => key,
        },
        provide: {
            systemConfigApiService: { getValues: jest.fn(() => Promise.resolve({})) },
        },
        stubs: {
            'sw-help-text': true,
            i18n: { template: '<div class="i18n"><slot name="orderLink" /></div>' },
        },
    });
}

describe('sw-order-user-card', () => {
    it('should render the PayPal order link', async () => {
        const wrapper = await createWrapper('5O190127TN364715T');

        const link = wrapper.get('.sw-user-card__paypal-carrier-description a');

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

        expect(wrapper.find('dt').exists()).toBe(false);
        expect(wrapper.find('a').exists()).toBe(false);
    });
});
