import { mount, type VueWrapper } from '@vue/test-utils';
import SwagPayPalSettingsDiagnostics from '.';

const showEntries = jest.fn();

async function createWrapper() {
    return mount(
        await Shopware.Component.build('swag-paypal-settings-diagnostics') as typeof SwagPayPalSettingsDiagnostics,
        {
            global: {
                stubs: {
                    'swag-paypal-settings-diagnostics-express-callback': {
                        emits: ['show-in-log'],
                        template: '<div class="express-callback" />',
                    },
                    'swag-paypal-settings-diagnostics-webhook': true,
                    'swag-paypal-settings-diagnostics-twig': true,
                    'swag-paypal-settings-diagnostics-log': {
                        methods: { showEntries },
                        template: '<div class="log" />',
                    },
                },
            },
        },
    );
}

describe('swag-paypal-settings-diagnostics', () => {
    beforeAll(() => {
        Shopware.Component.register('swag-paypal-settings-diagnostics', Promise.resolve(SwagPayPalSettingsDiagnostics));
    });

    it('should show the callback entries in the log when the callback card asks to', async () => {
        const wrapper = await createWrapper();

        (wrapper.findComponent('.express-callback') as VueWrapper).vm.$emit('show-in-log');

        expect(showEntries).toHaveBeenCalledWith('EXPRESS_CALLBACK');
    });
});
